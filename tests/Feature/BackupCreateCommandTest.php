<?php

use App\Console\Commands\CreateBackup;
use App\Models\User;
use App\Services\Backup\BackupRunStatus;
use App\Services\Backup\BackupService;
use App\Support\Backup\BackupArchive;
use App\Support\Backup\TableRegistry;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

/**
 * A BackupService whose export can be made to fail on demand, so the failure
 * paths (status row, notification, dedupe) run without an unwritable disk.
 */
class FlakyScheduledBackupService extends BackupService
{
    public bool $failing = true;

    public ?string $lastDirectory = null;

    public function exportAll(?string $directory = null): BackupArchive
    {
        $this->lastDirectory = $directory;

        if ($this->failing) {
            throw new RuntimeException('دیسک پر است');
        }

        return parent::exportAll($directory);
    }
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');

    $this->useIsolatedBackupStorage();
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

/**
 * The directory scheduled archives live in.
 */
function scheduledBackupDirectory(): string
{
    return storage_path('app/private/backup/scheduled');
}

/**
 * Every scheduled archive currently on disk.
 *
 * @return list<string>
 */
function scheduledArchiveFiles(): array
{
    $files = glob(scheduledBackupDirectory().'/backup-*') ?: [];

    sort($files);

    return $files;
}

/**
 * Drop a scheduled archive in the scheduled directory, back-dated by days.
 */
function seedScheduledArchive(string $name, int $ageInDays): string
{
    $directory = scheduledBackupDirectory();

    if (! is_dir($directory)) {
        mkdir($directory, 0775, true);
    }

    $path = $directory.'/'.$name;

    file_put_contents($path, 'PK');
    touch($path, now()->subDays($ageInDays)->getTimestamp());

    return $path;
}

test('a scheduled run writes one full archive to the scheduled directory only', function () {
    $this->artisan('backup:create')->assertExitCode(0);

    expect(scheduledArchiveFiles())->toHaveCount(1);
    expect(basename(scheduledArchiveFiles()[0]))->toStartWith('backup-full-');

    // The archive is a real full backup, not an empty file.
    $entries = $this->backupZipEntries(scheduledArchiveFiles()[0]);

    expect($entries)->toHaveKey('manifest.json');
    expect(array_keys($entries))->toContain('users.json');

    // The manual download flow is untouched: nothing lands beside it.
    expect(glob(storage_path('app/private/backup').'/backup-*') ?: [])->toBe([]);
});

test('a dry run writes no archive', function () {
    $this->artisan('backup:create', ['--dry-run' => true])
        ->expectsOutputToContain(scheduledBackupDirectory())
        ->assertExitCode(0);

    expect(scheduledArchiveFiles())->toBe([]);
});

test('retention keeps only the latest fourteen scheduled archives', function () {
    // Fourteen old archives: the run below writes the fifteenth, so only the
    // oldest one (by mtime) must go and the newest fourteen must stay.
    foreach (range(1, 14) as $day) {
        seedScheduledArchive(sprintf('backup-full-202501%02d-020000-old%02d.zip', $day, $day), $day);
    }

    $oldest = scheduledBackupDirectory().'/backup-full-20250101-020000-old01.zip';

    $this->artisan('backup:create')->assertExitCode(0);

    expect(scheduledArchiveFiles())->toHaveCount(CreateBackup::KEEP_ARCHIVES);
    expect(file_exists($oldest))->toBeTrue();

    // The day-14 archive is the oldest, so it is the one the sweep removes.
    expect(file_exists(scheduledBackupDirectory().'/backup-full-20250114-020000-old14.zip'))->toBeFalse();
});

test('scheduled retention never deletes a manual backup', function () {
    $manual = storage_path('app/private/backup').'/backup-full-20240101-000000-manualaa.zip';
    file_put_contents($manual, 'PK');
    touch($manual, now()->subDays(90)->getTimestamp());

    foreach (range(1, 14) as $day) {
        seedScheduledArchive("backup-full-2025010{$day}-020000-old{$day}aaaa.zip", $day);
    }

    $this->artisan('backup:create')->assertExitCode(0);

    expect(file_exists($manual))->toBeTrue();
});

test('the manual prune never deletes a scheduled archive', function () {
    $scheduled = seedScheduledArchive('backup-full-20240101-020000-staleaaa.zip', 90);

    $this->artisan('backup:prune-archives')->assertExitCode(0);

    expect(file_exists($scheduled))->toBeTrue();
});

test('the scheduled directory is created on demand', function () {
    expect(is_dir(scheduledBackupDirectory()))->toBeFalse();

    $this->artisan('backup:create')->assertExitCode(0);

    expect(is_dir(scheduledBackupDirectory()))->toBeTrue();
});

test('a failing run exits non-zero and records the failure', function () {
    $service = new FlakyScheduledBackupService(app(TableRegistry::class));
    $this->app->instance(BackupService::class, $service);

    $this->artisan('backup:create')
        ->expectsOutputToContain('دیسک پر است')
        ->assertExitCode(1);

    expect($service->lastDirectory)->toBe(scheduledBackupDirectory());

    $status = app(BackupRunStatus::class)->read();

    expect($status['last_status'])->toBe('failure');
    expect($status['last_error'])->toContain('دیسک پر است');
    expect($status['consecutive_failures'])->toBe(1);
    expect(scheduledArchiveFiles())->toBe([]);
});

test('two consecutive failures notify every admin exactly once', function () {
    $this->app->instance(BackupService::class, new FlakyScheduledBackupService(app(TableRegistry::class)));

    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->count())->toBe(0);

    $this->artisan('backup:create')->assertExitCode(1);

    $notification = DB::table('notifications')->where('user_id', $this->admin->id)->sole();

    expect($notification->type)->toBe('backup');
    expect($notification->dedupe_key)->not->toBeNull();

    // A third failure in the same streak is the same event: no second alert.
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->where('user_id', $this->admin->id)->count())->toBe(1);
});

test('a successful run clears the consecutive failure state', function () {
    $service = new FlakyScheduledBackupService(app(TableRegistry::class));
    $this->app->instance(BackupService::class, $service);

    $this->artisan('backup:create')->assertExitCode(1);

    $service->failing = false;

    $this->artisan('backup:create')->assertExitCode(0);

    $status = app(BackupRunStatus::class)->read();

    expect($status['last_status'])->toBe('success');
    expect($status['consecutive_failures'])->toBe(0);
    expect($status['last_error'])->toBeNull();
    expect($status['last_archive'])->not->toBeNull();
});

test('a new failure streak after a success notifies again', function () {
    $service = new FlakyScheduledBackupService(app(TableRegistry::class));
    $this->app->instance(BackupService::class, $service);

    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->where('user_id', $this->admin->id)->count())->toBe(1);

    $service->failing = false;
    $this->artisan('backup:create')->assertExitCode(0);

    $service->failing = true;
    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->where('user_id', $this->admin->id)->count())->toBe(2);
});

test('a concurrent run is skipped instead of writing a second archive', function () {
    $lock = Cache::lock(CreateBackup::LOCK_KEY, 60);

    expect($lock->get())->toBeTrue();

    try {
        $this->artisan('backup:create')
            ->expectsOutputToContain('در جریان')
            ->assertExitCode(0);
    } finally {
        $lock->release();
    }

    expect(scheduledArchiveFiles())->toBe([]);
});

test('the backup page shows the latest successful scheduled run', function () {
    $this->artisan('backup:create')->assertExitCode(0);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->assertSee('آخرین اجرای زمان‌بندی‌شده')
        ->assertSee('موفق')
        ->assertSee('نگهداری');
});

test('the backup page shows the last failure and its message', function () {
    $this->app->instance(BackupService::class, new FlakyScheduledBackupService(app(TableRegistry::class)));

    $this->artisan('backup:create')->assertExitCode(1);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->assertSee('ناموفق')
        ->assertSee('دیسک پر است');
});
