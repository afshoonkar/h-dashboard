<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * The outcome of the automatic daily backup (#2056).
 *
 * The scheduled command writes a small JSON marker after every attempt, and
 * the admin backup page reads it. A marker file — not an `activity_log` row —
 * because the page needs the STRUCTURED result (status, error, streak), and
 * the activity log's `type` filter has no `backup` entry: a row written there
 * would only be visible under "all", with no label to find it by.
 *
 * The path is resolved on every call, never cached in a constructor, so a test
 * that moves `storage_path()` (`InteractsWithBackupFiles::useIsolatedBackupStorage()`)
 * still reads and writes its own copy.
 */
class BackupRunStatus
{
    /**
     * The marker lives INSIDE the scheduled directory, beside the archives it
     * describes. `pruneScheduledArchives()` only matches `backup-*` files, so
     * the marker is never swept, and keeping it here means "delete the
     * scheduled directory" also clears the status instead of leaving a
     * confident lie behind.
     */
    public function statusPath(): string
    {
        return storage_path('app/private/backup/scheduled/status.json');
    }

    /**
     * The current status, with defaults filled in for a machine that has never
     * run a scheduled backup.
     *
     * @return array{
     *     last_attempt_at: string|null,
     *     last_status: string|null,
     *     last_success_at: string|null,
     *     last_error: string|null,
     *     last_archive: string|null,
     *     last_rows: int|null,
     *     consecutive_failures: int
     * }
     */
    public function read(): array
    {
        $defaults = [
            'last_attempt_at' => null,
            'last_status' => null,
            'last_success_at' => null,
            'last_error' => null,
            'last_archive' => null,
            'last_rows' => null,
            'consecutive_failures' => 0,
        ];

        $path = $this->statusPath();

        if (! is_file($path)) {
            return $defaults;
        }

        $contents = @file_get_contents($path);
        $decoded = is_string($contents) ? json_decode($contents, true) : null;

        if (! is_array($decoded)) {
            return $defaults;
        }

        return [
            'last_attempt_at' => $this->stringOrNull($decoded['last_attempt_at'] ?? null),
            'last_status' => $this->stringOrNull($decoded['last_status'] ?? null),
            'last_success_at' => $this->stringOrNull($decoded['last_success_at'] ?? null),
            'last_error' => $this->stringOrNull($decoded['last_error'] ?? null),
            'last_archive' => $this->stringOrNull($decoded['last_archive'] ?? null),
            'last_rows' => is_numeric($decoded['last_rows'] ?? null) ? (int) $decoded['last_rows'] : null,
            'consecutive_failures' => max(0, (int) ($decoded['consecutive_failures'] ?? 0)),
        ];
    }

    /**
     * A successful attempt: it resets the consecutive-failure streak, which is
     * also what lets the NEXT streak notify again (see the dedupe key).
     */
    public function recordSuccess(string $archive, int $rows): void
    {
        $now = now()->toIso8601String();

        $this->write(array_merge($this->read(), [
            'last_attempt_at' => $now,
            'last_status' => 'success',
            'last_success_at' => $now,
            'last_error' => null,
            'last_archive' => $archive,
            'last_rows' => $rows,
            'consecutive_failures' => 0,
        ]));
    }

    /**
     * A failed attempt: the streak grows and the error is kept for the page.
     */
    public function recordFailure(string $error): void
    {
        $status = $this->read();

        $this->write(array_merge($status, [
            'last_attempt_at' => now()->toIso8601String(),
            'last_status' => 'failure',
            'last_error' => mb_substr($error, 0, 2000),
            'consecutive_failures' => $status['consecutive_failures'] + 1,
        ]));
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function write(array $status): void
    {
        $path = $this->statusPath();
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("پوشهٔ وضعیت بک‌آپ ساخته نشد: {$directory}");
        }

        $json = json_encode($status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $partial = $path.'.part';

        if (file_put_contents($partial, $json) === false) {
            throw new RuntimeException("وضعیت بک‌آپ نوشته نشد: {$path}");
        }

        if (! rename($partial, $path)) {
            @unlink($partial);

            throw new RuntimeException("وضعیت بک‌آپ نهایی نشد: {$path}");
        }
    }
}
