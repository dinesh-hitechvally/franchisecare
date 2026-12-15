<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use App\Models\PeopleList;
use App\Models\Person;
use App\Models\PersonSource;
use App\Models\Tag;
use App\Services\Automation;
use App\Services\PersonSources;
use App\Services\Subscriptions;
use Illuminate\Support\Facades\DB;

/**
 * Turns the customers a platform returns into People, following the connection's settings.
 *
 *  - A person is matched by email (or by phone when the customer has no email). Nobody is duplicated.
 *  - A new person gets the connection's list and tags and is subscribed according to subscribe_mode:
 *      consent  only customers the platform says agreed to marketing (the safe default)
 *      all      everyone, except customers who opted out on the platform
 *  - An existing person is only completed: blank details are filled, nothing is overwritten, and a subscription is never
 *    switched on. The one change to a subscription is a customer who unsubscribed on the platform: they are unsubscribed here too.
 */
class Importer
{
    protected ?int $listId;

    protected array $tagIds = [];

    public function __construct(protected Integration $integration, protected ?int $syncId = null)
    {
        $companyId = $integration->company_id;

        $list = $integration->setting('list_id');
        $this->listId = $list && PeopleList::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($list)->exists() ? (int) $list : null;

        // every imported person carries a tag naming where they came from, plus any the person chose
        $names = array_merge([Providers::find($integration->provider)?->label() ?? $integration->provider], (array) $integration->setting('tags', []));
        foreach (array_unique(array_filter(array_map(fn ($n) => mb_substr(trim((string) $n), 0, 60), $names))) as $name) {
            // company_id is not mass-assignable, and a queue worker has no signed-in user to stamp it: set it explicitly
            $tag = Tag::withoutGlobalScopes()->where('company_id', $companyId)->where('name', $name)->first()
                ?? (new Tag(['name' => $name, 'color' => '#3f51b5']))->forceFill(['company_id' => $companyId]);
            $tag->exists || $tag->save();
            $this->tagIds[] = $tag->id;
        }
    }

    /** Whether a NEW person from this customer starts out subscribed. */
    protected function subscribes(?string $consent): bool
    {
        return match ($this->integration->setting('subscribe_mode', 'consent')) {
            'all' => $consent !== 'unsubscribed',
            default => $consent === 'subscribed',
        };
    }

    /**
     * @param  array  $stats  {fetched, created, updated, skipped}: counted on as customers are handled
     *
     * A page of customers is looked up together (the people who already exist, what they already have, where they come from) instead of
     * one query each, so a repeat sync of thousands of unchanged customers costs a handful of queries, not thousands.
     */
    public function import(array $customers, array &$stats): void
    {
        $page = $this->preload($customers);

        foreach ($customers as $customer) {
            $stats['fetched']++;
            try {
                $this->one($customer, $stats, $page);
            } catch (\Throwable $e) {
                report($e);
                $stats['skipped']++; // one bad customer must not stop the other thousands
            }
        }

        // the customers nothing changed for: "seen on the platform again" is one query for all of them
        if ($page['touch']) {
            PersonSource::withoutGlobalScope('company')->whereIn('id', $page['touch'])->update(['last_synced_at' => now(), 'updated_at' => now()]);
        }
    }

    /** The email a customer is matched by (lower case, valid), or null. */
    protected function emailOf(array $c): ?string
    {
        return ! empty($c['email']) && filter_var($c['email'], FILTER_VALIDATE_EMAIL) ? mb_strtolower($c['email']) : null;
    }

    protected function phoneOf(array $c): ?string
    {
        return ! empty($c['phone']) ? mb_substr($c['phone'], 0, 30) : null;
    }

    /**
     * What is already known about the customers of one page: the people who exist (by email, or by phone for customers without one),
     * which of the connection's tags and list they already have, and the rows saying they came from this connection.
     *
     * @return array{byEmail: array<string, Person>, byPhone: array<string, Person>, tags: array<int, array<int, int>>, lists: array<int, true>, sources: array<int, PersonSource>, touch: array<int, int>}
     */
    protected function preload(array $customers): array
    {
        $companyId = $this->integration->company_id;
        $emails = $phones = [];
        foreach ($customers as $c) {
            if ($email = $this->emailOf($c)) {
                $emails[] = $email;
            } elseif ($phone = $this->phoneOf($c)) {
                $phones[] = $phone;
            }
        }

        $people = collect();
        foreach (['email' => $emails, 'phone' => $phones] as $column => $values) {
            if ($values) {
                $people = $people->concat(Person::withoutGlobalScope('company')->where('company_id', $companyId)->whereIn($column, array_values(array_unique($values)))->get());
            }
        }

        $page = ['byEmail' => [], 'byPhone' => [], 'tags' => [], 'lists' => [], 'sources' => [], 'touch' => []];
        foreach ($people as $person) {
            $person->email && $page['byEmail'][mb_strtolower($person->email)] ??= $person;
            $person->phone && $page['byPhone'][$person->phone] ??= $person;
        }

        $ids = $people->pluck('id')->unique()->values()->all();
        if ($ids) {
            if ($this->tagIds) {
                foreach (DB::table('person_tag')->whereIn('person_id', $ids)->whereIn('tag_id', $this->tagIds)->get(['person_id', 'tag_id']) as $row) {
                    $page['tags'][$row->person_id][] = $row->tag_id;
                }
            }
            if ($this->listId) {
                foreach (DB::table('people_list_members')->whereIn('person_id', $ids)->where('people_list_id', $this->listId)->pluck('person_id') as $id) {
                    $page['lists'][$id] = true;
                }
            }
            $page['sources'] = PersonSource::withoutGlobalScope('company')->where('platform', $this->integration->provider)
                ->where('integration_id', $this->integration->id)->whereIn('person_id', $ids)->get()->keyBy('person_id')->all();
        }

        return $page;
    }

    protected function one(array $c, array &$stats, array &$page): void
    {
        $email = $this->emailOf($c);
        $phone = $this->phoneOf($c);
        if (! $email && ! $phone) {
            $stats['skipped']++; // nobody to send to

            return;
        }

        $companyId = $this->integration->company_id;
        $person = $email ? ($page['byEmail'][$email] ?? null) : ($page['byPhone'][$phone] ?? null);
        $created = ! $person;
        $changed = false; // an existing person: did anything about them change?

        if ($created) {
            $person = (new Person())->forceFill([
                'company_id' => $companyId, 'email' => $email, 'phone' => $phone, 'first_name' => $c['first_name'] ?? null, 'last_name' => $c['last_name'] ?? null,
                'source' => $this->integration->provider, 'is_subscribed' => $this->subscribes($c['consent'] ?? null),
            ]);
            $person->save();
            $stats['created']++;
            // the same customer again later on this page finds the person just made
            $email ? $page['byEmail'][$email] = $person : $page['byPhone'][$phone] = $person;
        } else {
            $fill = array_filter([
                'first_name' => $person->first_name ?: ($c['first_name'] ?? null),
                'last_name' => $person->last_name ?: ($c['last_name'] ?? null),
                'phone' => $person->phone ?: $phone,
            ]);
            $person->fill($fill);
            $changed = $person->isDirty();
            $person->save();
            if (($c['consent'] ?? null) === 'unsubscribed' && Subscriptions::set($person, false)) {
                $changed = true;
            }
        }

        // what the connection adds to everyone it brings in: its list and its tags (only what is not there already)
        $newLists = $this->listId && empty($page['lists'][$person->id]) ? [$this->listId] : [];
        $newTags = array_values(array_diff($this->tagIds, $page['tags'][$person->id] ?? []));
        if ($newLists) {
            $created ? $person->lists()->attach($newLists) : $person->lists()->syncWithoutDetaching($newLists);
            $page['lists'][$person->id] = true;
        }
        if ($newTags) {
            $created ? $person->tags()->attach($newTags) : $person->tags()->syncWithoutDetaching($newTags); // a new person has nothing to compare with: no need to look
            $page['tags'][$person->id] = array_merge($page['tags'][$person->id] ?? [], $newTags);
        }

        if (! $created) {
            ($changed || $newLists || $newTags) ? $stats['updated']++ : $stats['skipped']++;
        }

        // where this person comes from, with their id on the platform (a person found on several platforms keeps one row for each)
        $row = $page['sources'][$person->id] ?? null;
        $external = mb_substr((string) ($c['id'] ?? ''), 0, 191);
        if ($row && ! $changed && ! $newLists && ! $newTags && ($external === '' || $row->external_id === $external) && $row->label === mb_substr((string) $this->integration->name, 0, 255)) {
            $page['touch'][] = $row->id; // nothing to say but "seen again"
        } else {
            PersonSources::seen($person, $this->integration->provider, [
                'integration_id' => $this->integration->id, 'external_id' => $c['id'] ?? '', 'label' => $this->integration->name,
                'created' => $created, 'changed' => $changed || $newLists || $newTags, 'sync_id' => $this->syncId, 'direction' => 'in',
                'row' => $row, // already looked up (null: there is none), so it is not looked up again
            ]);
        }

        // joining a list or getting a tag can start workflows: only when the connection says so, so importing a whole store does not email everyone by surprise
        if ($this->integration->setting('run_automations', false)) {
            Automation::personChanged($person, $created, $newLists, $newTags);
        }
    }
}
