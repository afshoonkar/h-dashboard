<?php

use App\Models\ActivityLog;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->seedLookupTables();

    $this->unit = Unit::create(['name' => 'واحد تست']);
    $this->person = Person::create([
        'n_code' => '1234567890',
        'f_name' => 'تست',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);

    $this->user = User::factory()->create([
        'n_code' => '1234567890',
        'password' => Hash::make('password'),
    ]);

    // Membership (`user_units`) is the sole source of scope (#1830, owner
    // decision D1=B). The fixture must hold it explicitly instead of leaning
    // on the person's HR `u_id`, which is no longer an access grant.
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
});

test('guest is redirected from dashboard', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

test('authenticated user can load dashboard', function () {
    $this->actingAs($this->user);
    $this->get('/dashboard')->assertStatus(200);
});

test('user without accessible unit is sent to the picker, not a 500', function () {
    $orphan = User::factory()->create([
        'n_code' => '0000000000',
        'password' => Hash::make('password'),
    ]);
    Person::where('n_code', '0000000000')->update(['u_id' => null]);

    $this->actingAs($orphan);

    // The dashboard sits behind `unit_context`: a memberless account has no
    // scope at all, so it is bounced to the picker rather than served a page
    // (#1830, owner decision D1=B). The component's own empty-scope
    // behaviour is pinned by the Livewire test below.
    $this->get('/dashboard')->assertRedirect('/select-context');
});

test('dashboard shows empty-scope message when no unit is accessible', function () {
    $orphan = User::factory()->create([
        'n_code' => '0000000000',
        'password' => Hash::make('password'),
    ]);
    Person::where('n_code', '0000000000')->update(['u_id' => null]);

    $this->actingAs($orphan);

    Livewire::test('dashboard')
        ->assertStatus(200)
        ->assertSee('واحدی برای نمایش انتخاب نشده')
        ->assertSet('totalPersons', 0)
        ->assertSet('totalTickets', 0)
        // #2053: an empty scope must render zero users, never the org total
        // (the fixture already holds two accounts org-wide).
        ->assertSet('totalUsers', 0)
        ->assertSet('totalRoles', 0);
});

test('dashboard user card counts only accounts inside the accessible units', function () {
    // Org-wide there are three accounts: the fixture user, one whose linked
    // person sits in a foreign unit, and one that is only a member of that
    // unit. The card must read 1 — the scoped count — not 3 (#2053).
    $foreignUnit = Unit::create(['name' => 'واحد بیرونی']);

    Person::create([
        'n_code' => '4444444444',
        'f_name' => 'بیرونی',
        'l_name' => 'پرسنلی',
        'u_id' => $foreignUnit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    User::factory()->create(['n_code' => '4444444444']);

    $foreignMember = User::factory()->create(['n_code' => '5555555555']);
    // The factory parks a new person in the first unit; move it out of scope
    // so only the `user_units` branch could match, and point that elsewhere.
    Person::where('n_code', '5555555555')->update(['u_id' => $foreignUnit->id]);
    $foreignMember->units()->attach($foreignUnit->id, ['role' => 'staff', 'is_primary' => true]);

    $this->actingAs($this->user);

    Livewire::test('dashboard')->assertSet('totalUsers', 1);
});

test('dashboard user card excludes soft-deleted accounts', function () {
    $trashed = User::factory()->create(['n_code' => '6666666666']);
    $trashed->delete();

    $this->actingAs($this->user);

    // #2053: the card is a display count, not the #1057 audit access list —
    // trashed accounts must not inflate it.
    Livewire::test('dashboard')->assertSet('totalUsers', 1);
});

test('dashboard hides the roles card without manage_roles', function () {
    $this->actingAs($this->user);

    Livewire::test('dashboard')
        ->assertDontSee('تعداد نقش‌های تعریف‌شده')
        ->assertSet('totalRoles', 0);
});

test('dashboard shows the roles total to a manage_roles holder', function () {
    // The permission already exists (PermissionSeeder); this change must not
    // introduce a new one (#2053).
    $this->user->givePermissionTo('manage_roles');
    Role::create(['name' => 'custom', 'guard_name' => 'web']);

    $this->actingAs($this->user);

    Livewire::test('dashboard')
        ->assertSee('تعداد نقش‌های تعریف‌شده')
        ->assertSet('totalRoles', Role::count());
});

test('dashboard renders expected sections', function () {
    $this->actingAs($this->user);

    Livewire::test('dashboard')
        ->assertSee('داشبورد مدیریت اطلاعات سلامت')
        ->assertSee('روند ایجاد تیکت‌ها')
        ->assertSee('وضعیت وظایف');
});

test('dashboard ships the Highcharts core and accessibility modules', function () {
    $response = $this->actingAs($this->user)->get('/dashboard');

    // accessibility.js is load-bearing: Highcharts v12 ships a11y separately
    // and its core warns at runtime when the module is absent (#957).
    $response->assertSee('js/chart/highcharts.js');
    $response->assertSee('js/chart/accessibility.js');
});

test('dashboard does not ship the unused treemap, treegraph and exporting modules', function () {
    $response = $this->actingAs($this->user)->get('/dashboard');

    $response->assertDontSee('js/chart/treemap.js');
    $response->assertDontSee('js/chart/treegraph.js');
    $response->assertDontSee('js/chart/exporting.js');
});

test('dashboard with an active interval does not call $wire.mount()', function () {
    $this->user->settings = ['dashboard_refresh' => 60];
    $this->user->save();
    $this->actingAs($this->user);

    // #1164: `mount` is a protected Livewire lifecycle method; the refresh
    // timer must target refreshStats, never mount. Issue #1352: the timer
    // lives in the dashboardRefresh Alpine.data factory
    // (resources/js/app-components.js) now — the template only wires
    // x-data plus the interval, so the target is pinned in the module.
    Livewire::test('dashboard')
        ->assertStatus(200)
        ->assertDontSee('$wire.mount()')
        ->assertSeeHtml('x-data="dashboardRefresh"')
        ->assertSeeHtml('data-interval="60000"');

    $factory = (string) file_get_contents(resource_path('js/app-components.js'));
    $this->assertStringContainsString('this.$wire.refreshStats()', $factory);
    $this->assertStringNotContainsString('$wire.mount()', $factory);

    // #1914: a hidden tab must not poll; the factory owns the listener.
    $this->assertStringContainsString("document.addEventListener('visibilitychange'", $factory);
    $this->assertStringContainsString("document.removeEventListener('visibilitychange'", $factory);
    $this->assertStringContainsString("document.visibilityState === 'hidden'", $factory);
});

test('refreshStats re-runs the aggregation after invalidation', function () {
    $this->actingAs($this->user);

    $component = Livewire::test('dashboard')->assertSet('totalPersons', 1);

    // A new record in scope plus a version bump: the operation count is now
    // stale in the cache, and refreshStats() must re-run the aggregation
    // (a bare $refresh would re-render without re-querying).
    Person::create([
        'n_code' => '1122334455',
        'f_name' => 'دوم',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    app(CacheInvalidationServiceInterface::class)->increment('dashboard');

    $component->call('refreshStats')->assertSet('totalPersons', 2);
});

test('recent activities keep an in-scope trashed user and label them as inactive', function () {
    $nCode = '2222222222';
    Person::create([
        'n_code' => $nCode,
        'f_name' => 'غیرفعال',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    $trashed = User::factory()->create(['n_code' => $nCode]);
    $trashed->delete();

    ActivityLog::create([
        'user_id' => $trashed->id,
        'type' => 'login',
        'description' => 'ورود کاربر حذف‌شده درون‌محدوده',
    ]);

    $this->actingAs($this->user);

    // #1057: the access list is a permission list, not a display list — a
    // soft-deleted account in scope must not erase its own audit trail.
    Livewire::test('dashboard')
        ->assertSee('ورود کاربر حذف‌شده درون‌محدوده')
        ->assertSee('کاربر غیرفعال');
});

test('recent activities hide a trashed user from an out-of-scope unit', function () {
    $foreignUnit = Unit::create(['name' => 'واحد بیرونی']);
    $nCode = '3333333333';
    Person::create([
        'n_code' => $nCode,
        'f_name' => 'بیرونی',
        'l_name' => 'کاربر',
        'u_id' => $foreignUnit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    $trashed = User::factory()->create(['n_code' => $nCode]);
    $trashed->delete();

    ActivityLog::create([
        'user_id' => $trashed->id,
        'type' => 'login',
        'description' => 'ورود کاربر حذف‌شده بیرون از محدوده',
    ]);

    $this->actingAs($this->user);

    // The deletion-state widening must not widen the unit scope (#1057).
    Livewire::test('dashboard')
        ->assertDontSee('ورود کاربر حذف‌شده بیرون از محدوده')
        ->assertDontSee('کاربر غیرفعال');
});

test('dashboard_refresh = 0 renders no timer', function () {
    $this->user->settings = ['dashboard_refresh' => 0];
    $this->user->save();
    $this->actingAs($this->user);

    Livewire::test('dashboard')
        ->assertStatus(200)
        ->assertSet('refreshInterval', 0)
        ->assertDontSee('setInterval');
});
