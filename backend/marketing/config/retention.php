<?php

/*
|--------------------------------------------------------------------------
| How long old records are kept
|--------------------------------------------------------------------------
|
| `php artisan data:prune` (run every night by the scheduler) deletes rows older than this many days. 0 keeps them for ever.
|
| The defaults remove only operational records nobody reads after a while. Records people look at or add up stay until you choose otherwise:
| the totals on a connection ("Imported", "Exported") are counted from its sync rows and sync events, and a campaign's report from its
| message logs, so deleting those makes the numbers smaller. The *_history tables (change history) are never pruned: that history is
| meant to be kept.
|
*/

return [
    'rules' => [
        'activity_logs' => ['days' => (int) env('RETENTION_ACTIVITY_LOGS_DAYS', 365), 'tables' => ['activity_logs']],
        'webhook_deliveries' => ['days' => (int) env('RETENTION_WEBHOOK_DELIVERIES_DAYS', 30), 'tables' => ['webhook_deliveries']],
        'scrape_logs' => ['days' => (int) env('RETENTION_SCRAPE_LOGS_DAYS', 365), 'tables' => ['scrape_logs']],
        'automation_history' => ['days' => (int) env('RETENTION_AUTOMATION_HISTORY_DAYS', 365), 'tables' => ['automation_history']],

        // off by default: deleting these lowers the totals shown on a connection
        'integration_syncs' => ['days' => (int) env('RETENTION_INTEGRATION_SYNCS_DAYS', 0), 'tables' => ['integration_syncs']],
        'person_sync_events' => ['days' => (int) env('RETENTION_PERSON_SYNC_EVENTS_DAYS', 0), 'tables' => ['person_sync_events']],

        // off by default: deleting these changes the numbers of old campaign reports
        'message_logs' => ['days' => (int) env('RETENTION_MESSAGE_LOGS_DAYS', 0), 'tables' => ['email_logs', 'sms_logs', 'push_logs', 'social_logs']],
        'click_events' => ['days' => (int) env('RETENTION_CLICK_EVENTS_DAYS', 0), 'tables' => ['click_events']],
    ],
];
