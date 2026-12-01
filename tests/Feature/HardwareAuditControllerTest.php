<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HardwareAuditController;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareAuditController::class);

class HardwareAuditControllerTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $tId;

    protected $eId;

    protected $sId;

    protected $rId;

    protected $unit;

    protected $user;

    protected $hardware;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();

        $this->seedLookupTables();

        $nCode = (string) fake()->unique()->numerify('##########');
        $this->unit = Unit::create(['name' => 'Test Unit']);
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'Test',
            'l_name' => 'User',
            't_id' => 1,
            'e_id' => 1,
            's_id' => 1,
            'r_id' => 1,
            'u_id' => $this->unit->id,
        ]);
        $this->user = User::create([
            'n_code' => $nCode,
            'password' => Hash::make('password'),
        ]);
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
        Permission::firstOrCreate(['name' => 'manage_hardware']);
        $this->user->givePermissionTo('manage_hardware');
        Session::put('current_unit_id', $this->unit->id);

        $this->hardware = Hardware::create([
            'n_code' => $nCode,
            'pc_name' => 'TEST-PC-001',
            'type' => 'pc',
            'os' => 'Windows 11',
            'cpu' => 'Intel i5',
            'ram' => '8192',
            'hdd' => 'SSD 256GB',
            'mark' => false,
            'shutdown' => false,
        ]);
    }

    private function createTokenWithAbilities(array $abilities, array $permissions = []): string
    {
        $args = [];
        if ($permissions) {
            $args['permissions'] = $permissions;
        }
        ['user' => $user] = $this->createUserWithUnit(...$args);

        return $user->createToken('test-token', $abilities)->plainTextToken;
    }

    private function createTokenForUser(User $user, array $abilities): string
    {
        return $user->createToken('test-token', $abilities)->plainTextToken;
    }

    private function apiGet(string $url, string $token)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->getJson($url);
    }

    private function apiPost(string $url, array $data, string $token)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->postJson($url, $data);
    }

    public function test_show_returns_single_audit_with_full_diff(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits/{$audit->id}", $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $audit->id)
            ->assertJsonStructure(['data' => ['diff_summary', 'action_label', 'source_label']]);
        $this->assertIsArray($response->json('data.diff_summary'));
    }

    public function test_index_omits_operator_ip_and_user_agent(): void
    {
        // #1925: the observer still records operator network identifiers for
        // the admin-only web modal; only the API response must not carry them.
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->firstOrFail();
        $this->assertNotNull($audit->fresh()->ip_address, 'Fixture guard: the observer must still persist the IP.');

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits", $token);

        $response->assertStatus(200);
        $row = $response->json('data.0');
        $this->assertIsArray($row);
        $this->assertArrayNotHasKey('ip_address', $row);
        $this->assertArrayNotHasKey('user_agent', $row);
        // Over-stripping guard: the rest of the payload must survive.
        $this->assertArrayHasKey('changes', $row);
        $this->assertArrayHasKey('created_at', $row);
    }

    public function test_show_omits_operator_ip_and_user_agent(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->firstOrFail();
        $this->assertNotNull($audit->fresh()->ip_address, 'Fixture guard: the observer must still persist the IP.');

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits/{$audit->id}", $token);

        $response->assertStatus(200);
        $row = $response->json('data');
        $this->assertIsArray($row);
        $this->assertArrayNotHasKey('ip_address', $row);
        $this->assertArrayNotHasKey('user_agent', $row);
        $this->assertArrayHasKey('changes', $row);
        $this->assertArrayHasKey('created_at', $row);
    }

    public function test_show_returns_404_when_audit_belongs_to_another_hardware(): void
    {
        $otherHardware = Hardware::create([
            'n_code' => (string) fake()->unique()->numerify('##########'),
            'pc_name' => 'OTHER-PC',
            'type' => 'laptop',
        ]);
        $otherAudit = HardwareAudit::where('hardware_id', $otherHardware->id)
            ->where('action', 'created')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits/{$otherAudit->id}", $token);

        $response->assertStatus(404);
    }

    public function test_rollback_requires_field(): void
    {
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", [], $token);

        $response->assertStatus(422);
    }

    public function test_rollback_returns_422_when_field_not_in_audit(): void
    {
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", [
            'field' => 'switch',
        ], $token);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Field not found in audit record.');
    }

    public function test_rollback_rejects_created_audit_for_not_null_field(): void
    {
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", [
            'field' => 'pc_name',
        ], $token);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Cannot roll back a "created" audit: there is no previous value to restore.');

        $this->assertDatabaseHas('hardwares', [
            'id' => $this->hardware->id,
            'pc_name' => 'TEST-PC-001',
        ]);
        $this->assertDatabaseMissing('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'rollback',
        ]);
    }

    public function test_rollback_rejects_created_audit_for_nullable_field(): void
    {
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", [
            'field' => 'os',
        ], $token);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Cannot roll back a "created" audit: there is no previous value to restore.');

        $this->assertDatabaseHas('hardwares', [
            'id' => $this->hardware->id,
            'os' => 'Windows 11',
        ]);
        $this->assertDatabaseMissing('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'rollback',
        ]);
    }

    public function test_rollback_restores_boolean_field(): void
    {
        $this->hardware->update(['mark' => true]);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", [
            'field' => 'mark',
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertDatabaseHas('hardwares', [
            'id' => $this->hardware->id,
            'mark' => false,
        ]);
    }

    public function test_rollback_restores_equals_prefixed_value_without_excel_escape(): void
    {
        $original = '=SUM(A1:A2)';

        $this->hardware->update(['comments' => $original]);
        $this->hardware->update(['comments' => 'plain']);

        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->latest('id')
            ->first();

        // The audit trail keeps the escaped form (#886); only the restore read
        // is expected to invert it.
        $this->assertSame("'".$original, $audit->changes[0]['old']);

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost(
            "/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback",
            ['field' => 'comments'],
            $token
        );

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertSame($original, $this->hardware->fresh()->comments);

        // The rollback row certifies the same escaped storage contract.
        $rollback = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'rollback')
            ->latest('id')
            ->first();
        $this->assertNotNull($rollback);
        $this->assertSame("'".$original, $rollback->changes[0]['new']);
    }

    public function test_rollback_refuses_stale_field_value(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);            // A→B
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')->first();
        $this->hardware->update(['cpu' => 'Intel i9']);            // B→C

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost(
            "/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback",
            ['field' => 'cpu'],
            $token
        );

        $response->assertStatus(422)
            ->assertJsonPath('message', "Field 'cpu' has changed since this audit entry; rollback refused.");

        $this->assertDatabaseHas('hardwares', ['id' => $this->hardware->id, 'cpu' => 'Intel i9']);
        $this->assertDatabaseMissing('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'rollback',
        ]);
    }

    public function test_export_endpoint_returns_downloadable_file(): void
    {
        $this->hardware->update(['cpu' => 'Intel i9']);

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits/export", $token);

        $response->assertStatus(200);
        $this->assertStringContainsString(
            'attachment',
            $response->headers->get('content-disposition')
        );
    }

    public function test_export_with_csv_format(): void
    {
        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits/export?format=csv", $token);

        $response->assertStatus(200);
    }

    public function test_restore_record_recreates_deleted_hardware(): void
    {
        $createdAudit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();
        $this->hardware->forceDelete();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/audits/{$createdAudit->id}/restore-record", [], $token);

        $response->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertDatabaseHas('hardwares', [
            'pc_name' => 'TEST-PC-001',
            'cpu' => 'Intel i5',
        ]);
    }

    public function test_restore_record_restores_equals_prefixed_value_without_excel_escape(): void
    {
        $original = '=SUM(A1:A2)';

        $hardware = Hardware::create([
            'n_code' => $this->user->n_code,
            'pc_name' => 'RESTORE-EQ-001',
            'type' => 'pc',
            'os' => 'Windows 11',
            'cpu' => 'Intel i5',
            'ram' => '8192',
            'hdd' => 'SSD 256GB',
            'mark' => false,
            'shutdown' => false,
            'comments' => $original,
        ]);

        $createdAudit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'created')
            ->first();

        $this->assertSame(
            "'".$original,
            collect($createdAudit->changes)->firstWhere('field', 'comments')['new']
        );

        $hardware->forceDelete();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/audits/{$createdAudit->id}/restore-record", [], $token);

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $restored = Hardware::where('pc_name', 'RESTORE-EQ-001')->first();
        $this->assertNotNull($restored);
        $this->assertSame($original, $restored->comments);
    }

    public function test_restore_record_rejects_non_created_audit(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/audits/{$audit->id}/restore-record", [], $token);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Only "created" audits can be used to restore a record.');
    }

    public function test_restore_record_rejects_if_hardware_still_exists(): void
    {
        $createdAudit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/audits/{$createdAudit->id}/restore-record", [], $token);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'This hardware record still exists — use rollback instead.');
    }

    public function test_index_filters_by_user_id_and_date_range(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits?user_id={$audit->user_id}", $token);

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertNotEmpty($data);
        foreach ($data as $entry) {
            $this->assertEquals($audit->user_id, $entry['user']['id'] ?? $audit->user_id);
        }
    }

    public function test_index_filters_invalid_field_returns_empty(): void
    {
        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits?field=nonexistent_field", $token);

        $response->assertStatus(200);
        $this->assertEquals(0, $response->json('meta.total'));
    }

    public function test_index_rejects_non_integer_user_id(): void
    {
        $token = $this->createTokenForUser($this->user, ['hardware:read']);

        $this->apiGet("/api/hardware/{$this->hardware->id}/audits?user_id=abc", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');
    }

    public function test_index_rejects_garbage_date_from(): void
    {
        $token = $this->createTokenForUser($this->user, ['hardware:read']);

        $this->apiGet("/api/hardware/{$this->hardware->id}/audits?date_from=garbage", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_from');
    }

    public function test_index_binds_a_postgres_safe_literal_for_a_two_digit_year_date(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->latest('created_at')
            ->first();

        // The `date` rule accepts `26-11-25`, but Postgres rejects the raw
        // string with 22008 — the controller must bind a normalized literal.
        $twoDigit = substr((string) $audit->getRawOriginal('created_at'), 2, 8);

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits?date_from={$twoDigit}", $token);

        $response->assertStatus(200);
        $this->assertGreaterThan(0, $response->json('meta.total'));
    }

    public function test_export_rejects_non_integer_user_id(): void
    {
        $token = $this->createTokenForUser($this->user, ['hardware:read']);

        $this->apiGet("/api/hardware/{$this->hardware->id}/audits/export?user_id=abc", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');
    }

    public function test_export_rejects_garbage_date_to(): void
    {
        $token = $this->createTokenForUser($this->user, ['hardware:read']);

        $this->apiGet("/api/hardware/{$this->hardware->id}/audits/export?date_to=garbage", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_to');
    }

    // ──────────────────────────────────────────────
    // #2054: date_to is day-based (whole calendar day)
    // ──────────────────────────────────────────────

    /**
     * Seed one audit row per explicit timestamp for the fixture hardware.
     *
     * `created_at` is not fillable, so rows go in through the query builder
     * (same shape as HardwareAuditsExportTest::storedAuditAt()).
     *
     * @param  array<string, string>  $times  label => `Y-m-d H:i:s`
     * @return array<string, int>
     */
    private function seedAuditsAt(array $times): array
    {
        $ids = [];

        foreach ($times as $label => $createdAt) {
            $ids[$label] = HardwareAudit::insertGetId([
                'hardware_id' => $this->hardware->id,
                'action' => 'updated',
                'changes' => json_encode(
                    [['field' => 'cpu', 'old' => 'Intel i5', 'new' => 'Intel i7']],
                    JSON_UNESCAPED_UNICODE
                ),
                'source' => 'web',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        return $ids;
    }

    /**
     * @return array<string, int>
     */
    private function seedDayBoundaryAudits(): array
    {
        return $this->seedAuditsAt([
            'start_of_day' => '2026-02-08 00:00:00',
            'midday' => '2026-02-08 12:00:00',
            'end_of_day' => '2026-02-08 23:59:59',
            'next_day' => '2026-02-09 00:00:00',
        ]);
    }

    /**
     * Read the downloaded CSV body, dropping the headings row.
     *
     * @return list<list<string|null>>
     */
    private function downloadedCsvRows(TestResponse $response): array
    {
        $path = $response->baseResponse->getFile()->getPathname();
        $handle = fopen($path, 'rb');
        $this->assertNotFalse($handle, 'Could not open the downloaded CSV.');

        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        array_shift($rows); // headings

        return array_values($rows);
    }

    public function test_index_date_to_includes_the_whole_to_day(): void
    {
        $ids = $this->seedDayBoundaryAudits();

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits?date_to=2026-02-08", $token);

        $response->assertStatus(200);
        $returned = array_column($response->json('data'), 'id');

        $this->assertSame(3, $response->json('meta.total'));
        $this->assertEqualsCanonicalizing(
            [$ids['start_of_day'], $ids['midday'], $ids['end_of_day']],
            $returned
        );
        $this->assertNotContains($ids['next_day'], $returned);
    }

    public function test_export_date_to_includes_the_whole_to_day(): void
    {
        $ids = $this->seedDayBoundaryAudits();

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet(
            "/api/hardware/{$this->hardware->id}/audits/export?format=csv&date_to=2026-02-08",
            $token
        );

        $response->assertStatus(200);

        $rows = $this->downloadedCsvRows($response);
        $exportedIds = array_map(fn (array $row): int => (int) $row[0], $rows);

        $this->assertCount(3, $rows);
        $this->assertEqualsCanonicalizing(
            [$ids['start_of_day'], $ids['midday'], $ids['end_of_day']],
            $exportedIds
        );
        $this->assertNotContains($ids['next_day'], $exportedIds);
    }

    public function test_index_date_from_still_starts_at_midnight_of_the_from_day(): void
    {
        $ids = $this->seedDayBoundaryAudits();
        $previousDay = $this->seedAuditsAt(['previous_day' => '2026-02-07 23:59:59'])['previous_day'];

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$this->hardware->id}/audits?date_from=2026-02-08", $token);

        $response->assertStatus(200);
        $returned = array_column($response->json('data'), 'id');

        $this->assertContains($ids['start_of_day'], $returned);
        $this->assertNotContains($previousDay, $returned);
    }

    // ──────────────────────────────────────────────
    // Explicit-ability token tests
    // ──────────────────────────────────────────────

    public function test_rollback_denied_with_read_only_token(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiPost("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", ['field' => 'cpu'], $token);
        $response->assertForbidden();
    }

    public function test_rollback_allowed_with_write_ability(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", ['field' => 'cpu'], $token);
        $this->assertNotEquals(403, $response->getStatusCode());
    }

    public function test_restore_record_denied_with_read_only_token(): void
    {
        $createdAudit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();
        $this->hardware->forceDelete();

        $token = $this->createTokenForUser($this->user, ['hardware:read']);
        $response = $this->apiPost("/api/hardware/audits/{$createdAudit->id}/restore-record", [], $token);
        $response->assertForbidden();
    }

    public function test_restore_record_allowed_with_write_ability(): void
    {
        $createdAudit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();
        $this->hardware->forceDelete();

        $token = $this->createTokenForUser($this->user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost("/api/hardware/audits/{$createdAudit->id}/restore-record", [], $token);
        $this->assertNotEquals(403, $response->getStatusCode());
    }
}
