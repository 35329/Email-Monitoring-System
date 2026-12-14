<?php

namespace App\Monitoring;

use App\Http\Controllers\SettingsController;
use App\Models\MonitoringJob;
use Illuminate\Support\Facades\Log;

/**
 * Extra sending processes for one cron pass ("max concurrent connections" in Settings).
 * They are plain `php artisan ehm:send` children of the cron process: no daemon, no queue
 * service. They end before the pass does. If the host forbids proc_open, the pass simply runs
 * with one process.
 */
final class Helpers
{
    /** @var list<resource> */
    private array $processes = [];

    /** How many helpers this pass should start: connections - 1, only when there is work. */
    public static function wanted(): int
    {
        $connections = (int) (SettingsController::monitoringSettings()['max_concurrent_connections'] ?? 1);
        $queued = MonitoringJob::where('status', 'QUEUED')->where('available_at', '<=', now())->count();
        $batch = max(1, (int) SettingsController::monitoringSettings()['batch_size']);

        // No point starting a helper that would find nothing to send.
        return max(0, min($connections - 1, (int) ceil($queued / $batch) - 1, 9));
    }

    public static function available(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
    }

    public function start(int $count, int $sendSeconds): int
    {
        if ($count < 1 || ! self::available()) {
            return 0;
        }
        $log = storage_path('logs/cron-helpers.log');
        $cmd = [PHP_BINARY, base_path('artisan'), 'ehm:send', '--seconds='.$sendSeconds];
        for ($i = 0; $i < $count; $i++) {
            $p = @proc_open($cmd, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, base_path());
            if (! is_resource($p)) {
                Log::warning('Could not start a sending helper; continuing with fewer processes.');
                break;
            }
            $this->processes[] = $p;
        }

        return count($this->processes);
    }

    /**
     * Waits for every helper (they stop on their own at their send deadline).
     *
     * @return list<string> the locked_by names the helpers used, to release what a crashed one held
     */
    public function wait(): array
    {
        $owners = [];
        foreach ($this->processes as $p) {
            $pid = proc_get_status($p)['pid'] ?? null;
            if ($pid) {
                $owners[] = substr(gethostname().':'.$pid, 0, 64);
            }
            proc_close($p);
        }
        $this->processes = [];

        return $owners;
    }
}
