<?php

namespace App\Http\Controllers;

use App\Jobs\CrawlScrapeDomainJob;
use App\Jobs\DiscoverScrapeSitesJob;
use App\Models\ScrapeDomain;
use App\Services\Scrape\ScrapeSettings;
use App\Services\Scrape\SiteDiscovery;
use App\Services\UrlGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The websites the crawler searches (Scrap → Scrap settings). The ones somebody listed are a strict allow-list: with any listed, only those
 * are searched. With none listed, the crawler finds websites itself (web search and links); those are "found" websites.
 */
class ScrapeDomainController extends Controller
{
    /** The websites somebody listed. */
    public function index()
    {
        return ScrapeDomain::where('source', 'LISTED')->orderBy('host')->get()->map(fn ($d) => $this->present($d))->values();
    }

    /** The websites the crawler found by itself, a page at a time. */
    public function found(Request $request)
    {
        $page = ScrapeDomain::where('source', 'FOUND')
            ->when(trim((string) $request->query('search')), fn ($q, $v) => $q->where('host', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->orderByDesc('id')->paginate(30);
        $page->getCollection()->transform(fn ($d) => $this->present($d));

        return $page;
    }

    /** Adds websites, one per line: "example.com", "https://example.com/team"… Each is checked, and the ones that cannot be added are reported. */
    public function store(Request $request)
    {
        $data = $request->validate(['urls' => 'required']);
        $tokens = is_array($data['urls']) ? $data['urls'] : preg_split('/[\r\n,;]+/', (string) $data['urls'], -1, PREG_SPLIT_NO_EMPTY);
        abort_if(count($tokens) > 100, 422, 'Add at most 100 websites at a time.');

        $room = (int) config('scrape.max_domains') - ScrapeDomain::where('source', 'LISTED')->count();
        $blocked = ScrapeSettings::get($request->user()->company)['blocked_sites'];
        $have = ScrapeDomain::pluck('source', 'host')->all(); // host => LISTED | FOUND
        $added = 0;
        $skipped = [];
        foreach ($tokens as $input) {
            $input = trim((string) $input);
            $url = preg_match('~^https?://~i', $input) ? $input : 'https://'.$input;
            $host = Str::lower((string) preg_replace('/^www\./i', '', (string) parse_url($url, PHP_URL_HOST)));

            if (! preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9\-]+)+$/', $host)) {
                $skipped[] = ['input' => $input, 'reason' => 'That is not a website address.'];
            } elseif (ScrapeSettings::listed($host, $blocked)) {
                $skipped[] = ['input' => $input, 'reason' => 'This website is on the blocked list in Scrap settings.'];
            } elseif (($have[$host] ?? null) === 'LISTED') {
                $skipped[] = ['input' => $input, 'reason' => 'Already in the list.'];
            } elseif ($room <= 0) {
                $skipped[] = ['input' => $input, 'reason' => 'The list is full ('.config('scrape.max_domains').' websites).'];
            } else {
                try {
                    UrlGuard::assertPublicHost($host);
                } catch (InvalidArgumentException $e) {
                    $skipped[] = ['input' => $input, 'reason' => $e->getMessage()];

                    continue;
                }
                $start = mb_substr(strtolower((string) parse_url($url, PHP_URL_SCHEME)).'://'.strtolower((string) parse_url($url, PHP_URL_HOST)).(parse_url($url, PHP_URL_PORT) ? ':'.parse_url($url, PHP_URL_PORT) : '').rtrim((string) parse_url($url, PHP_URL_PATH), '/'), 0, 500);
                if (isset($have[$host])) { // one the crawler had found: now it is listed, so it is kept and searched like any other
                    ScrapeDomain::where('host', $host)->first()?->forceFill(['url' => $start, 'source' => 'LISTED', 'found_via' => null])->save();
                } else {
                    ScrapeDomain::create(['url' => $start, 'host' => $host]);
                }
                $have[$host] = 'LISTED';
                $added++;
                $room--;
            }
        }

        return response()->json(['added' => $added, 'skipped' => $skipped, 'domains' => $this->index()], 201);
    }

    public function update(Request $request, ScrapeDomain $domain)
    {
        $data = $request->validate(['status' => ['required', Rule::in(ScrapeDomain::STATUSES)]]);
        $domain->forceFill(['status' => $data['status']])->save();

        return $this->present($domain);
    }

    public function destroy(ScrapeDomain $domain)
    {
        $domain->delete();

        return response()->noContent();
    }

    /** Never search this website again: it goes on the blocked list and off this list. */
    public function block(Request $request, ScrapeDomain $domain)
    {
        $company = $request->user()->company;
        $settings = ScrapeSettings::get($company);
        ScrapeSettings::save($company, ['blocked_sites' => array_values(array_unique([...$settings['blocked_sites'], $domain->host]))]);
        $domain->delete();

        return response()->noContent();
    }

    /** Searches one website now. */
    public function crawl(Request $request, ScrapeDomain $domain)
    {
        $this->assertReady($request);
        abort_if($domain->status !== 'ACTIVE', 422, 'This website is paused. Resume it first.');
        abort_if($domain->run_state !== 'IDLE', 422, 'It is already waiting for its search or being searched.');
        CrawlScrapeDomainJob::start($domain);

        return $this->present($domain->fresh());
    }

    /**
     * Searches now. With websites listed: each listed website. With none: a discovery run, which searches the web for the company's words and
     * then searches the websites it has found.
     */
    public function crawlAll(Request $request)
    {
        $this->assertReady($request);
        $company = $request->user()->company;

        if (SiteDiscovery::active($company)) {
            DiscoverScrapeSitesJob::dispatch($company->id);

            return ['mode' => 'DISCOVERY', 'queued' => 0];
        }
        $queued = 0;
        foreach (ScrapeDomain::where('source', 'LISTED')->where('status', 'ACTIVE')->where('run_state', 'IDLE')->get() as $domain) {
            CrawlScrapeDomainJob::start($domain);
            $queued++;
        }

        return ['mode' => 'LISTED', 'queued' => $queued];
    }

    protected function assertReady(Request $request): void
    {
        abort_unless(ScrapeSettings::get($request->user()->company)['enabled'], 422, 'Scraping is switched off in Scrap settings, so a search would add nobody.');
    }

    protected function present(ScrapeDomain $d): array
    {
        return ['id' => $d->id, 'url' => $d->url, 'host' => $d->host, 'source' => $d->source, 'found_via' => $d->found_via, 'status' => $d->status, 'run_state' => $d->run_state, 'last_run_at' => $d->last_run_at, 'last_result' => $d->last_result];
    }
}
