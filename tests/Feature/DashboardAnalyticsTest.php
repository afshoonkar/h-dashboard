<?php

use App\Models\Estekhdam;
use App\Models\Person;
use App\Models\Tahsil;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Support\Features;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    // #2417 lives on the preview dashboard where Tickets/Zabbix are off.
    config(['features.tickets' => false, 'features.zabbix' => false]);
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
});

function analyticsPerson(Unit $unit, array $overrides = [], ?Unit $personUnit = null): Person
{
    return Person::factory()->create(array_merge([
        'u_id' => ($personUnit ?? $unit)->id,
        'status' => 'active',
    ], $overrides));
}

function analyticsUser(Unit $unit, array $permissions = [], array $personOverrides = [], ?Unit $personUnit = null): User
{
    $person = analyticsPerson($unit, $personOverrides, $personUnit);
    $user = User::factory()->create(['n_code' => $person->n_code]);

    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

    return $user;
}

/**
 * @param  list<array{name: string, total: int}>  $rows
 * @return array<string, int>
 */
function analyticsRowsMap(array $rows): array
{
    $map = [];
    foreach ($rows as $row) {
        $map[$row['name']] = $row['total'];
    }

    return $map;
}

/**
 * @return array<string, mixed>
 */
function analyticsDecodePayload(string $html): array
{
    expect(preg_match('/id="dashboard-analytics-data"[^>]*>(.*?)<\/script>/s', $html, $matches))->toBe(1);

    $decoded = json_decode(trim($matches[1]), true);
    expect($decoded)->toBeArray();

    return $decoded;
}

test('authorized HR user sees expected HR aggregates and organization charts', function () {
    $typeA = UnitType::create(['name' => 'مرکز بهداشت']);
    $typeB = UnitType::create(['name' => 'خانه بهداشت']);
    $unitA = Unit::factory()->create(['name' => 'مرکز تست', 'unit_type_id' => $typeA->id]);
    $unitB = Unit::factory()->create([
        'name' => 'خانه تست',
        'parent_id' => $unitA->id,
        'unit_type_id' => $typeB->id,
    ]);

    $estekhdam1 = Estekhdam::find(1);
    $estekhdam1->update(['name' => 'رسمی']);
    $estekhdam2 = Estekhdam::create(['name' => 'پیمانی']);
    $tahsil1 = Tahsil::find(1);
    $tahsil1->update(['name' => 'لیسانس']);
    $tahsil2 = Tahsil::create(['name' => 'فوق لیسانس']);

    $user = analyticsUser($unitA, ['view_hr_dashboard'], [
        'status' => 'active',
        'e_id' => $estekhdam1->id,
        't_id' => $tahsil1->id,
    ]);
    Session::put('current_unit_id', $unitA->id);

    analyticsPerson($unitA, ['status' => 'active', 'e_id' => $estekhdam1->id, 't_id' => $tahsil1->id]);
    analyticsPerson($unitA, ['status' => 'retired', 'e_id' => $estekhdam2->id, 't_id' => $tahsil2->id]);
    analyticsPerson($unitA, ['status' => 'inactive', 'e_id' => $estekhdam1->id, 't_id' => $tahsil1->id]);
    analyticsPerson($unitB, ['status' => 'active', 'e_id' => $estekhdam1->id, 't_id' => $tahsil2->id]);

    $this->actingAs($user);

    $component = Livewire::test('dashboard')
        ->assertOk()
        ->assertSee('منابع انسانی')
        ->assertSee('ساختار سازمانی')
        ->assertSee('وضعیت پرسنل')
        ->assertSee('نوع استخدام')
        ->assertSee('تحصیلات')
        ->assertSee('پرسنل به تفکیک واحد')
        ->assertSee('پوشش نیروی انسانی')
        ->assertSee('تعداد واحدها به تفکیک نوع واحد')
        ->assertSee('واحدها به تفکیک سطح سازمانی')
        ->assertSeeHtml('id="dashboardHrStatusChart"')
        ->assertSeeHtml('id="dashboardHrEstekhdamChart"')
        ->assertSeeHtml('id="dashboardHrCoverageChart"')
        ->assertSeeHtml('id="dashboardHrTahsilChart"')
        ->assertSeeHtml('id="dashboardHrByUnitChart"')
        ->assertSeeHtml('id="dashboardOrgTypeChart"')
        ->assertSeeHtml('id="dashboardOrgDepthChart"');

    $hr = $component->instance()->hrAnalytics;

    expect($hr['total'])->toBe(5)
        ->and($hr['active'])->toBe(3)
        ->and($hr['inactive'])->toBe(1)
        ->and($hr['retired'])->toBe(1)
        ->and($hr['totalUnits'])->toBe(2)
        ->and($hr['coveredUnits'])->toBe(2)
        ->and($hr['vacantUnits'])->toBe(0);

    expect(analyticsRowsMap($hr['byStatus']))->toEqual(['فعال' => 3, 'غیرفعال' => 1, 'بازنشسته' => 1]);
    expect(analyticsRowsMap($hr['byEstekhdam']))->toEqual(['رسمی' => 4, 'پیمانی' => 1]);
    expect(analyticsRowsMap($hr['byTahsil']))->toEqual(['لیسانس' => 3, 'فوق لیسانس' => 2]);
    expect(analyticsRowsMap($hr['byUnit']))->toEqual(['مرکز تست' => 4, 'خانه تست' => 1]);
    expect(analyticsRowsMap($hr['byCoverage']))->toEqual(['دارای پرسنل' => 2]);

    $org = $component->instance()->orgStructureData;

    expect($org['totalUnits'])->toBe(2)
        ->and(analyticsRowsMap($org['byType']))->toEqual(['مرکز بهداشت' => 1, 'خانه بهداشت' => 1])
        ->and(analyticsRowsMap($org['byDepth']))->toEqual(['سطح 1' => 1, 'سطح 2' => 1]);

    $payload = analyticsDecodePayload($component->html());
    expect($payload)->toHaveKey('hr')
        ->and($payload['hr']['total'])->toBe(5)
        ->and($payload['org']['totalUnits'])->toBe(2);
});

test('user without view_hr_dashboard receives no HR payload or aggregate data', function () {
    $type = UnitType::create(['name' => 'بیمارستان']);
    $unit = Unit::factory()->create(['name' => 'واحد محرمانه', 'unit_type_id' => $type->id]);
    $user = analyticsUser($unit, [], ['status' => 'active']);
    Session::put('current_unit_id', $unit->id);
    analyticsPerson($unit, ['status' => 'retired']);

    $this->actingAs($user);

    $component = Livewire::test('dashboard')
        ->assertOk()
        ->assertSee('ساختار سازمانی')
        ->assertSeeHtml('id="dashboard-analytics-data"')
        ->assertSeeHtml('id="dashboardOrgTypeChart"')
        ->assertDontSeeHtml('id="dashboard-hr-heading"')
        ->assertDontSeeHtml('id="dashboardHrStatusChart"')
        ->assertDontSeeHtml('id="dashboardHrEstekhdamChart"')
        ->assertDontSeeHtml('id="dashboardHrCoverageChart"')
        ->assertDontSeeHtml('id="dashboardHrTahsilChart"')
        ->assertDontSeeHtml('id="dashboardHrByUnitChart"');

    expect($component->instance()->hrAnalytics)->toBe([]);

    $snapshotJson = json_encode($component->snapshot, JSON_UNESCAPED_UNICODE);
    foreach (['hrAnalytics', 'byStatus', 'byEstekhdam', 'byTahsil', 'byCoverage', 'byUnit'] as $key) {
        expect($snapshotJson)->not->toContain($key);
    }

    $payload = analyticsDecodePayload($component->html());
    expect($payload)->toHaveKey('org')
        ->and(array_key_exists('hr', $payload))->toBeFalse();
});

test('analytics are scoped to accessible units and caches do not leak across scopes or permissions', function () {
    $typeA = UnitType::create(['name' => 'نوع الف']);
    $typeB = UnitType::create(['name' => 'نوع ب']);
    $unitA = Unit::factory()->create(['name' => 'واحد الف', 'unit_type_id' => $typeA->id]);
    $unitB = Unit::factory()->create(['name' => 'واحد ب', 'unit_type_id' => $typeB->id]);
    $unitC = Unit::factory()->create(['name' => 'واحد ج', 'unit_type_id' => $typeB->id]);

    $userA = analyticsUser($unitA, ['view_hr_dashboard'], ['status' => 'active']);
    analyticsPerson($unitA, ['status' => 'retired']); // scope A: 2 persons

    $userB = analyticsUser($unitB, ['view_hr_dashboard'], ['status' => 'active']);
    analyticsPerson($unitB, ['status' => 'active']);
    analyticsPerson($unitB, ['status' => 'active']); // scope B: 3 persons

    // Same scope as A, no HR permission; its person lives outside A's scope.
    $userC = analyticsUser($unitA, [], ['status' => 'active'], $unitC);

    $this->actingAs($userA);
    Session::put('current_unit_id', $unitA->id);
    $resultA = Livewire::test('dashboard')->assertOk();

    expect($resultA->instance()->hrAnalytics['total'])->toBe(2);
    expect(analyticsRowsMap($resultA->instance()->hrAnalytics['byUnit']))->toEqual(['واحد الف' => 2]);
    expect(analyticsRowsMap($resultA->instance()->orgStructureData['byType']))->toEqual(['نوع الف' => 1]);

    $this->actingAs($userB);
    Session::put('current_unit_id', $unitB->id);
    $resultB = Livewire::test('dashboard')->assertOk();

    expect($resultB->instance()->hrAnalytics['total'])->toBe(3);
    expect(analyticsRowsMap($resultB->instance()->hrAnalytics['byUnit']))->toEqual(['واحد ب' => 3]);
    expect(analyticsRowsMap($resultB->instance()->orgStructureData['byType']))->toEqual(['نوع ب' => 1]);

    $this->actingAs($userC);
    Session::put('current_unit_id', $unitA->id);
    $resultC = Livewire::test('dashboard')->assertOk();

    expect($resultC->instance()->hrAnalytics)->toBe([]);
    expect(array_key_exists('hr', analyticsDecodePayload($resultC->html())))->toBeFalse();
    expect(analyticsRowsMap($resultC->instance()->orgStructureData['byType']))->toEqual(['نوع الف' => 1]);
});

test('unit counts by UnitType use real type names and hierarchy depth uses parent_id', function () {
    $typeA = UnitType::create(['name' => 'نوع آزمایشی الف']);
    $typeB = UnitType::create(['name' => 'نوع آزمایشی ب']);

    $root = Unit::factory()->create(['name' => 'ریشه', 'unit_type_id' => $typeA->id]);
    Unit::factory()->create(['name' => 'فرزند الف', 'parent_id' => $root->id, 'unit_type_id' => $typeA->id]);
    Unit::factory()->create(['name' => 'فرزند ب', 'parent_id' => $root->id, 'unit_type_id' => $typeB->id]);
    Unit::factory()->create(['name' => 'فرزند بدون نوع', 'parent_id' => $root->id, 'unit_type_id' => null]);
    $grandchild = Unit::factory()->create(['name' => 'نوه', 'parent_id' => $root->id, 'unit_type_id' => $typeA->id]);
    Unit::factory()->create(['name' => 'نبیره', 'parent_id' => $grandchild->id, 'unit_type_id' => $typeB->id]);

    $user = analyticsUser($root);
    Session::put('current_unit_id', $root->id);
    $this->actingAs($user);

    $component = Livewire::test('dashboard')->assertOk();
    $org = $component->instance()->orgStructureData;

    expect($org['totalUnits'])->toBe(6);
    expect(analyticsRowsMap($org['byType']))->toEqual([
        'نوع آزمایشی الف' => 3,
        'نوع آزمایشی ب' => 2,
        'بدون نوع' => 1,
    ]);
    expect(analyticsRowsMap($org['byDepth']))->toEqual([
        'سطح 1' => 1,
        'سطح 2' => 4,
        'سطح 3' => 1,
    ]);
});

test('empty scope renders empty states without chart containers', function () {
    $unit = Unit::factory()->create(['name' => 'واحد بدون عضویت']);
    $person = analyticsPerson($unit, ['status' => 'active']);
    $user = User::factory()->create(['n_code' => $person->n_code]);
    $user->givePermissionTo('view_hr_dashboard');
    // No user_units membership: accessibleUnitIds() is [].
    Session::forget('current_unit_id');

    $this->actingAs($user);

    $component = Livewire::test('dashboard')
        ->assertOk()
        ->assertSee('منابع انسانی')
        ->assertSee('ساختار سازمانی')
        ->assertSee('داده‌ای برای نمایش وجود ندارد')
        ->assertDontSeeHtml('id="dashboardHrStatusChart"')
        ->assertDontSeeHtml('id="dashboardHrCoverageChart"')
        ->assertDontSeeHtml('id="dashboardOrgTypeChart"')
        ->assertDontSeeHtml('id="dashboardOrgDepthChart"');

    $hr = $component->instance()->hrAnalytics;
    expect($hr['total'])->toBe(0)
        ->and($hr['totalUnits'])->toBe(0)
        ->and($hr['byStatus'])->toBe([])
        ->and($hr['byEstekhdam'])->toBe([])
        ->and($hr['byTahsil'])->toBe([])
        ->and($hr['byUnit'])->toBe([])
        ->and($hr['byCoverage'])->toBe([]);

    $org = $component->instance()->orgStructureData;
    expect($org)->toBe(['totalUnits' => 0, 'byType' => [], 'byDepth' => []]);
});

test('scope with a unit but zero personnel shows coverage without blank charts', function () {
    $type = UnitType::create(['name' => 'مرکز خدمات']);
    $unit = Unit::factory()->create(['name' => 'واحد خالی', 'unit_type_id' => $type->id]);
    $personUnit = Unit::factory()->create(['name' => 'واحد پرسنل خارج از دسترسی']);
    $user = analyticsUser($unit, ['view_hr_dashboard'], ['status' => 'active'], $personUnit);
    Session::put('current_unit_id', $unit->id);

    $this->actingAs($user);

    $component = Livewire::test('dashboard')
        ->assertOk()
        ->assertSee('داده‌ای برای نمایش وجود ندارد')
        ->assertSeeHtml('id="dashboardHrCoverageChart"')
        ->assertDontSeeHtml('id="dashboardHrStatusChart"')
        ->assertDontSeeHtml('id="dashboardHrByUnitChart"')
        ->assertSeeHtml('id="dashboardOrgTypeChart"');

    $hr = $component->instance()->hrAnalytics;
    expect($hr['total'])->toBe(0)
        ->and($hr['totalUnits'])->toBe(1)
        ->and($hr['coveredUnits'])->toBe(0)
        ->and($hr['vacantUnits'])->toBe(1)
        ->and(analyticsRowsMap($hr['byCoverage']))->toEqual(['بدون پرسنل' => 1]);

    $org = $component->instance()->orgStructureData;
    expect(analyticsRowsMap($org['byType']))->toEqual(['مرکز خدمات' => 1]);
});

test('dashboard analytics keep disabled Tickets and Zabbix untouched', function () {
    $unit = Unit::factory()->create(['name' => 'واحد ساده']);
    $user = analyticsUser($unit, ['view_hr_dashboard'], ['status' => 'active']);
    Session::put('current_unit_id', $unit->id);

    $this->actingAs($user);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    Livewire::test('dashboard')
        ->assertOk()
        ->assertSee('منابع انسانی')
        ->assertSee('ساختار سازمانی');

    $sql = implode("\n", $queries);
    expect($sql)->not->toContain('tickets')
        ->and($sql)->not->toContain('zabbix')
        ->and(Features::ticketsEnabled())->toBeFalse()
        ->and(Features::zabbixEnabled())->toBeFalse();
});

test('revoking view_hr_dashboard removes HR analytics on the next refresh', function () {
    $unit = Unit::factory()->create(['name' => 'واحد پویا']);
    $user = analyticsUser($unit, ['view_hr_dashboard'], ['status' => 'active']);
    Session::put('current_unit_id', $unit->id);

    $this->actingAs($user);

    $component = Livewire::test('dashboard')
        ->assertOk()
        ->assertSee('منابع انسانی')
        ->assertSeeHtml('id="dashboardHrStatusChart"');

    expect($component->instance()->hrAnalytics['total'])->toBe(1);

    $user->revokePermissionTo('view_hr_dashboard');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $component->call('refreshStats')
        ->assertOk()
        ->assertDontSeeHtml('id="dashboard-hr-heading"')
        ->assertDontSeeHtml('id="dashboardHrStatusChart"');

    expect($component->instance()->hrAnalytics)->toBe([]);
    expect(array_key_exists('hr', analyticsDecodePayload($component->html())))->toBeFalse();
});
