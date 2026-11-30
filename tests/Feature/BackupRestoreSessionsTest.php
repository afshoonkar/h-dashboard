<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #1979 — restoring `users` replaces the accounts, but a web session is
 * a row/file/cache key keyed by the session id, not by the account id. The
 * grants revocation (#1617/#1619) wiped tokens and pivots; the browser stayed
 * logged in. A restored session must not re-bind to the account that now
 * carries its numeric id.
 *
 * Owner decision (2026-11-29): revoke per session driver, and keep the
 * restoring admin's own session alive.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
});

/**
 * A user with a fixed id, a person and a primary unit (the dashboard expects
 * an active unit).
 */
function restoreSessionsUser(int $id, string $nCode): User
{
    $unit = Unit::factory()->create();
    Person::factory()->create(['n_code' => $nCode, 'u_id' => $unit->id]);

    $user = User::factory()->create(['id' => $id, 'n_code' => $nCode]);
    $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

    return $user;
}

/**
 * Write a real, authenticated session under an explicit id in the currently
 * configured session driver. The guard is authenticated before `save()` so
 * `DatabaseSessionHandler` fills the `user_id` column.
 *
 * The container is resolved through the global `app()` helper because the
 * helpers are plain functions, outside the test class scope.
 *
 * @param  TestCase  $test
 */
function restoreSessionsCraft($test, User $user, string $id): string
{
    // Store::setId() silently regenerates anything that is not 40 alphanumerics.
    $id = str_pad($id, 40, 'x');

    $test->actingAs($user);

    $store = app('session')->driver();
    $store->setId($id);
    // DatabaseSessionHandler remembers `exists` across writes; without this a
    // second crafted session would `performUpdate()` a row that is not there.
    $store->setExists(false);
    $store->start();

    foreach (array_keys($store->all()) as $key) {
        $store->forget($key);
    }

    $store->put('login_web_'.sha1(SessionGuard::class), $user->id);
    $store->put('password_hash_web', $user->password);
    $store->put('_token', 'token-'.$id);

    if ($unitId = $user->units()->value('units.id')) {
        $store->put('current_unit_id', $unitId);
    }

    $store->save();

    // `save()` stops the store; a real request is mid-flight when the restore
    // runs, so start it again to expose the current session id.
    $store->start();

    return $id;
}

/**
 * @param  TestCase  $test
 */
function restoreSessionsGet($test, string $uri, string $sessionId): TestResponse
{
    app('auth')->forgetGuards();

    // A real request boots a fresh session store. Reusing the test app's store
    // would merge the previous session's attributes into a deleted one.
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');

    return $test->withCookie(config('session.cookie'), $sessionId)->get($uri);
}

/**
 * Point the test app at a session driver and drop the cached driver/store.
 */
function restoreSessionsUseDriver(string $driver, ?string $files = null): void
{
    $config = ['session.driver' => $driver];

    if ($files !== null) {
        $config['session.files'] = $files;
        File::ensureDirectoryExists($files);
    }

    app('config')->set($config);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
}

/**
 * The users archive, plus one extra row that reuses an existing `n_code`.
 * Validation passes; the unique index fails the upsert AFTER the revocation,
 * which is exactly the failure a rollback test needs.
 */
function restoreSessionsBrokenUsersArchive(string $path): string
{
    $archive = app(BackupService::class)->exportTable('users');

    $zip = new ZipArchive;
    $zip->open($archive->path);
    $rows = json_decode((string) $zip->getFromName('users.json'), true);
    $zip->close();

    $duplicate = $rows[0];
    $duplicate['id'] = 99999;
    $rows[] = $duplicate;

    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('users.json', json_encode($rows));
    $zip->close();

    return $path;
}

test('a users restore revokes pre-restore database sessions but keeps the restoring admin session', function () {
    restoreSessionsUseDriver('database');

    $admin = restoreSessionsUser(1001, '1111111111');
    $staff = restoreSessionsUser(1002, '2222222222');

    $this->resyncSequence('users');

    $staffSession = restoreSessionsCraft($this, $staff, 'staffsession');
    $adminSession = restoreSessionsCraft($this, $admin, 'adminsession');

    expect(DB::table('sessions')->where('id', $staffSession)->count())->toBe(1);
    expect(DB::table('sessions')->where('id', $adminSession)->count())->toBe(1);

    $archive = app(BackupService::class)->exportTable('users');
    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    // The pre-restore account lost its browser session; the admin running the
    // restore keeps the session it confirmed the warning with.
    expect(DB::table('sessions')->where('id', $staffSession)->count())->toBe(0);
    expect(DB::table('sessions')->where('id', $adminSession)->count())->toBe(1);

    restoreSessionsGet($this, '/dashboard', $staffSession)->assertRedirect('/login');
    restoreSessionsGet($this, '/dashboard', $adminSession)->assertOk();
});

test('a users restore revokes pre-restore file sessions but keeps the restoring admin session', function () {
    $files = storage_path('framework/testing/sessions-'.bin2hex(random_bytes(6)));
    restoreSessionsUseDriver('file', $files);

    $admin = restoreSessionsUser(1011, '3333333333');
    $staff = restoreSessionsUser(1012, '4444444444');

    $this->resyncSequence('users');

    $staffSession = restoreSessionsCraft($this, $staff, 'stafffile');
    $adminSession = restoreSessionsCraft($this, $admin, 'adminfile');

    expect(File::exists($files.'/'.$staffSession))->toBeTrue();
    expect(File::exists($files.'/'.$adminSession))->toBeTrue();

    $archive = app(BackupService::class)->exportTable('users');
    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    expect(File::exists($files.'/'.$staffSession))->toBeFalse();
    expect(File::exists($files.'/'.$adminSession))->toBeTrue();

    restoreSessionsGet($this, '/dashboard', $staffSession)->assertRedirect('/login');
    restoreSessionsGet($this, '/dashboard', $adminSession)->assertOk();

    File::deleteDirectory($files);
});

test('a users restore revokes pre-restore redis sessions without touching other cache keys', function () {
    restoreSessionsUseDriver('redis');

    try {
        $handler = app('session')->driver()->getHandler();
        $cache = $handler->getCache();
        $cache->getStore()->connection()->ping();
    } catch (Throwable $e) {
        $this->markTestSkipped('Redis is not available: '.$e->getMessage());
    }

    $admin = restoreSessionsUser(1021, '5555555555');
    $staff = restoreSessionsUser(1022, '6666666666');

    $this->resyncSequence('users');

    $staffSession = str_pad('staffredis', 40, 'x');
    $adminSession = str_pad('adminredis', 40, 'x');

    // The session handler reads/writes through this same cache store.
    $session = app('session')->driver();
    $session->setId($adminSession);
    $session->start();

    $cache->put($staffSession, 'staff-payload', 60);
    $cache->put($adminSession, 'admin-payload', 60);
    $cache->put('h_dashboard_regular_cache_key', 'cache-payload', 60);

    $archive = app(BackupService::class)->exportTable('users');
    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    expect($cache->has($staffSession))->toBeFalse();
    expect($cache->has($adminSession))->toBeTrue();
    expect($cache->has('h_dashboard_regular_cache_key'))->toBeTrue();

    $cache->forget($adminSession);
    $cache->forget('h_dashboard_regular_cache_key');
});

test('a rolled-back database restore keeps every session row', function () {
    restoreSessionsUseDriver('database');

    $admin = restoreSessionsUser(1031, '7777777777');
    $staff = restoreSessionsUser(1032, '8888888888');

    $this->resyncSequence('users');

    $staffSession = restoreSessionsCraft($this, $staff, 'staffrollback');
    $adminSession = restoreSessionsCraft($this, $admin, 'adminrollback');

    $broken = restoreSessionsBrokenUsersArchive(
        storage_path('app/private/backup/dup-ncode-db-'.bin2hex(random_bytes(4)).'.zip')
    );

    expect(fn () => app(RestoreService::class)->restoreArchive($broken, 'users'))
        ->toThrow(QueryException::class);

    // The revocation ran inside the transaction, so the rollback restores it.
    expect(DB::table('sessions')->where('id', $staffSession)->count())->toBe(1);
    expect(DB::table('sessions')->where('id', $adminSession)->count())->toBe(1);
});

test('a rolled-back file restore keeps every session file', function () {
    $files = storage_path('framework/testing/sessions-'.bin2hex(random_bytes(6)));
    restoreSessionsUseDriver('file', $files);

    $admin = restoreSessionsUser(1041, '9999999999');
    $staff = restoreSessionsUser(1042, '1010101010');

    $this->resyncSequence('users');

    $staffSession = restoreSessionsCraft($this, $staff, 'stafffilerollback');
    $adminSession = restoreSessionsCraft($this, $admin, 'adminfilerollback');

    $broken = restoreSessionsBrokenUsersArchive(
        storage_path('app/private/backup/dup-ncode-file-'.bin2hex(random_bytes(4)).'.zip')
    );

    expect(fn () => app(RestoreService::class)->restoreArchive($broken, 'users'))
        ->toThrow(QueryException::class);

    // Files are purged in afterCommit: a rollback must never run it.
    expect(File::exists($files.'/'.$staffSession))->toBeTrue();
    expect(File::exists($files.'/'.$adminSession))->toBeTrue();

    File::deleteDirectory($files);
});
