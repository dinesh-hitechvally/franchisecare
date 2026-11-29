<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Deletes records older than the days set in config/retention.php, a few thousand at a time so no table is locked for long. */
class PruneOldData extends Command
{
    protected $signature = 'data:prune {--dry-run : Only count what would be deleted} {--chunk=5000 : Rows deleted per query}';

    protected $description = 'Delete old logs and history according to config/retention.php';

    public function handle(): int
    {
        $chunk = max(100, (int) $this->option('chunk'));
        $dry = (bool) $this->option('dry-run');
        $rows = [];

        foreach ((array) config('retention.rules', []) as $name => $rule) {
            $days = (int) ($rule['days'] ?? 0);
            if ($days <= 0) {
                $rows[] = [$name, 'kept for ever', '', '-'];

                continue;
            }
            $cutoff = now()->subDays($days);
            $total = 0;

            foreach ((array) ($rule['tables'] ?? []) as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $old = fn () => DB::table($table)->where('created_at', '<', $cutoff);
                if ($dry) {
                    $total += $old()->count();

                    continue;
                }
                do {
                    $deleted = $old()->limit($chunk)->delete(); // hard delete: these are logs, not records people restore
                    $total += $deleted;
                } while ($deleted >= $chunk);
            }
            $rows[] = [$name, "older than $days days", $cutoff->toDateString(), ($dry ? 'would delete ' : 'deleted ').$total];
        }

        $this->table(['Records', 'Rule', 'Before', 'Result'], $rows);

        return self::SUCCESS;
    }
}
