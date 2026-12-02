<?php

namespace App\Http\Controllers;

use App\Enums\ScrapeRequire;
use App\Enums\ScrapeSchedule;
use App\Enums\ScrapeStatus;
use App\Models\PeopleList;
use App\Models\ScrapeLog;
use App\Models\Tag;
use App\Services\Scrape\ScrapeSettings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The Scrap menu: the log of scraped people, and the settings that say how they are treated. */
class ScrapeController extends Controller
{
    public function logs(Request $request)
    {
        $request->validate(['status' => ['nullable', Rule::enum(ScrapeStatus::class)], 'from' => 'nullable|date', 'to' => 'nullable|date']);

        return ScrapeLog::query()
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('domain'), fn ($q, $v) => $q->where('domain', $v))
            ->when($request->query('from'), fn ($q, $v) => $q->where('created_at', '>=', $v.' 00:00:00'))
            ->when($request->query('to'), fn ($q, $v) => $q->where('created_at', '<=', $v.' 23:59:59'))
            ->when(trim((string) $request->query('search')), function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('email', 'like', $like)->orWhere('name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('source_url', 'like', $like));
            })
            ->latest('id')->paginate(30);
    }

    /** Counts for the last N days, and the websites that have been searched (for the filter). */
    public function summary(Request $request)
    {
        $days = min(365, max(1, (int) $request->query('days', 30)));
        $counts = ScrapeLog::where('created_at', '>=', now()->subDays($days))->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');

        return [
            'days' => $days,
            'added' => (int) ($counts['ADDED'] ?? 0), 'updated' => (int) ($counts['UPDATED'] ?? 0), 'skipped' => (int) ($counts['SKIPPED'] ?? 0), 'failed' => (int) ($counts['FAILED'] ?? 0),
            'fetched' => (int) ($counts['FETCHED'] ?? 0), 'searched' => (int) ($counts['SEARCHED'] ?? 0), 'discovered' => (int) ($counts['DISCOVERED'] ?? 0), 'not_read' => (int) (($counts['BLOCKED'] ?? 0) + ($counts['UNREACHABLE'] ?? 0)),
            'total' => (int) $counts->sum(),
            'domains' => ScrapeLog::whereNotNull('domain')->distinct()->orderBy('domain')->pluck('domain'),
        ];
    }

    public function settings(Request $request)
    {
        return ScrapeSettings::present($request->user()->company);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'tag_ids' => 'present|array|max:50', 'tag_ids.*' => 'integer',
            'list_ids' => 'present|array|max:50', 'list_ids.*' => 'integer',
            'update_existing' => 'required|boolean',
            'run_workflows' => 'required|boolean',
            'accept' => ['required', Rule::enum(ScrapeRequire::class)],
            'crawl_every' => ['required', Rule::enum(ScrapeSchedule::class)],
            'max_pages' => 'required|integer|min:1|max:30',
            'skip_role_emails' => 'required|boolean',
            'own_domain_only' => 'required|boolean',
            'blocked_domains' => 'present|array|max:200', 'blocked_domains.*' => 'nullable|string|max:255',
            'allowed_domains' => 'present|array|max:200', 'allowed_domains.*' => 'nullable|string|max:255',
            'blocked_sites' => 'present|array|max:200', 'blocked_sites.*' => 'nullable|string|max:255',
            'search_keywords' => 'present|array|max:20', 'search_keywords.*' => 'nullable|string|max:200',
            'search_api_key' => 'nullable|string|max:255',
            'remove_search_key' => 'nullable|boolean',
            'follow_links' => 'required|boolean',
            'discovery_per_run' => 'required|integer|min:1|max:500',
        ]);

        // only this company's own tags and lists (the models are scoped to it)
        $tags = array_values(array_unique($data['tag_ids']));
        $lists = array_values(array_unique($data['list_ids']));
        if (Tag::whereIn('id', $tags)->count() !== count($tags)) {
            throw ValidationException::withMessages(['tag_ids' => 'One of those tags does not exist any more.']);
        }
        if (PeopleList::whereIn('id', $lists)->count() !== count($lists)) {
            throw ValidationException::withMessages(['list_ids' => 'One of those lists does not exist any more.']);
        }
        $saved = ScrapeSettings::save($request->user()->company, [
            'tag_ids' => $tags, 'list_ids' => $lists,
            'search_keywords' => collect($data['search_keywords'])->map(fn ($k) => trim((string) $k))->filter()->unique()->values()->all(),
            // the key is write-only: left out it stays, given it is replaced, and it is removed only on request
            ...(filled($data['search_api_key'] ?? null) ? ['search_api_key' => trim($data['search_api_key'])] : ($request->boolean('remove_search_key') ? ['search_api_key' => ''] : [])),
            'blocked_domains' => ScrapeSettings::cleanDomains($data['blocked_domains']), 'allowed_domains' => ScrapeSettings::cleanDomains($data['allowed_domains']), 'blocked_sites' => ScrapeSettings::cleanDomains($data['blocked_sites']),
        ] + $data);

        return ScrapeSettings::present($request->user()->company->refresh());
    }
}
