<?php

namespace App\Http\Controllers;

use App\Models\Person;
use App\Models\PersonField;
use App\Models\PersonSyncEvent;
use App\Models\Segment;
use App\Services\Automation;
use App\Services\PersonSources;
use App\Services\SegmentQuery;
use App\Services\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PersonController extends Controller
{
    public function index(Request $request)
    {
        $q = $this->filtered($request)->latest('people.id');

        $page = $q->paginate(min((int) $request->query('per_page', 25), 100));
        $page->getCollection()->each(fn ($c) => $this->present($c));

        return $page;
    }

    /** The people matching the list's filters (search, list, tag, segment, subscription). */
    protected function filtered(Request $request)
    {
        $q = $request->query('segment_id') && ($seg = Segment::find($request->query('segment_id')))
            ? SegmentQuery::forSegment($seg)
            : Person::query();

        $q->with(['lists:id,name', 'tags:id,name,color', 'fieldValues.field:id,key', 'sources:id,person_id,platform,integration_id,external_id,label,first_seen_at,last_synced_at']);

        if ($s = $request->query('search')) {
            $q->where(fn ($w) => $w->where('first_name', 'like', "%$s%")->orWhere('last_name', 'like', "%$s%")
                ->orWhere('email', 'like', "%$s%")->orWhere('phone', 'like', "%$s%"));
        }
        if ($list = $request->query('list_id')) {
            $q->whereHas('lists', fn ($w) => $w->where('people_lists.id', $list));
        }
        match ($request->query('status')) {
            'subscribed' => $q->where('people.is_subscribed', true),
            'unsubscribed' => $q->where('people.is_subscribed', false),
            default => null,
        };
        if ($tag = $request->query('tag_id')) {
            $q->whereHas('tags', fn ($w) => $w->where('tags.id', $tag));
        }
        if ($request->boolean('has_device')) { // push campaigns: only people who have a browser or app registered
            $q->whereHas('pushDevices', fn ($w) => $w->where('status', 'ACTIVE'))->withCount(['pushDevices as devices_count' => fn ($w) => $w->where('status', 'ACTIVE')]);
        }

        return $q;
    }

    /** Everyone matching the same filters as the list, as a CSV file (also usable as a backup or to move to another tool). */
    public function export(Request $request)
    {
        $fields = PersonField::orderBy('label')->get(['id', 'key', 'label']);

        return response()->streamDownload(function () use ($request, $fields) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_merge(['First name', 'Last name', 'Email', 'Phone', 'Subscribed', 'Subscribed on', 'Source', 'Lists', 'Tags', 'Added on'], $fields->pluck('label')->map(fn ($l) => self::safe($l))->all()));

            $this->filtered($request)->chunkById(500, function ($rows) use ($out, $fields) {
                foreach ($rows as $c) {
                    $custom = $c->customMap();
                    fputcsv($out, array_merge([
                        self::safe((string) $c->first_name), self::safe((string) $c->last_name), self::safe((string) $c->email), self::safe((string) $c->phone),
                        $c->is_subscribed ? 'yes' : 'no', $c->subscribed_at, $c->source,
                        self::safe($c->lists->pluck('name')->implode('; ')), self::safe($c->tags->pluck('name')->implode('; ')), $c->created_at,
                    ], $fields->map(fn ($f) => self::safe(is_scalar($custom[$f->key] ?? null) ? (string) $custom[$f->key] : ''))->all()));
                }
            });
            fclose($out);
        }, 'people-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** A spreadsheet runs anything starting with = + - @ as a formula: write what people typed as plain text instead. */
    protected static function safe(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $custom = $this->customAnswers($request);
        $person = Person::create($data + ['source' => 'manual']);
        PersonSources::seen($person, 'manual', ['created' => true, 'label' => $request->user()->name]);
        $person->setCustom($custom);
        [$lists, $tags] = $this->syncRelations($request, $person);
        Automation::personChanged($person, true, $lists, $tags);

        return $this->present($person->load('lists:id,name', 'tags:id,name,color'));
    }

    public function update(Request $request, Person $person)
    {
        $data = $this->validated($request, $person);
        $custom = $this->customAnswers($request);
        $subscribed = $data['is_subscribed'] ?? $person->is_subscribed;
        unset($data['is_subscribed']);

        $person->update($data);
        if ($request->has('custom')) {
            $person->setCustom($custom);
        }
        Subscriptions::set($person, (bool) $subscribed);
        [$lists, $tags] = $this->syncRelations($request, $person);
        Automation::personChanged($person, false, $lists, $tags);

        return $this->present($person->load('lists:id,name', 'tags:id,name,color'));
    }

    /** Where a person comes from (each platform, with their id there) and the log of what was imported or sent. */
    public function syncHistory(Person $person)
    {
        return [
            'sources' => $person->sources()->orderBy('first_seen_at')->orderBy('id')->get(),
            'events' => PersonSyncEvent::where('person_id', $person->id)->latest('id')->limit(300)->get(),
        ];
    }

    public function destroy(Person $person)
    {
        $person->delete();

        return response()->noContent();
    }

    /** Bulk actions on selected people: add/remove a tag, add to a list, or delete. */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'integer',
            'action' => 'required|in:add_tag,remove_tag,add_list,delete',
            'tag_id' => 'required_if:action,add_tag,remove_tag|nullable|integer',
            'list_id' => 'required_if:action,add_list|nullable|integer',
        ]);

        $people = Person::whereIn('id', $data['ids'])->get(); // tenant-scoped
        foreach ($people as $c) {
            match ($data['action']) {
                'add_tag' => $this->attachTag($c, (int) $data['tag_id']),
                'remove_tag' => $c->tags()->detach($data['tag_id']) ? Automation::fire('tag_removed', $c, ['id' => (int) $data['tag_id']]) : null,
                'add_list' => $this->attachList($c, (int) $data['list_id']),
                'delete' => $c->delete(),
            };
        }

        return ['affected' => $people->count()];
    }

    /** CSV import: header row with first_name,last_name,email,phone. Optional list_id / tag_id. */
    public function import(Request $request)
    {
        $request->validate(['file' => 'required|file|mimes:csv,txt', 'list_id' => 'nullable|integer', 'tag_id' => 'nullable|integer']);

        $fileName = $request->file('file')->getClientOriginalName();
        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $header = array_map(fn ($h) => strtolower(trim($h, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($handle) ?: []);
        $created = $updated = $skipped = 0;
        $listId = $request->input('list_id');
        $tagId = $request->input('tag_id');

        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) !== count($header)) {
                $skipped++;

                continue;
            }
            $r = array_combine($header, array_map('trim', $row));
            $email = filter_var($r['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: null;
            $phone = $r['phone'] ?? null ?: null;
            if (! $email && ! $phone) {
                $skipped++;

                continue;
            }

            $fields = ['first_name' => $r['first_name'] ?? null, 'last_name' => $r['last_name'] ?? null, 'phone' => $phone];
            $person = $email ? Person::where('email', $email)->first() : Person::where('phone', $phone)->first();
            $isNew = ! $person;
            if ($person) {
                $person->update(array_filter($fields));
                $updated++;
            } else {
                $person = Person::create($fields + ['email' => $email, 'source' => 'import']);
                $created++;
            }
            PersonSources::seen($person, 'import', ['created' => $isNew, 'changed' => ! $isNew && $person->wasChanged(), 'label' => $fileName]);
            $newLists = $listId && ! $person->lists()->where('people_lists.id', $listId)->exists() ? [(int) $listId] : [];
            $newTags = $tagId && ! $person->tags()->where('tags.id', $tagId)->exists() ? [(int) $tagId] : [];
            if ($listId) {
                $person->lists()->syncWithoutDetaching([$listId]);
            }
            if ($tagId) {
                $person->tags()->syncWithoutDetaching([$tagId]);
            }
            Automation::personChanged($person, $isNew, $newLists, $newTags);
        }
        fclose($handle);

        return compact('created', 'updated', 'skipped');
    }

    protected function attachTag(Person $c, int $tagId): void
    {
        $new = ! $c->tags()->where('tags.id', $tagId)->exists();
        $c->tags()->syncWithoutDetaching([$tagId]);
        $new && Automation::personChanged($c, false, [], [$tagId]);
    }

    protected function attachList(Person $c, int $listId): void
    {
        $new = ! $c->lists()->where('people_lists.id', $listId)->exists();
        $c->lists()->syncWithoutDetaching([$listId]);
        $new && Automation::personChanged($c, false, [$listId], []);
    }

    /** Syncs list_ids / tag_ids when sent, and returns the ids that were newly attached (for triggers). */
    protected function syncRelations(Request $request, Person $person): array
    {
        $new = [];
        foreach (['list' => 'lists', 'tag' => 'tags'] as $key => $relation) {
            $new[$key] = [];
            if ($request->has("{$key}_ids")) {
                $ids = array_map('intval', $request->input("{$key}_ids", []));
                $before = $person->{$relation}()->pluck($relation === 'lists' ? 'people_lists.id' : 'tags.id')->all();
                $person->{$relation}()->sync($ids);
                $new[$key] = array_values(array_diff($ids, $before));
                foreach (array_diff($before, $ids) as $gone) { // taken off: the "tag is removed" / "leaves a list" triggers
                    Automation::fire($key === 'list' ? 'list_left' : 'tag_removed', $person, ['id' => $gone]);
                }
            }
        }

        return [$new['list'], $new['tag']];
    }

    protected function validated(Request $request, ?Person $person = null): array
    {
        $biz = $request->user()->company_id;

        $data = $request->validate([
            'first_name' => 'nullable|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'email' => ['nullable', 'email', 'required_without:phone',
                Rule::unique('people')->where('company_id', $biz)->whereNull('deleted_at')->ignore($person?->id)],
            'phone' => 'nullable|string|max:30|required_without:email',
            'is_subscribed' => 'boolean',
            'custom' => 'nullable|array',
            'custom.*' => 'nullable|string|max:2000',
            'handles' => 'nullable|array',
            'handles.messenger' => 'nullable|string|max:60',
            'handles.x' => 'nullable|string|max:60',
        ]);
        unset($data['custom']); // handled separately by customAnswers()
        if (array_key_exists('handles', $data)) {
            // the ids this person has on Messenger / X (WhatsApp uses the phone number); blanks are dropped
            $data['handles'] = array_filter(array_map(fn ($v) => trim((string) $v), $data['handles'] ?? []), fn ($v) => $v !== '') ?: null;
        }

        return $data;
    }

    /** Custom field answers from the request as [key => value], checked against the company's field definitions. */
    protected function customAnswers(Request $request): array
    {
        $answers = (array) $request->input('custom', []);
        $defs = PersonField::whereIn('key', array_keys($answers))->get()->keyBy('key');
        foreach ($answers as $key => $value) {
            abort_unless(isset($defs[$key]), 422, "Unknown custom field \"{$key}\".");
            $problem = trim((string) $value) === '' ? null : $defs[$key]->problemWith(trim((string) $value));
            abort_if($problem, 422, $problem);
        }

        return $answers;
    }

    /** Adds the custom answers to a person for the API response, as a {key: value} object. */
    protected function present(Person $person): Person
    {
        $person->setAttribute('custom', (object) $person->customMap());
        $person->unsetRelation('fieldValues');

        return $person;
    }
}
