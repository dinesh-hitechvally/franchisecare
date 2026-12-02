<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('campaigns:dispatch-scheduled')->everyMinute()->withoutOverlapping();

Schedule::command('automation:process')->everyMinute()->withoutOverlapping();

// "a date arrives" and "has not opened emails" workflows: checked once a day (server time, UTC)
Schedule::command('automation:time-triggers')->dailyAt('00:15')->withoutOverlapping();

// old logs are deleted according to config/retention.php; failed jobs, finished batches and used password-reset tokens do not pile up either
Schedule::command('data:prune')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=336')->dailyAt('03:40');
Schedule::command('queue:prune-batches --hours=48')->dailyAt('03:45');
Schedule::command('auth:clear-resets')->dailyAt('03:50');

// sign-in tokens that have expired are deleted, so the table does not fill with them
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// connected stores (Shopify, WooCommerce, WordPress, Magento): each connection syncs at its own pace; this only starts the ones that are due
Schedule::command('integrations:sync')->everyFifteenMinutes()->withoutOverlapping();

// the websites listed under Scrap are searched for contact details by the companies that chose to search automatically
Schedule::command('scrape:crawl')->hourly()->withoutOverlapping();
