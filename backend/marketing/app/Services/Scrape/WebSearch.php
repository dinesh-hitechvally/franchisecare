<?php

namespace App\Services\Scrape;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** A web search for some words (the Brave Search API), to find websites to look for contacts on. The key belongs to the company. */
class WebSearch
{
    public function __construct(protected string $key)
    {
    }

    /**
     * The addresses of the pages the search returned. Throws a message fit to show: a refused key, a busy service, or no answer.
     *
     * @return list<string>
     */
    public function search(string $words): array
    {
        try {
            $res = Http::withHeaders(['Accept' => 'application/json', 'X-Subscription-Token' => $this->key])->timeout(15)
                ->get((string) config('scrape.search_endpoint'), ['q' => $words, 'count' => max(1, min(20, (int) config('scrape.search_results')))]);
        } catch (ConnectionException) {
            throw new RuntimeException('the search service did not answer.');
        }

        if (in_array($res->status(), [401, 403], true)) {
            throw new RuntimeException('the search service refused the key.', 401);
        }
        if ($res->status() === 429) {
            throw new RuntimeException('the search service is limiting requests right now.');
        }
        if (! $res->successful()) {
            throw new RuntimeException('the search service answered HTTP '.$res->status().'.');
        }

        return collect($res->json('web.results') ?? [])->pluck('url')->filter(fn ($u) => is_string($u) && $u !== '')->values()->all();
    }
}
