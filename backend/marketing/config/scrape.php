<?php

/*
|--------------------------------------------------------------------------
| The contact crawler (Scrap → Scrap settings → Websites to search)
|--------------------------------------------------------------------------
|
| It reads a few contact-like pages of each website, politely: it follows each site's robots.txt, waits between requests, and identifies
| itself. People it finds are added not subscribed. With websites listed it searches only those; with none listed it finds websites itself,
| through a web search for your words and through links on the pages it reads.
|
*/

return [
    // how the crawler introduces itself to the websites it reads
    'user_agent' => env('SCRAPE_USER_AGENT', 'MarketingContactBot/1.0'),

    // seconds to wait between two requests to the same website (a site's own Crawl-delay is respected too, up to 5)
    'delay' => (float) env('SCRAPE_DELAY', 1),

    // a page is read for at most this many bytes
    'max_bytes' => (int) env('SCRAPE_MAX_BYTES', 1500000),

    // seconds to wait for one page
    'timeout' => (int) env('SCRAPE_TIMEOUT', 10),

    // the most websites one company may list by hand
    'max_domains' => (int) env('SCRAPE_MAX_DOMAINS', 200),

    // the most websites the crawler may remember having found for one company (it stops finding more at this number)
    'max_found' => (int) env('SCRAPE_MAX_FOUND', 5000),

    // new websites taken from the links of one website in one search
    'links_per_site' => (int) env('SCRAPE_LINKS_PER_SITE', 5),

    // the web search service (Brave Search API): the address, and results asked for per search words (at most 20)
    'search_endpoint' => env('SCRAPE_SEARCH_ENDPOINT', 'https://api.search.brave.com/res/v1/web/search'),
    'search_results' => (int) env('SCRAPE_SEARCH_RESULTS', 20),

    // websites that are never worth searching for a company's contacts: social networks, search engines, big platforms, hosting and standards sites
    'ignore_hosts' => [
        'facebook.com', 'fb.com', 'instagram.com', 'twitter.com', 'x.com', 'linkedin.com', 'youtube.com', 'youtu.be', 'tiktok.com', 'pinterest.com',
        'reddit.com', 'tumblr.com', 'snapchat.com', 'whatsapp.com', 'wa.me', 't.me', 'telegram.org', 'discord.com', 'flickr.com', 'vimeo.com',
        'google.com', 'goo.gl', 'g.page', 'bing.com', 'yahoo.com', 'duckduckgo.com', 'baidu.com', 'yandex.com', 'brave.com',
        'wikipedia.org', 'wikimedia.org', 'wikihow.com', 'archive.org', 'amazon.com', 'ebay.com', 'etsy.com', 'alibaba.com', 'aliexpress.com',
        'apple.com', 'microsoft.com', 'github.com', 'gitlab.com', 'medium.com', 'quora.com', 'yelp.com', 'tripadvisor.com', 'trustpilot.com',
        'wordpress.com', 'wordpress.org', 'blogspot.com', 'wixsite.com', 'wix.com', 'squarespace.com', 'weebly.com', 'shopify.com', 'godaddy.com',
        'cloudflare.com', 'schema.org', 'w3.org', 'gravatar.com', 'googleapis.com', 'gstatic.com', 'jquery.com', 'bootstrapcdn.com', 'fontawesome.com',
        'paypal.com', 'stripe.com', 'mailchimp.com', 'eventbrite.com', 'goodreads.com', 'imdb.com',
    ],
];
