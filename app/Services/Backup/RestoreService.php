<?php

namespace App\Services\Backup;

use App\Console\Commands\PruneStaleCache;
use App\Exceptions\BackupValidationException;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\AttachmentFiles;
use App\Support\AttachmentPath;
use App\Support\Backup\RestoreResult;
use App\Support\Backup\TableRegistry;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Restores a backup file.
 *
 * The restore is ATOMIC: the validation runs first, and the whole
 * replacement happens inside ONE database transaction. Any error — a broken
 * file, a missing reference, a constraint the database refuses — rolls the
 * transaction back, so the tables are exactly as they were.
 *
 * Foreign-key enforcement is ALWAYS ON. There is no `session_replication_role`,
 * no superuser, no `Schema::disableForeignKeyConstraints()` anywhere in this
 * path: the order of the statements is what makes the restore legal.
 *
 * ## Streaming (issue #1418)
 *
 * Rows are read from a {@see BackupSource} twice: once to stage the file's
 * ids, once to write buffered chunks. Nothing here holds a whole table.
 *
 * The per-table delete cannot be `whereNotIn('id', $ids)`: Postgres refuses
 * a statement with more than 65,535 bind parameters, and a chunked
 * `whereNotIn` is a correctness bug (the first chunk would delete rows that
 * belong to a later one). The ids are staged in a transaction-local temp
 * table and the delete is an anti-join.
 *
 * ## Revoking the grants and the web sessions of the replaced accounts
 * (owner decisions Q2-(a) and #1979)
 *
 * Replacing the `users` table replaces the ACCOUNTS, while the tables that
 * point at an account are NOT part of the backup and have no foreign key to
 * `users`:
 *
 * - `model_has_roles` / `model_has_permissions` — polymorphic (`model_type` +
 *   `model_id`), so the database cannot cascade a replaced account,
 * - `personal_access_tokens` — polymorphic as well (`tokenable_type` +
 *   `tokenable_id`), so no FK protects a token either,
 * - the session store — a web session carries the account id in its payload
 *   (`login_web_<hash>`) and lives in a row/file/cache key that is not part of
 *   the backup.
 *
 * Left alone, those rows keep the numeric id and re-bind to whoever holds
 * that id after the restore — a former staff member's mobile token or browser
 * session, or one leaked from another instance, becomes a live session for a
 * different account (an admin one, when the ids line up). A restore therefore
 * REVOKES the grants and the web sessions of every account that existed
 * BEFORE it: every one of those ids is either re-upserted from the file or
 * deleted by it, and neither may keep a token, a role or a browser session it
 * did not carry.
 *
 * The set is deliberately the PRE-restore ids, not only the ids in the file.
 * Role re-sync stays out of scope (Q2-(a)): no role is backfilled, so the
 * admin assigns roles again after a `users` restore, and both the Flutter app
 * and the browser have to log in again.
 *
 * The restoring admin's own session is kept: the session id is excluded from
 * the revocation. The admin has already confirmed the warning, and throwing
 * them out mid-request adds no security (the cookie is theirs). Note that
 * `AuthenticateSession` still compares the stored password hash on the next
 * request: a backup from this same database keeps the admin signed in, while a
 * backup from another instance with a different hash logs them out through
 * that middleware, not through this revocation.
 *
 * `database` sessions are deleted inside the restore transaction, so a
 * rollback restores them. `file` and `redis` stores are not transactional, so
 * they are purged in `DB::afterCommit` — a rolled-back restore touches
 * neither. An unknown driver fails closed with a `RuntimeException`; `array`
 * (the test driver) is a no-op.
 *
 * `tokenable_type` and `model_type` hold the raw FQCN `App\Models\User`: no
 * morph map is registered. If `personal_access_tokens` or the session store is
 * ever registered in {@see TableRegistry}, this revocation has to be
 * re-examined — restoring back-up tokens or sessions would re-open the
 * re-binding hazard it closes.
 *
 * ## Files and caches (issue #1776)
 *
 * The replacement stays RAW on purpose. A model-driven delete would fire
 * `HardwareAuditObserver` — writing phantom `hardware_audits` rows after that
 * table has already been emptied — and `Ticket::deleting` would delete the
 * files of the rows the SAME file is about to re-insert.
 *
 * So only the files that lost their last row are removed: the set difference
 * between the paths before the replace and the paths the restored rows still
 * reference. That is what keeps a full restore from destroying the files its
 * own rows return with.
 *
 * The cleanup and the cache invalidation run in `DB::afterCommit`: files and
 * caches are not transactional, and a rolled-back restore must touch neither.
 * All registered namespaces are bumped (over-invalidation is harmless;
 * under-invalidation is the bug this closes).
 *
 * `attachments:prune-orphans` remains a MANUAL sweep — it is still not
 * scheduled — and this path only covers the rows a restore itself drops.
 */
class RestoreService
{
    /**
     * How many ids are staged per temp-table insert.
     */
    private const ID_CHUNK_SIZE = 5000;

    /**
     * How many bind parameters a write statement may carry.
     *
     * Postgres refuses a statement above 65,535 parameters. 60,000 leaves a
     * margin, and the computed per-table cap protects a wide table whose
     * 500-row chunk would exceed it.
     */
    private const PARAMETER_BUDGET = 60000;

    /**
     * The preferred number of rows per insert/upsert statement.
     */
    private const ROW_CHUNK_SIZE = 500;

    /**
     * How many attachment rows are read per snapshot chunk.
     */
    private const PATH_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly BackupArchiveReader $reader,
        private readonly BackupImportValidator $validator,
        private readonly TableRegistry $registry,
    ) {}

    /**
     * Restore an archive from disk.
     *
     * An archive with one table is a per-table backup; an archive with a
     * manifest (or with more than one table) is a full backup.
     *
     * The `$table` argument FORCES the per-table path: the settings page
     * knows which table the admin picked, and a full archive uploaded by
     * mistake must not replace all 32 tables.
     *
     * @throws BackupValidationException
     */
    public function restoreArchive(string $path, ?string $table = null): RestoreResult
    {
        $archive = $this->reader->inspect($path);
        $source = new ArchiveBackupSource($this->reader, $path, $archive['tables']);

        if ($table !== null) {
            if (! in_array($table, $archive['tables'], true)) {
                throw new BackupValidationException("جدول «{$table}» در فایل بک‌آپ نیست.");
            }

            return $this->restoreTable($table, $source);
        }

        if ($archive['full']) {
            return $this->restoreFull($source);
        }

        return $this->restoreTable($archive['tables'][0], $source);
    }

    /**
     * Replace ONE table with the rows of a file.
     *
     * The rows that are not in the file are deleted, the rows that are in it
     * are inserted or updated — in one transaction.
     *
     * @param  BackupSource|list<array<string, mixed>>  $rows
     *
     * @throws BackupValidationException
     */
    public function restoreTable(string $table, BackupSource|array $rows): RestoreResult
    {
        $source = $rows instanceof BackupSource ? $rows : new ArrayBackupSource([$table => $rows]);

        return DB::transaction(function () use ($table, $source): RestoreResult {
            $this->validator->validateTable($table, $source);

            // Files are not transactional: remember what the rows point at
            // BEFORE the replace, so only the paths the file leaves orphaned
            // are removed afterwards (#1776).
            $pathsBefore = $this->attachmentPaths();

            if ($table === 'users') {
                // Before the replace: the ids of the accounts that are about
                // to be upserted or deleted are the ones whose grants go.
                $this->revokeAccountAccess($this->existingUserIds());
            }

            $rowCount = $this->replaceRows($table, $source);
            $this->resyncSequence($table);

            $stale = $this->attachmentPathsRemovedBy($pathsBefore);

            // A rolled-back restore must not touch a file or a cache
            // version: both are outside the transaction.
            DB::afterCommit(function () use ($stale): void {
                AttachmentFiles::delete($stale);
                $this->invalidateCaches();
            });

            return new RestoreResult(
                full: false,
                tables: [$table],
                rowCount: $rowCount,
            );
        });
    }

    /**
     * Replace EVERY registered table with the rows of a full backup.
     *
     * The tables are emptied in reverse-topological order (children first)
     * and filled again in topological order (parents first), so no
     * constraint is ever violated — with the foreign keys switched on.
     *
     * @param  BackupSource|array<string, list<array<string, mixed>>>  $tables
     *
     * @throws BackupValidationException
     */
    public function restoreFull(BackupSource|array $tables): RestoreResult
    {
        $source = $tables instanceof BackupSource ? $tables : new ArrayBackupSource($tables);

        return DB::transaction(function () use ($source): RestoreResult {
            $this->requireEveryRegisteredTable($source->tables());
            $this->validator->validateFullBackup($source);

            $order = $this->registry->topologicalOrder();
            $available = array_flip($source->tables());

            // BEFORE the tables are emptied — `attachments` is one of them,
            // so the snapshot cannot be taken inside the delete loop (#1776).
            $pathsBefore = $this->attachmentPaths();

            if (in_array('users', $order, true)) {
                // Every account row is replaced by a full restore, so the
                // snapshot has to be taken before the tables are emptied.
                $this->revokeAccountAccess($this->existingUserIds());
            }

            foreach (array_reverse($order) as $table) {
                DB::table($table)->delete();
            }

            $rowCount = 0;

            foreach ($order as $table) {
                if (! isset($available[$table])) {
                    continue;
                }

                $rowCount += $this->insertRows($table, $source->rows($table));
            }

            foreach ($order as $table) {
                $this->resyncSequence($table);
            }

            $stale = $this->attachmentPathsRemovedBy($pathsBefore);

            // A rolled-back restore must not touch a file or a cache
            // version: both are outside the transaction.
            DB::afterCommit(function () use ($stale): void {
                AttachmentFiles::delete($stale);
                $this->invalidateCaches();
            });

            return new RestoreResult(
                full: true,
                tables: $source->tables(),
                rowCount: $rowCount,
            );
        });
    }

    /**
     * The ids of every account that exists BEFORE the restore.
     *
     * Every one of them is either re-upserted from the file or deleted by
     * it, so its role/permission rows and its API tokens must not survive the
     * replace: a token that keeps the same numeric id re-binds to whoever
     * holds that id after the restore.
     *
     * @return list<int>
     */
    private function existingUserIds(): array
    {
        $ids = DB::table('users')->orderBy('id')->pluck('id')->all();

        return array_values(array_map(static fn ($id): int => (int) $id, $ids));
    }

    /**
     * Delete the role/permission assignments, API tokens and web sessions of
     * the given ids.
     *
     * HAS to run inside the restore transaction and BEFORE the rows are
     * replaced, so any failure rolls the revocation back together with the
     * restore. The session store is only partially transactional: `database`
     * rows roll back with the transaction, while `file`/`redis` are purged in
     * `DB::afterCommit` (see {@see self::revokeWebSessions()}).
     *
     * @param  list<int>  $ids
     */
    private function revokeAccountAccess(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $morph = User::class;

        DB::table('personal_access_tokens')
            ->where('tokenable_type', $morph)
            ->whereIn('tokenable_id', $ids)
            ->delete();

        foreach (['model_has_roles', 'model_has_permissions'] as $pivot) {
            DB::table($pivot)
                ->where('model_type', $morph)
                ->whereIn('model_id', $ids)
                ->delete();
        }

        $this->revokeWebSessions($ids);
    }

    /**
     * Revoke every web session bound to one of the pre-restore ids.
     *
     * The current session id (the admin running the restore) is deliberately
     * kept — see the class docblock. In CLI or a test without a started
     * session it is `null`, and every session is revoked.
     *
     * `file` and `redis` cannot be enumerated by account id without decoding
     * the (possibly encrypted) payload, but the id set is EVERY account that
     * existed before the restore: any authenticated session belongs to one of
     * them. Deleting every session except the current one is therefore
     * equivalent and avoids payload decryption.
     *
     * @param  list<int>  $ids
     */
    private function revokeWebSessions(array $ids): void
    {
        $driver = (string) config('session.driver');
        $current = $this->currentSessionId();

        if ($driver === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->whereIn('user_id', $ids)
                ->when($current !== null, static fn ($query) => $query->where('id', '!=', $current))
                ->delete();

            return;
        }

        if (in_array($driver, ['file', 'redis'], true)) {
            // Session stores are not transactional: a rolled-back restore
            // must leave every session alive (#1776 pattern).
            DB::afterCommit(fn () => $this->purgeSessionStore($driver, $current));

            return;
        }

        if ($driver === 'array') {
            return;
        }

        throw new RuntimeException("Session driver «{$driver}» is not supported for revocation.");
    }

    /**
     * The id of the session handling the current request, if one is started.
     *
     * `app('session')` is the session MANAGER; the started store is its
     * driver. In CLI the store exists but is not started, so this is `null`.
     */
    private function currentSessionId(): ?string
    {
        $store = app('session')->driver();

        return $store->isStarted() ? $store->getId() : null;
    }

    /**
     * Delete every session the store holds except the current one.
     */
    private function purgeSessionStore(string $driver, ?string $current): void
    {
        if ($driver === 'file') {
            $this->purgeFileSessions($current);

            return;
        }

        $this->purgeRedisSessions($current);
    }

    /**
     * The file driver names each session file after its id.
     */
    private function purgeFileSessions(?string $current): void
    {
        $path = (string) config('session.files');

        if ($path === '' || ! File::isDirectory($path)) {
            return;
        }

        foreach (File::glob($path.'/*') as $file) {
            if (File::isFile($file) && basename($file) !== $current) {
                File::delete($file);
            }
        }
    }

    /**
     * The redis driver stores sessions as cache keys under the cache prefix.
     *
     * The scan follows {@see RedisStore::currentTags()}: it honours the
     * connection prefix and PhpRedis' `SCAN_PREFIX` mode. The phpredis client
     * is the one this deployment installs (`predis` is only a suggestion);
     * any other Redis connection is left alone rather than deleting the wrong
     * keys.
     *
     * Only keys whose suffix is a 40-character session id are touched: the
     * same cache store also holds application cache entries, and flushing
     * those would be a different (and harmful) operation.
     */
    private function purgeRedisSessions(?string $current): void
    {
        $handler = app('session')->driver()->getHandler();

        if (! $handler instanceof CacheBasedSessionHandler) {
            return;
        }

        $store = $handler->getCache()->getStore();

        if (! $store instanceof RedisStore) {
            return;
        }

        $connection = $store->connection();

        if (! $connection instanceof PhpRedisConnection) {
            return;
        }

        $cachePrefix = $store->getPrefix();

        // Connections can have a global prefix.
        $prefix = ((string) $connection->_prefix('')).$cachePrefix;

        // PhpRedis 6.1+ reports an exhausted scan as `null`; older clients use
        // the string `0`.
        $defaultCursor = version_compare((string) phpversion('redis'), '6.1.0', '>=')
            ? null
            : '0';

        // PhpRedis prefixes the SCAN pattern itself in SCAN_PREFIX mode.
        $match = defined('Redis::SCAN_PREFIX')
            && $connection->client()->getOption(\Redis::OPT_SCAN) === \Redis::SCAN_PREFIX
                ? $cachePrefix.'*'
                : $prefix.'*';

        $cursor = $defaultCursor;

        do {
            $result = $connection->scan($cursor, ['match' => $match, 'count' => 1000]);

            if (! is_array($result)) {
                break;
            }

            [$cursor, $keys] = $result;

            if (! is_array($keys)) {
                break;
            }

            foreach (array_unique($keys) as $key) {
                if (! is_string($key) || ! str_starts_with($key, $prefix)) {
                    continue;
                }

                $sessionId = substr($key, strlen($prefix));

                if ($sessionId === $current || preg_match('/^[A-Za-z0-9]{40}$/', $sessionId) !== 1) {
                    continue;
                }

                $store->forget($sessionId);
            }
        } while (((string) $cursor) !== ((string) $defaultCursor));
    }

    /**
     * Every attachment file path the database references right now.
     *
     * Read in chunks so the snapshot never holds the rows themselves
     * (issue #1418); only the distinct normalised paths stay in memory.
     *
     * @return list<string>
     */
    private function attachmentPaths(): array
    {
        $paths = [];

        DB::table('attachments')
            ->select(['id', 'file_path'])
            ->orderBy('id')
            ->chunkById(self::PATH_CHUNK_SIZE, function ($rows) use (&$paths): void {
                foreach ($rows as $row) {
                    $paths[] = AttachmentPath::normalize((string) (((array) $row)['file_path'] ?? ''));
                }
            });

        return array_values(array_unique(array_filter(
            $paths,
            static fn (string $path): bool => $path !== ''
        )));
    }

    /**
     * The attachment paths the restore has left without a row.
     *
     * The set difference is the whole point: a full restore deletes rows the
     * same file re-inserts, so "every path the replaced rows carried" would
     * delete the files the restored rows still use.
     *
     * @param  list<string>  $before
     * @return list<string>
     */
    private function attachmentPathsRemovedBy(array $before): array
    {
        $after = array_fill_keys($this->attachmentPaths(), true);

        return array_values(array_filter(
            $before,
            static fn (string $path): bool => ! isset($after[$path])
                && ! in_array('..', explode('/', $path), true)
        ));
    }

    /**
     * Bump every registered cache namespace once.
     *
     * A restore is a whole-DB replacement: namespaces with no model hook
     * (`report_tickets`, `calendar`, `global_search`, the disease maps, …)
     * are stale too. Over-invalidation is harmless; under-invalidation is the
     * bug (#1776). {@see PruneStaleCache::NAMESPACES} is the single source of
     * truth.
     */
    private function invalidateCaches(): void
    {
        $cache = app(CacheInvalidationServiceInterface::class);

        $cache->batch(function () use ($cache): void {
            foreach (PruneStaleCache::NAMESPACES as $namespace) {
                $cache->increment($namespace);
            }
        });
    }

    /**
     * Make the table hold exactly the rows of the file.
     *
     * @return int The number of rows the file carried.
     *
     * @throws BackupValidationException
     */
    private function replaceRows(string $table, BackupSource $source): int
    {
        $temp = '_restore_ids_'.bin2hex(random_bytes(6));

        // Transaction-local: the single-transaction guarantee is unchanged,
        // and the table is dropped by the commit (or the rollback).
        DB::statement(
            'CREATE TEMP TABLE "'.$temp.'" ON COMMIT DROP '
            .'AS SELECT id FROM "'.$table.'" WITH NO DATA'
        );

        try {
            $this->stageIds($table, $source, $temp);

            // An empty id set compiles to "NOT EXISTS over nothing", which is
            // true for every row — the right answer for a file that carries
            // no rows at all. Chunking this statement is NOT an option: the
            // first chunk would remove rows that the later chunks keep.
            DB::table($table)
                ->whereRaw('NOT EXISTS (SELECT 1 FROM "'.$temp.'" WHERE "'.$temp.'".id = "'.$table.'".id)')
                ->delete();

            return $this->writeRows($table, $source);
        } finally {
            try {
                DB::statement('DROP TABLE IF EXISTS "'.$temp.'"');
            } catch (\Throwable) {
                // The transaction is already aborted; its rollback removes
                // the temp table with it.
            }
        }
    }

    /**
     * Stage the file's ids in the transaction-local temp table.
     *
     * The id is the key of the replace: without it both the delete set and
     * the upsert are undefined. The validator catches a missing `id` column
     * first, but this method is the last gate before the writes and has to
     * fail closed on its own.
     *
     * @throws BackupValidationException
     */
    private function stageIds(string $table, BackupSource $source, string $temp): void
    {
        $ids = [];
        $index = 0;

        foreach ($source->rows($table) as $row) {
            if (! array_key_exists('id', $row) || $row['id'] === null) {
                throw new BackupValidationException(
                    'ساختار فایل بک‌آپ نامعتبر است: ردیف شماره '.($index + 1)." جدول «{$table}» مقدار معتبری برای ستون «id» ندارد."
                );
            }

            $ids[] = ['id' => $row['id']];
            $index++;

            if (count($ids) >= self::ID_CHUNK_SIZE) {
                DB::table($temp)->insert($ids);
                $ids = [];
            }
        }

        if ($ids !== []) {
            DB::table($temp)->insert($ids);
        }
    }

    /**
     * Stream the rows into buffered upsert statements.
     *
     * @return int The number of rows written.
     */
    private function writeRows(string $table, BackupSource $source): int
    {
        $columns = $this->updatableColumns($table);
        $chunkSize = $this->chunkSize($table);
        $buffer = [];
        $count = 0;

        foreach ($source->rows($table) as $row) {
            $buffer[] = $row;
            $count++;

            if (count($buffer) >= $chunkSize) {
                DB::table($table)->upsert($buffer, ['id'], $columns);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            DB::table($table)->upsert($buffer, ['id'], $columns);
        }

        return $count;
    }

    /**
     * Insert the rows of one table of a full backup in bind-safe chunks.
     *
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return int The number of rows written.
     */
    private function insertRows(string $table, iterable $rows): int
    {
        $chunkSize = $this->chunkSize($table);
        $buffer = [];
        $count = 0;

        foreach ($rows as $row) {
            $buffer[] = $row;
            $count++;

            if (count($buffer) >= $chunkSize) {
                DB::table($table)->insert($buffer);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            DB::table($table)->insert($buffer);
        }

        return $count;
    }

    /**
     * How many rows of this table fit in one statement.
     */
    private function chunkSize(string $table): int
    {
        $columns = max(1, count($this->registry->columns($table)));

        return max(1, min(self::ROW_CHUNK_SIZE, intdiv(self::PARAMETER_BUDGET, $columns)));
    }

    /**
     * The columns an `upsert` may update — every column but the primary key.
     *
     * @return list<string>
     */
    private function updatableColumns(string $table): array
    {
        $columns = array_values(array_diff($this->registry->columns($table), ['id']));

        return $columns === [] ? $this->registry->columns($table) : $columns;
    }

    /**
     * A full backup has to carry EVERY registered table — a partial file is
     * a different operation (a per-table restore) and must not be mistaken
     * for one.
     *
     * @param  list<string>  $tables
     *
     * @throws BackupValidationException
     */
    private function requireEveryRegisteredTable(array $tables): void
    {
        $missing = array_values(array_diff($this->registry->tables(), $tables));

        if ($missing === []) {
            return;
        }

        throw new BackupValidationException(
            'فایل بک‌آپ کامل نیست؛ جدول‌های «'.implode('»، «', $missing).'» در آن وجود ندارند.'
        );
    }

    /**
     * Move the Postgres sequence of a table past its highest id (G1).
     *
     * A restore writes EXPLICIT ids, and Postgres sequences do not follow
     * such an insert: without this the next normal create would try the same
     * id again and fail with a duplicate-key error.
     *
     * The third argument of `setval` matters for an EMPTY table: a Postgres
     * sequence starts at 1, so `setval(seq, 0)` is refused ("value 0 is out
     * of bounds"). The value is therefore `COALESCE(MAX(id), 1)` and the
     * `is_called` flag says whether the sequence is already "used" — with
     * `false` the next `nextval()` returns exactly 1.
     */
    private function resyncSequence(string $table): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $sequence = DB::selectOne("SELECT pg_get_serial_sequence(?, 'id') as seq", [$table]);

        // A table with a UUID primary key (`notifications`) has no sequence.
        if (! $sequence || ! $sequence->seq) {
            return;
        }

        DB::statement(
            'SELECT setval(?, (SELECT COALESCE(MAX(id), 1) FROM "'.$table.'"), (SELECT COUNT(*) > 0 FROM "'.$table.'"))',
            [$sequence->seq]
        );
    }
}
