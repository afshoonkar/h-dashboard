<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\Backup\BackupRunStatus;
use App\Services\Backup\BackupService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Issue #2056 — the missing other half of the backup automation.
 *
 * `backup:prune-archives` has cleaned leftovers on a schedule since #1692,
 * while creation stayed behind an admin remembering to click. This command is
 * the thin nightly wrapper around the existing engine `BackupService::exportAll()`.
 *
 * Owner decisions (asgarimehdi, 2026-12-01):
 * - daily at 02:00, `withoutOverlapping(120)` in `bootstrap/app.php`;
 * - keep the latest 14 archives, enforced by the SHARED prune implementation;
 * - write them under `storage/app/private/backup/scheduled/`, never beside the
 *   manual/download archives;
 * - no admin listing/downloads and no off-host copy (#958 stays open) — a
 *   local backup does not survive losing the host or its disk;
 * - record every attempt for the admin backup page, and notify admins after
 *   TWO consecutive failures, deduped per failure streak.
 */
class CreateBackup extends Command
{
    /**
     * The schedule's `withoutOverlapping()` is only read on the
     * `Schedule::run()` path, so a manual `php artisan backup:create` would
     * otherwise race the nightly run and produce two full exports at once
     * (#1305's lesson). This lock closes that path.
     */
    public const LOCK_KEY = 'command:backup:create';

    /**
     * Deliberately longer than the schedule's `withoutOverlapping(120)` and
     * than any realistic full export, so a crashed run's lock expires before
     * the next night instead of at the next night's start.
     */
    public const LOCK_TTL_SECONDS = 2 * 60 * 60;

    /**
     * How many scheduled archives survive a run (owner decision 2).
     */
    public const KEEP_ARCHIVES = 14;

    /**
     * Two consecutive failed executions is the alert threshold (owner
     * decision 6), and a success resets the streak.
     */
    public const FAILURE_NOTIFICATION_THRESHOLD = 2;

    protected $signature = 'backup:create
                            {--dry-run : فقط گزارش می‌دهد، آرشیوی ساخته نمی‌شود}';

    protected $description = 'Create the scheduled full backup archive';

    public function handle(BackupService $backups, BackupRunStatus $status): int
    {
        if ((bool) $this->option('dry-run')) {
            return $this->reportDryRun($backups);
        }

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);

        // A scheduled run's output goes to /dev/null, so log the skip too.
        if (! $lock->get()) {
            $this->warn('یک اجرای دیگر بک‌آپ در جریان است — این اجرا رد شد.');
            Log::warning('backup:create skipped: another run holds '.self::LOCK_KEY);

            return self::SUCCESS;
        }

        try {
            try {
                $archive = $backups->exportAll($backups->scheduledBackupPath());
            } catch (Throwable $exception) {
                $this->recordFailure($status, $exception);

                return self::FAILURE;
            }

            $removed = $backups->pruneScheduledArchives(self::KEEP_ARCHIVES);

            $status->recordSuccess($archive->filename, $archive->rowCount());

            ActivityLogService::logAs(
                null,
                'backup',
                null,
                sprintf(
                    'بک‌آپ زمان‌بندی‌شده تهیه شد: %d ردیف در %d جدول.',
                    $archive->rowCount(),
                    count($archive->tables),
                ),
            );

            $this->info(sprintf('بک‌آپ زمان‌بندی‌شده تهیه شد: %s', $archive->filename));

            if ($removed !== []) {
                $this->line(sprintf('%d آرشیو قدیمی خارج از پنجرهٔ نگهداری حذف شد.', count($removed)));
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    /**
     * Report the destination and retention without writing anything.
     */
    private function reportDryRun(BackupService $backups): int
    {
        $directory = $backups->scheduledBackupPath();
        $existing = count(glob($directory.'/backup-*.zip') ?: []);

        $this->info("پوشهٔ بک‌آپ زمان‌بندی‌شده: {$directory}");
        $this->line("آرشیوهای موجود: {$existing}");
        $this->line('نگهداری: '.self::KEEP_ARCHIVES.' آرشیو آخر');
        $this->info('اجرای آزمایشی — آرشیوی ساخته نشد.');

        return self::SUCCESS;
    }

    /**
     * Record the attempt for the admin page and alert after the threshold.
     *
     * Recording must never mask the original failure: if the status marker
     * itself cannot be written (the disk may be the thing that failed), the
     * error is still logged and printed, and the command still exits non-zero.
     */
    private function recordFailure(BackupRunStatus $status, Throwable $exception): void
    {
        $message = $exception->getMessage() !== '' ? $exception->getMessage() : $exception::class;

        $this->error('بک‌آپ زمان‌بندی‌شده شکست خورد: '.$message);
        Log::error('backup:create failed: '.$message);

        try {
            $status->recordFailure($message);
        } catch (Throwable $statusError) {
            Log::error('backup:create could not record its failure: '.$statusError->getMessage());

            return;
        }

        $current = $status->read();

        if ($current['consecutive_failures'] >= self::FAILURE_NOTIFICATION_THRESHOLD) {
            $this->notifyAdmins($current, $message);
        }
    }

    /**
     * One notification per admin per failure STREAK.
     *
     * `dedupe_key` is stable for the whole streak and changes only when a
     * success moves `last_success_at`: retries of the same outage collapse to
     * one row, and the next outage after recovery is a new event.
     *
     * @param  array{last_success_at: string|null, consecutive_failures: int}  $status
     */
    private function notifyAdmins(array $status, string $message): void
    {
        $dedupeKey = 'backup:scheduled-failure:'.($status['last_success_at'] ?? 'never');

        $adminIds = User::query()
            ->whereHas('roles', fn (Builder $query) => $query->where('roles.name', 'admin'))
            ->orderBy('users.id')
            ->pluck('users.id');

        foreach ($adminIds as $adminId) {
            try {
                NotificationService::send(
                    (int) $adminId,
                    'backup',
                    'بک‌آپ خودکار شکست خورد',
                    sprintf(
                        'بک‌آپ زمان‌بندی‌شدهٔ روزانه %d بار پیاپی شکست خورده است. آخرین خطا: %s',
                        $status['consecutive_failures'],
                        $message,
                    ),
                    'o-exclamation-triangle',
                    'text-error',
                    route('backup'),
                    [
                        'consecutive_failures' => $status['consecutive_failures'],
                        'last_error' => $message,
                    ],
                    $dedupeKey,
                );
            } catch (Throwable $exception) {
                // The backup already failed; an alerting failure must not turn
                // into a second, unrelated one for the scheduler.
                Log::error('backup:create could not notify admin '.$adminId.': '.$exception->getMessage());
            }
        }
    }
}
