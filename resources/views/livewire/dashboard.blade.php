<?php

use App\Models\ActivityLog;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Services\DailySeries;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Spatie\Permission\Models\Role;

return new class extends Component
{
    /** Days covered by the ticket trend chart — one definition shared with /api/reports (#736). */
    private const TICKET_CHART_DAYS = 30;

    /**
     * Per-request copy of AccessService::accessibleUnitIds() resolved by
     * loadStats(). Private (never serialised), so the new analytics computed
     * properties reuse the same scope without paying another version read.
     *
     * @var array<int>|null
     */
    private ?array $dashboardAccessibleIds = null;

    public int $totalUsers = 0;

    public int $totalPersons = 0;

    public int $totalUnits = 0;

    public int $totalTickets = 0;

    public int $openTickets = 0;

    public int $completedTickets = 0;

    public int $totalTodos = 0;

    public int $pendingTodos = 0;

    public int $completedTodos = 0;

    public int $linkedTodos = 0;

    public int $totalRoles = 0;

    // آمار امروز
    public int $todayTickets = 0;

    public int $todayTodos = 0;

    public int $todayActivities = 0;

    // آمار تفصیلی تیکت‌ها
    public int $urgentTickets = 0;

    public int $normalTickets = 0;

    public int $lowTickets = 0;

    public int $overdueTickets = 0;

    public float $avgResolutionDays = 0;

    public bool $showHelpModal = false;

    public int $refreshInterval = 0;

    public bool $emptyScope = false;

    public function mount(): void
    {
        $settings = auth()->user()->settings ?? [];
        $this->refreshInterval = $settings['dashboard_refresh'] ?? 0;

        $this->loadStats();
    }

    public function loadStats(): void
    {
        $ticketsEnabled = \App\Support\Features::ticketsEnabled();
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();
        $this->dashboardAccessibleIds = $accessibleIds;
        $this->emptyScope = $accessibleIds === [];
        $scopeKey = \App\Support\ScopeCacheKey::hash($accessibleIds);
        $userId = auth()->id();
        // Issue #1872: `[]` must compile to `0 = 1`, never to `IN ()`
        // (invalid SQL) and never to a dropped predicate (fail-open, #819).
        $idList = implode(',', array_fill(0, count($accessibleIds), '?'));
        $unitIn = fn (string $column): string => $accessibleIds === []
            ? '0 = 1'
            : "{$column} IN ({$idList})";
        // Issue #1290: version lookup and key shape are the service's job.
        $cache = app(\App\Services\CacheInvalidationServiceInterface::class);

        // Scoped stats — consolidated with PostgreSQL FILTER
        // #1872: the empty-scope early return is gone. Persons/units/tickets
        // already fail closed via `0 = 1`; only the todo counters are
        // user-dependent (a null-unit todo belongs to its creator, #838).
        $stats = $cache->remember('dashboard', $scopeKey, function () use ($accessibleIds, $unitIn, $userId, $ticketsEnabled) {
            // Persons + Units + Users in one shot.
            // #2053: the user total is scoped by the same predicate the
            // dashboard already uses for "users I can see" (#849 pattern):
            // the HR person's unit OR an explicit `user_units` membership.
            // Soft-deleted accounts are excluded — this is a display count,
            // not the access/audit list of the recent-activities block below.
            $row = DB::selectOne("
                SELECT
                    (SELECT COUNT(*) FROM persons WHERE {$unitIn('u_id')}) AS total_persons,
                    (SELECT COUNT(*) FROM units WHERE {$unitIn('id')}) AS total_units,
                    (SELECT COUNT(*) FROM users u
                        WHERE u.deleted_at IS NULL
                          AND (
                              EXISTS (SELECT 1 FROM persons p
                                      WHERE p.n_code = u.n_code AND {$unitIn('p.u_id')})
                              OR EXISTS (SELECT 1 FROM user_units uu
                                         WHERE uu.user_id = u.id AND {$unitIn('uu.unit_id')})
                          )) AS total_users
            ", array_merge($accessibleIds, $accessibleIds, $accessibleIds, $accessibleIds));

            // Tickets: total, open, completed — #2411: bypass in the preview
            // edition (no Ticket query, zeroed fields).
            $ticketRow = null;
            if ($ticketsEnabled) {
                // #1728: OPEN comes from Ticket::openSql() — the single definition.
                $openExpr = Ticket::openSql();
                $ticketRow = DB::selectOne("
                    SELECT
                        COUNT(*) AS total_tickets,
                        COUNT(*) FILTER (WHERE {$openExpr}) AS open_tickets,
                        COUNT(*) FILTER (WHERE status = 'completed') AS completed_tickets
                    FROM tickets WHERE {$unitIn('unit_id')}
                ", $accessibleIds);
            }

            // Todos: total, pending, completed
            // #1872 — same null-unit contract as Todo::accessibleTo(): a
            // unit-less todo belongs to its creator. `user_id = NULL` is never
            // true in Postgres, so a null actor stays fail-closed.
            $todoRow = DB::selectOne("
                SELECT
                    COUNT(*) AS total_todos,
                    COUNT(*) FILTER (WHERE is_completed = false) AS pending_todos,
                    COUNT(*) FILTER (WHERE is_completed = true) AS completed_todos
                FROM todos WHERE ({$unitIn('unit_id')} OR (unit_id IS NULL AND user_id = ?))
            ", array_merge($accessibleIds, [$userId]));

            // Linked todos (tickets.task_id -> todos.id) — ticket-specific
            // contribution, bypassed when Tickets is disabled (#2411).
            $linkedTodos = $ticketsEnabled
                ? DB::selectOne("
                    SELECT COUNT(DISTINCT t.id) AS cnt
                    FROM todos t
                    WHERE ({$unitIn('t.unit_id')} OR (t.unit_id IS NULL AND t.user_id = ?))
                      AND EXISTS (SELECT 1 FROM tickets WHERE task_id = t.id)
                ", array_merge($accessibleIds, [$userId]))
                : null;

            return [
                'totalPersons' => (int) ($row->total_persons ?? 0),
                'totalUnits' => (int) ($row->total_units ?? 0),
                'totalUsers' => (int) ($row->total_users ?? 0),
                'totalTickets' => (int) ($ticketRow->total_tickets ?? 0),
                'openTickets' => (int) ($ticketRow->open_tickets ?? 0),
                'completedTickets' => (int) ($ticketRow->completed_tickets ?? 0),
                'totalTodos' => (int) ($todoRow->total_todos ?? 0),
                'pendingTodos' => (int) ($todoRow->pending_todos ?? 0),
                'completedTodos' => (int) ($todoRow->completed_todos ?? 0),
                'linkedTodos' => (int) ($linkedTodos->cnt ?? 0),
            ];
        }, 5, ['segment' => 'stats', 'uid' => $userId, 'tickets' => $ticketsEnabled]);

        $this->totalUsers = $stats['totalUsers'];

        // #2053: the `roles` table has no unit column and Spatie teams are
        // off, so roles cannot be scoped. The card is permission-gated
        // instead — and the value stays 0 for everyone else, because public
        // Livewire properties ship in the browser payload even when Blade
        // hides the card.
        $this->totalRoles = auth()->user()?->can('manage_roles') ? Role::count() : 0;

        // Today stats — 1 consolidated query
        // #1872: no empty-scope early return — only todo counts are
        // user-dependent, and todayTickets/todayActivities fail closed on
        // their own (`whereIn` on `[]` compiles to `0 = 1`).
        $todayStats = $cache->remember('dashboard', $scopeKey, function () use ($accessibleIds, $userId, $ticketsEnabled) {
            $today = now()->startOfDay()->toDateTimeString();
            // #1057: this is an ACCESS list, not a display list. Soft-deleted
            // users inside the unit scope keep their audit rows; widening only
            // the deletion state (never the unit scope) is what keeps the
            // report complete. Declared `withoutGlobalScope()` — the
            // `withTrashed()` macro is invisible to PHPStan.
            $userIds = User::query()
                ->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class)
                ->whereHas('person', fn ($q) => $q->whereIn('u_id', $accessibleIds))
                ->orWhereHas('units', fn ($q) => $q->whereIn('units.id', $accessibleIds))
                ->pluck('id')->toArray();
            $userIdStr = $userIds ? implode(',', $userIds) : '0';

            return [
                'todayTickets' => $ticketsEnabled
                    ? Ticket::whereIn('unit_id', $accessibleIds)
                        ->where('created_at', '>=', $today)->count()
                    : 0,
                'todayTodos' => Todo::accessibleTo($accessibleIds, $userId)
                    ->where('created_at', '>=', $today)->count(),
                'todayActivities' => ActivityLog::whereIn('user_id', $userIds)
                    ->where('created_at', '>=', $today)->count(),
            ];
        }, 2, ['segment' => 'today', 'uid' => $userId, 'tickets' => $ticketsEnabled]);

        // Ticket details — 1 consolidated query
        $details = $cache->remember('dashboard', $scopeKey, function () use ($accessibleIds, $ticketsEnabled) {
            if (! $ticketsEnabled || $accessibleIds === []) {
                return [
                    'urgentTickets' => 0,
                    'normalTickets' => 0,
                    'lowTickets' => 0,
                    'overdueTickets' => 0,
                    'avgResolutionDays' => 0.0,
                ];
            }

            $idList = implode(',', array_fill(0, count($accessibleIds), '?'));
            $diffExpr = match (DB::getDriverName()) {
                'pgsql' => 'EXTRACT(EPOCH FROM (completed_at - created_at)) / 86400',
                'sqlite' => 'julianday(completed_at) - julianday(created_at)',
                default => 'DATEDIFF(completed_at, created_at)',
            };

            // #1728: OPEN comes from Ticket::openSql() — the single definition.
            $openExpr = Ticket::openSql();
            $row = DB::selectOne("
                SELECT
                    COUNT(*) FILTER (WHERE priority = 'urgent' AND {$openExpr}) AS urgent,
                    COUNT(*) FILTER (WHERE priority = 'normal' AND {$openExpr}) AS normal,
                    COUNT(*) FILTER (WHERE priority = 'low' AND {$openExpr}) AS low,
                    COUNT(*) FILTER (WHERE {$openExpr} AND deadline < NOW()) AS overdue,
                    AVG(CASE WHEN status = 'completed' AND completed_at IS NOT NULL THEN {$diffExpr} END) AS avg_days
                FROM tickets WHERE unit_id IN ({$idList})
            ", $accessibleIds);

            return [
                'urgentTickets' => (int) ($row->urgent ?? 0),
                'normalTickets' => (int) ($row->normal ?? 0),
                'lowTickets' => (int) ($row->low ?? 0),
                'overdueTickets' => (int) ($row->overdue ?? 0),
                'avgResolutionDays' => (float) ($row->avg_days ?? 0),
            ];
        }, 3, ['segment' => 'ticket_details', 'tickets' => $ticketsEnabled]);

        $this->totalPersons = $stats['totalPersons'];
        $this->totalUnits = $stats['totalUnits'];
        $this->totalTickets = $stats['totalTickets'];
        $this->openTickets = $stats['openTickets'];
        $this->completedTickets = $stats['completedTickets'];
        $this->totalTodos = $stats['totalTodos'];
        $this->pendingTodos = $stats['pendingTodos'];
        $this->completedTodos = $stats['completedTodos'];
        $this->linkedTodos = $stats['linkedTodos'];

        $this->todayTickets = $todayStats['todayTickets'];
        $this->todayTodos = $todayStats['todayTodos'];
        $this->todayActivities = $todayStats['todayActivities'];

        $this->urgentTickets = $details['urgentTickets'];
        $this->normalTickets = $details['normalTickets'];
        $this->lowTickets = $details['lowTickets'];
        $this->overdueTickets = $details['overdueTickets'];
        $this->avgResolutionDays = $details['avgResolutionDays'];
    }

    /**
     * Auto-refresh entry point (#1164). `mount()` is a protected
     * Livewire lifecycle method and cannot be called from the client, so the
     * dashboard's refresh interval targets this action instead.
     *
     * Values stay cache-backed: after invalidation (`dashboard_version`
     * bump) or TTL expiry, the next call re-queries — this is not a
     * cache bypass.
     */
    public function refreshStats(): void
    {
        $this->loadStats();
    }

    // داده‌های نمودار تیکت‌ها — TTL 5 دقیقه
    public function getTicketChartDataProperty(): array
    {
        if (! \App\Support\Features::ticketsEnabled()) {
            return ['categories' => [], 'series' => []];
        }

        $scopeKey = \App\Support\ScopeCacheKey::hash(app(AccessService::class)->accessibleUnitIds());

        return app(\App\Services\CacheInvalidationServiceInterface::class)
            ->remember('dashboard', $scopeKey, function () {
                $accessibleIds = app(AccessService::class)->accessibleUnitIds();

                // Issue #736: the window is 30 days ending today, with every day
                // present (zeros included). The previous `ORDER BY day` +
                // `LIMIT 30` returned the *oldest* 30 days, so recent days were
                // missing from the chart entirely.
                $days = DailySeries::lastDays(self::TICKET_CHART_DAYS)
                    ->counts(Ticket::query()->whereIn('unit_id', $accessibleIds), 'created_at');

                return [
                    'categories' => array_map(
                        fn (array $row) => \App\Support\JalaliDateFormatter::format(\Carbon\Carbon::parse($row['day']), 'm/d'),
                        $days
                    ),
                    'series' => array_column($days, 'count'),
                ];
            }, 5, ['segment' => 'ticket_chart']);
    }

    // داده‌های نمودار وضعیت تیکت‌ها — TTL 5 دقیقه
    public function getTicketStatusDataProperty(): array
    {
        if (! \App\Support\Features::ticketsEnabled()) {
            return [];
        }

        $scopeKey = \App\Support\ScopeCacheKey::hash(app(AccessService::class)->accessibleUnitIds());

        return app(\App\Services\CacheInvalidationServiceInterface::class)
            ->remember('dashboard', $scopeKey, function () {
                $accessibleIds = app(AccessService::class)->accessibleUnitIds();

                return Ticket::whereIn('unit_id', $accessibleIds)
                    ->selectRaw('status, count(*) as count')
                    ->groupBy('status')
                    ->pluck('count', 'status')
                    ->toArray();
            }, 5, ['segment' => 'ticket_status']);
    }

    // آخرین فعالیت‌ها — TTL 2 دقیقه
    public function getRecentActivitiesProperty(): \Illuminate\Database\Eloquent\Collection
    {
        // #2339: /activity-log requires `manage_users`, so the dashboard feed
        // is gated the same way. Return an empty collection for non-holders
        // so computed data never ships in the payload (same doctrine as
        // `totalRoles` above).
        if (! auth()->user()?->can('manage_users')) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        $scopeKey = \App\Support\ScopeCacheKey::hash(app(AccessService::class)->accessibleUnitIds());

        return app(\App\Services\CacheInvalidationServiceInterface::class)->remember('dashboard', $scopeKey, function () {
            $accessibleIds = app(AccessService::class)->accessibleUnitIds();
            // #1057: include soft-deleted users in scope so their activity
            // stays in the audit trail; the unit predicate is unchanged.
            $userIds = User::query()
                ->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class)
                ->whereHas('person', fn ($q) => $q->whereIn('u_id', $accessibleIds))
                ->orWhereHas('units', fn ($q) => $q->whereIn('units.id', $accessibleIds))
                ->pluck('id')->toArray();

            return ActivityLog::with(['user' => fn ($q) => \App\Support\ActorLabel::eagerLoadActor($q)])
                ->whereIn('user_id', $userIds)
                ->latest()->take(10)->get();
        }, 2, ['segment' => 'recent_activities']);
    }

    /**
     * Zabbix sync state for the status banner (#740).
     *
     * The traffic charts can only be showing fresh numbers when the LAST
     * run succeeded inside the 5-minute cache TTL — this separates "sync
     * سالم" from "reading stale cache" (and from a job that stopped running
     * entirely), which the cache alone could never tell apart.
     *
     * Reads the row through the DB facade so the import block (and with it
     * the anonymous class line the PHPStan baseline is keyed on) stays
     * untouched.
     *
     * @return array{state: string, time: string, cache: bool}
     */
    public function getZabbixSyncStatusProperty(): array
    {
        if (! \App\Support\Features::zabbixEnabled()) {
            return ['state' => 'unknown', 'time' => '', 'cache' => false];
        }

        $latest = DB::table('zabbix_sync_logs')->orderByDesc('id')->first();

        if ($latest === null) {
            return ['state' => 'unknown', 'time' => '', 'cache' => false];
        }

        $ranAt = strtotime((string) $latest->ran_at);
        $time = $ranAt !== false ? date('H:i', $ranAt) : '';
        $cache = Cache::has('zabbix_traffic_data');

        if ($latest->success) {
            return [
                // Fresh = last success inside the 5-minute cache TTL.
                'state' => ($ranAt !== false && $ranAt > time() - 300) ? 'ok' : 'stale',
                'time' => $time,
                'cache' => $cache,
            ];
        }

        return [
            'state' => 'failing',
            'time' => $time,
            'cache' => $cache,
        ];
    }

    /**
     * Scope for the dashboard analytics computed properties.
     *
     * `loadStats()` resolves AccessService::accessibleUnitIds() during mount
     * and refresh; reusing that value here keeps a single access resolution
     * per dashboard render (AccessServiceMemoizationTest pins the count).
     * A Livewire update that does not call loadStats falls back to the same
     * authoritative AccessService method, never to an unrestricted query.
     *
     * @return array<int>
     */
    private function dashboardAccessibleUnitIds(): array
    {
        if ($this->dashboardAccessibleIds === null) {
            $this->dashboardAccessibleIds = app(AccessService::class)->accessibleUnitIds();
        }

        return $this->dashboardAccessibleIds;
    }

    /**
     * HR summary analytics for the main dashboard (#2417).
     *
     * Permission-gated here as well as in Blade: a caller without
     * `view_hr_dashboard` gets an empty array and no query runs, so no HR
     * aggregate can end up in an inert payload or a Livewire snapshot.
     * Every aggregate is limited to the caller's accessible units; an empty
     * scope returns the empty shape instead of an unrestricted query.
     * Aggregate-only: no person names, national codes or individual rows.
     *
     * @return array{
     *     total: int,
     *     active: int,
     *     inactive: int,
     *     retired: int,
     *     totalUnits: int,
     *     coveredUnits: int,
     *     vacantUnits: int,
     *     byStatus: list<array{name: string, total: int}>,
     *     byEstekhdam: list<array{name: string, total: int}>,
     *     byTahsil: list<array{name: string, total: int}>,
     *     byUnit: list<array{name: string, total: int}>,
     *     byCoverage: list<array{name: string, total: int}>
     * }|array{}
     */
    public function getHrAnalyticsProperty(): array
    {
        if (! auth()->user()?->can('view_hr_dashboard')) {
            return [];
        }

        $accessibleIds = $this->dashboardAccessibleUnitIds();
        $scopeKey = \App\Support\ScopeCacheKey::hash($accessibleIds);

        return app(\App\Services\CacheInvalidationServiceInterface::class)->remember(
            'hr_stats',
            $scopeKey,
            function () use ($accessibleIds) {
                if ($accessibleIds === []) {
                    return [
                        'total' => 0,
                        'active' => 0,
                        'inactive' => 0,
                        'retired' => 0,
                        'totalUnits' => 0,
                        'coveredUnits' => 0,
                        'vacantUnits' => 0,
                        'byStatus' => [],
                        'byEstekhdam' => [],
                        'byTahsil' => [],
                        'byUnit' => [],
                        'byCoverage' => [],
                    ];
                }

                // The single IN list is safe: accessibleUnitIds() is the
                // authoritative, fail-closed scope from AccessService.
                $idList = implode(',', array_fill(0, count($accessibleIds), '?'));

                $statusRow = DB::selectOne("
                    SELECT
                        COUNT(*) AS total,
                        COUNT(*) FILTER (WHERE status = 'active') AS active,
                        COUNT(*) FILTER (WHERE status = 'inactive') AS inactive,
                        COUNT(*) FILTER (WHERE status = 'retired') AS retired
                    FROM persons WHERE u_id IN ({$idList})
                ", $accessibleIds);

                $coverageRow = DB::selectOne("
                    SELECT
                        COUNT(*) AS total_units,
                        COUNT(*) FILTER (
                            WHERE EXISTS (SELECT 1 FROM persons p WHERE p.u_id = units.id)
                        ) AS covered_units
                    FROM units WHERE id IN ({$idList})
                ", $accessibleIds);

                $total = (int) ($statusRow->total ?? 0);
                $active = (int) ($statusRow->active ?? 0);
                $inactive = (int) ($statusRow->inactive ?? 0);
                $retired = (int) ($statusRow->retired ?? 0);
                $totalUnits = (int) ($coverageRow->total_units ?? 0);
                $coveredUnits = (int) ($coverageRow->covered_units ?? 0);
                $vacantUnits = max(0, $totalUnits - $coveredUnits);

                $byStatus = [];
                foreach ([
                    'active' => ['فعال', $active],
                    'inactive' => ['غیرفعال', $inactive],
                    'retired' => ['بازنشسته', $retired],
                ] as [$label, $count]) {
                    if ($count > 0) {
                        $byStatus[] = ['name' => $label, 'total' => $count];
                    }
                }

                $estekhdamRows = DB::table('persons')
                    ->join('estekhdams', 'persons.e_id', '=', 'estekhdams.id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->selectRaw('estekhdams.name AS name, COUNT(*) AS total')
                    ->groupBy('estekhdams.id', 'estekhdams.name')
                    ->orderByDesc('total')
                    ->orderBy('estekhdams.name')
                    ->get();
                $byEstekhdam = [];
                foreach ($estekhdamRows as $row) {
                    $byEstekhdam[] = [
                        'name' => (string) $row->name,
                        'total' => (int) $row->total,
                    ];
                }

                $tahsilRows = DB::table('persons')
                    ->join('tahsils', 'persons.t_id', '=', 'tahsils.id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->selectRaw('tahsils.name AS name, COUNT(*) AS total')
                    ->groupBy('tahsils.id', 'tahsils.name')
                    ->orderByDesc('total')
                    ->orderBy('tahsils.name')
                    ->get();
                $byTahsil = [];
                foreach ($tahsilRows as $row) {
                    $byTahsil[] = [
                        'name' => (string) $row->name,
                        'total' => (int) $row->total,
                    ];
                }

                // Bounded category count for a large org tree: top ten units
                // by headcount; each tooltip still carries the full unit name
                // and exact count.
                $unitRows = DB::table('persons')
                    ->join('units', 'persons.u_id', '=', 'units.id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->selectRaw('units.name AS name, COUNT(*) AS total')
                    ->groupBy('units.id', 'units.name')
                    ->orderByDesc('total')
                    ->orderBy('units.name')
                    ->limit(10)
                    ->get();
                $byUnit = [];
                foreach ($unitRows as $row) {
                    $byUnit[] = [
                        'name' => (string) $row->name,
                        'total' => (int) $row->total,
                    ];
                }

                $byCoverage = [];
                if ($totalUnits > 0) {
                    if ($coveredUnits > 0) {
                        $byCoverage[] = ['name' => 'دارای پرسنل', 'total' => $coveredUnits];
                    }
                    if ($vacantUnits > 0) {
                        $byCoverage[] = ['name' => 'بدون پرسنل', 'total' => $vacantUnits];
                    }
                }

                return [
                    'total' => $total,
                    'active' => $active,
                    'inactive' => $inactive,
                    'retired' => $retired,
                    'totalUnits' => $totalUnits,
                    'coveredUnits' => $coveredUnits,
                    'vacantUnits' => $vacantUnits,
                    'byStatus' => $byStatus,
                    'byEstekhdam' => $byEstekhdam,
                    'byTahsil' => $byTahsil,
                    'byUnit' => $byUnit,
                    'byCoverage' => $byCoverage,
                ];
            },
            5,
            ['segment' => 'dashboard_hr', 'can_view_hr' => true]
        );
    }

    /**
     * Organization structure analytics for the main dashboard (#2417).
     *
     * Unit-level only: counts by real UnitType name and by hierarchy depth
     * derived from the real `units.parent_id` relation. It never reads
     * person rows, so it is safe for users without `view_hr_dashboard`.
     * Always limited to accessible units; empty scope returns an empty shape.
     *
     * @return array{
     *     totalUnits: int,
     *     byType: list<array{name: string, total: int}>,
     *     byDepth: list<array{name: string, total: int}>
     * }
     */
    public function getOrgStructureDataProperty(): array
    {
        $accessibleIds = $this->dashboardAccessibleUnitIds();
        $scopeKey = \App\Support\ScopeCacheKey::hash($accessibleIds);
        $canViewHr = (bool) auth()->user()?->can('view_hr_dashboard');

        return app(\App\Services\CacheInvalidationServiceInterface::class)->remember(
            'hr_stats',
            $scopeKey,
            function () use ($accessibleIds) {
                if ($accessibleIds === []) {
                    return ['totalUnits' => 0, 'byType' => [], 'byDepth' => []];
                }

                $idList = implode(',', array_fill(0, count($accessibleIds), '?'));
                $totalRow = DB::selectOne(
                    "SELECT COUNT(*) AS total FROM units WHERE id IN ({$idList})",
                    $accessibleIds
                );
                $totalUnits = (int) ($totalRow->total ?? 0);

                $typeRows = DB::select("
                    SELECT COALESCE(unit_types.name, 'بدون نوع') AS name, COUNT(*) AS total
                    FROM units
                    LEFT JOIN unit_types ON units.unit_type_id = unit_types.id
                    WHERE units.id IN ({$idList})
                    GROUP BY unit_types.id, unit_types.name
                    ORDER BY total DESC, name ASC
                ", $accessibleIds);

                $byType = [];
                foreach ($typeRows as $row) {
                    $byType[] = [
                        'name' => (string) $row->name,
                        'total' => (int) $row->total,
                    ];
                }

                // Depth is relative to the accessible scope's roots: a unit is
                // level 1 when its parent is null or outside the scope. The
                // path array cuts a parent_id cycle the same way the rest of
                // the app treats cycles as a bounded worst case.
                $depthRows = DB::select("
                    WITH RECURSIVE scope AS (
                        SELECT id, parent_id FROM units WHERE id IN ({$idList})
                    ),
                    roots AS (
                        SELECT s.id, 0 AS depth
                        FROM scope s
                        LEFT JOIN scope p ON p.id = s.parent_id
                        WHERE p.id IS NULL
                    ),
                    tree AS (
                        SELECT s.id, 0 AS depth, ARRAY[s.id] AS path
                        FROM scope s
                        WHERE s.id IN (SELECT id FROM roots)
                        UNION ALL
                        SELECT s.id, t.depth + 1, t.path || s.id
                        FROM scope s
                        JOIN tree t ON s.parent_id = t.id
                        WHERE NOT (s.id = ANY(t.path))
                          AND t.depth < 100
                    )
                    SELECT depth, COUNT(*) AS total
                    FROM tree
                    GROUP BY depth
                    ORDER BY depth ASC
                ", $accessibleIds);

                $byDepth = [];
                foreach ($depthRows as $row) {
                    $byDepth[] = [
                        'name' => 'سطح '.((int) $row->depth + 1),
                        'total' => (int) $row->total,
                    ];
                }

                return [
                    'totalUnits' => $totalUnits,
                    'byType' => $byType,
                    'byDepth' => $byDepth,
                ];
            },
            5,
            ['segment' => 'dashboard_org', 'can_view_hr' => $canViewHr]
        );
    }
}; ?>
@php
    $ticketsEnabled = \App\Support\Features::ticketsEnabled();
    $zabbixEnabled = \App\Support\Features::zabbixEnabled();
@endphp
<div
    @if($refreshInterval > 0)
        x-data="dashboardRefresh"
        data-interval="{{ $refreshInterval * 1000 }}"
    @endif
>
    <x-header title="داشبورد مدیریت اطلاعات سلامت" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="dashboard" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="dashboard" />

    @if($emptyScope)
        <div class="alert alert-info mb-6" role="alert">
            <x-icon name="o-information-circle" class="w-5 h-5" />
            <span>واحدی برای نمایش انتخاب نشده</span>
        </div>
    @endif

    {{-- وضعیت sync زیبکس — سالم / کش قدیمی / ناموفق (#740) — #2411: hidden with Zabbix --}}
    @if($zabbixEnabled)
    @if(($zabbixSync = $this->zabbixSyncStatus)['state'] !== 'unknown')
        <div class="mb-6 alert {{ ['ok' => 'alert-success', 'stale' => 'alert-warning', 'failing' => 'alert-error'][$zabbixSync['state']] }} shadow-sm" role="alert">
            <x-icon name="o-server-stack" class="w-5 h-5" />
            <span>
                @if($zabbixSync['state'] === 'ok')
                    sync زیبکس سالم — آخرین: {{ $zabbixSync['time'] }}
                @elseif($zabbixSync['state'] === 'failing')
                    sync زیبکس ناموفق
                    — {{ $zabbixSync['cache'] ? 'نمایش از کش قدیمی' : 'داده ترافیک در دسترس نیست' }}
                @else
                    آخرین sync زیبکس قدیمی است — {{ $zabbixSync['time'] }}
                @endif
            </span>
        </div>
    @endif
    @endif

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <x-stat
            title="کاربران"
            value="{{ number_format($totalUsers) }}"
            icon="o-users"
            color="text-primary"
            description="تعداد کاربران در محدوده دسترسی"
        />
        <x-stat
            title="پرسنل"
            value="{{ number_format($totalPersons) }}"
            icon="o-user-group"
            color="text-secondary"
            description="تعداد کل پرسنل ثبت‌شده"
        />
        <x-stat
            title="واحدها"
            value="{{ number_format($totalUnits) }}"
            icon="o-building-office-2"
            color="text-accent"
            description="تعداد کل واحدهای سازمانی"
        />
        {{-- #2053: roles cannot be unit-scoped, so this card is gated by the
             existing `manage_roles` permission (never a new one). --}}
        @can('manage_roles')
            <x-stat
                title="نقش‌ها"
                value="{{ number_format($totalRoles) }}"
                icon="o-key"
                color="text-neutral"
                description="تعداد نقش‌های تعریف‌شده"
            />
        @endcan
    </div>

    @if($ticketsEnabled)
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
        <x-stat
            title="کل تیکت‌ها"
            value="{{ number_format($totalTickets) }}"
            icon="o-ticket"
            color="text-info"
            description="تعداد کل تیکت‌های ثبت‌شده"
        />
        <x-stat
            title="تیکت‌های باز"
            value="{{ number_format($openTickets) }}"
            icon="o-arrow-path"
            color="text-warning"
            description="تیکت‌های در انتظار بررسی"
        />
        <x-stat
            title="تیکت‌های تکمیل شده"
            value="{{ number_format($completedTickets) }}"
            icon="o-check-circle"
            color="text-success"
            description="تعداد تیکت‌های بسته شده"
        />
    </div>
    @endif

    @if($ticketsEnabled)
    {{-- Inert data for the ticket charts in dashboard-charts.js.
         Must sit INSIDE the root element: Livewire drops trailing
         content after the root close tag (chunk-5 lesson). --}}
    <script type="application/json" nonce="{{ Vite::cspNonce() }}" id="dashboard-chart-data">@json(['trend' => $this->ticketChartData, 'status' => $this->ticketStatusData])</script>

    {{-- نمودارهای تعاملی --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        {{-- نمودار روند تیکت‌ها --}}
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-chart-bar" class="w-5 h-5 text-info" />
                روند ایجاد تیکت‌ها (۳۰ روز اخیر)
            </h3>
            <div id="ticketTrendChart" wire:ignore class="h-[250px]"></div>
        </x-card>

        {{-- نمودار وضعیت تیکت‌ها --}}
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-chart-pie" class="w-5 h-5 text-warning" />
                وضعیت تیکت‌ها
            </h3>
            <div id="ticketStatusChart" wire:ignore class="h-[250px]"></div>
        </x-card>
    </div>
    @endif

    {{-- #2417: inert analytics payload. The HR key is built only for holders
         of view_hr_dashboard; for everyone else it never enters the DOM or
         the component snapshot. Org statistics are unit-level and scoped. --}}
    @php
        $orgAnalytics = $this->orgStructureData;
        $hrAnalytics = auth()->user()?->can('view_hr_dashboard') ? $this->hrAnalytics : null;
        $analyticsPayload = ['org' => $orgAnalytics];
        if ($hrAnalytics !== null) {
            $analyticsPayload['hr'] = $hrAnalytics;
        }
    @endphp
    <script type="application/json" nonce="{{ Vite::cspNonce() }}" id="dashboard-analytics-data">@json($analyticsPayload)</script>

    @can('view_hr_dashboard')
    <section class="mb-6" aria-labelledby="dashboard-hr-heading">
        <div class="flex items-center justify-between mb-3">
            <h2 id="dashboard-hr-heading" class="font-bold text-base flex items-center gap-2">
                <x-icon name="o-user-group" class="w-5 h-5 text-secondary" />
                منابع انسانی
            </h2>
            <a href="/hr-dashboard" class="text-xs text-primary hover:underline" wire:navigate>تحلیل تفصیلی ←</a>
        </div>

        @if(($hrAnalytics['total'] ?? 0) === 0 && ($hrAnalytics['totalUnits'] ?? 0) === 0)
            <x-card shadow>
                <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                    <x-icon name="o-user-group" class="w-8 h-8" />
                    <span>داده‌ای برای نمایش وجود ندارد</span>
                </div>
            </x-card>
        @else
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                        <x-icon name="o-chart-pie" class="w-5 h-5 text-success" />
                        وضعیت پرسنل
                    </h3>
                    @if(! empty($hrAnalytics['byStatus']))
                        <div id="dashboardHrStatusChart" wire:ignore class="h-[250px]"></div>
                    @else
                        <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                            <x-icon name="o-chart-pie" class="w-7 h-7" />
                            <span>داده‌ای برای نمایش وجود ندارد</span>
                        </div>
                    @endif
                </x-card>

                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                        <x-icon name="o-chart-pie" class="w-5 h-5 text-info" />
                        نوع استخدام
                    </h3>
                    @if(! empty($hrAnalytics['byEstekhdam']))
                        <div id="dashboardHrEstekhdamChart" wire:ignore class="h-[250px]"></div>
                    @else
                        <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                            <x-icon name="o-chart-pie" class="w-7 h-7" />
                            <span>داده‌ای برای نمایش وجود ندارد</span>
                        </div>
                    @endif
                </x-card>

                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                        <x-icon name="o-chart-pie" class="w-5 h-5 text-warning" />
                        پوشش نیروی انسانی
                    </h3>
                    @if(! empty($hrAnalytics['byCoverage']))
                        <div id="dashboardHrCoverageChart" wire:ignore class="h-[220px]"></div>
                        <p class="text-[11px] text-base-content/60 text-center mt-2">
                            {{ number_format($hrAnalytics['coveredUnits'] ?? 0) }} از {{ number_format($hrAnalytics['totalUnits'] ?? 0) }} واحد دارای پرسنل
                            — {{ number_format($hrAnalytics['vacantUnits'] ?? 0) }} واحد بدون پرسنل
                        </p>
                    @else
                        <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                            <x-icon name="o-chart-pie" class="w-7 h-7" />
                            <span>داده‌ای برای نمایش وجود ندارد</span>
                        </div>
                    @endif
                </x-card>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                        <x-icon name="o-chart-bar" class="w-5 h-5 text-primary" />
                        تحصیلات
                    </h3>
                    @if(! empty($hrAnalytics['byTahsil']))
                        <div id="dashboardHrTahsilChart" wire:ignore class="w-full min-h-[220px]"></div>
                    @else
                        <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                            <x-icon name="o-chart-bar" class="w-7 h-7" />
                            <span>داده‌ای برای نمایش وجود ندارد</span>
                        </div>
                    @endif
                </x-card>

                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                        <x-icon name="o-chart-bar" class="w-5 h-5 text-accent" />
                        پرسنل به تفکیک واحد
                        <span class="text-[10px] font-normal text-base-content/50">(حداکثر ۱۰ واحد)</span>
                    </h3>
                    @if(! empty($hrAnalytics['byUnit']))
                        <div id="dashboardHrByUnitChart" wire:ignore class="w-full min-h-[220px]"></div>
                    @else
                        <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                            <x-icon name="o-chart-bar" class="w-7 h-7" />
                            <span>داده‌ای برای نمایش وجود ندارد</span>
                        </div>
                    @endif
                </x-card>
            </div>
        @endif
    </section>
    @endcan

    <section class="mb-6" aria-labelledby="dashboard-org-heading">
        <div class="flex items-center justify-between mb-3">
            <h2 id="dashboard-org-heading" class="font-bold text-base flex items-center gap-2">
                <x-icon name="o-building-office-2" class="w-5 h-5 text-accent" />
                ساختار سازمانی
            </h2>
        </div>

        @if(($orgAnalytics['totalUnits'] ?? 0) === 0)
            <x-card shadow>
                <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                    <x-icon name="o-building-office-2" class="w-8 h-8" />
                    <span>داده‌ای برای نمایش وجود ندارد</span>
                </div>
            </x-card>
        @else
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                        <x-icon name="o-chart-bar" class="w-5 h-5 text-primary" />
                        تعداد واحدها به تفکیک نوع واحد
                    </h3>
                    @if(! empty($orgAnalytics['byType']))
                        <div id="dashboardOrgTypeChart" wire:ignore class="w-full min-h-[220px]"></div>
                    @else
                        <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                            <x-icon name="o-chart-bar" class="w-7 h-7" />
                            <span>داده‌ای برای نمایش وجود ندارد</span>
                        </div>
                    @endif
                </x-card>

                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                        <x-icon name="o-chart-bar" class="w-5 h-5 text-secondary" />
                        واحدها به تفکیک سطح سازمانی
                    </h3>
                    @if(! empty($orgAnalytics['byDepth']))
                        <div id="dashboardOrgDepthChart" wire:ignore class="w-full min-h-[220px]"></div>
                    @else
                        <div class="flex flex-col items-center justify-center py-8 text-base-content/40 text-xs gap-2">
                            <x-icon name="o-chart-bar" class="w-7 h-7" />
                            <span>داده‌ای برای نمایش وجود ندارد</span>
                        </div>
                    @endif
                </x-card>
            </div>
        @endif
    </section>

    {{-- نمودار پیشرفت وظایف --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        {{-- کارت آمار وظایف --}}
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-calendar-days" class="w-5 h-5 text-primary" />
                وضعیت وظایف
            </h3>
            <div class="space-y-4">
                @php
                    $todoPercent = $totalTodos > 0 ? round(($completedTodos / $totalTodos) * 100) : 0;
                @endphp
                <div>
                    <div class="flex justify-between text-xs mb-1">
                        <span>انجام شده</span>
                        <span class="font-bold">{{ $completedTodos }} / {{ $totalTodos }} ({{ $todoPercent }}%)</span>
                    </div>
                    <div class="w-full bg-base-200 rounded-full h-3">
                        <div id="todo-progress-fill" :style="{ width: '{{ $todoPercent }}%' }" class="bg-success h-3 rounded-full transition-all duration-500"></div>
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-4 pt-4 border-t border-base-200">
                    <div class="text-center">
                        <div class="text-2xl font-bold text-info">{{ $totalTodos }}</div>
                        <div class="text-xs text-base-content/50">کل وظایف</div>
                    </div>
                    <div class="text-center">
                        <div class="text-2xl font-bold text-warning">{{ $pendingTodos }}</div>
                        <div class="text-xs text-base-content/50">در انتظار</div>
                    </div>
                    <div class="text-center">
                        <div class="text-2xl font-bold text-success">{{ $completedTodos }}</div>
                        <div class="text-xs text-base-content/50">انجام شده</div>
                    </div>
                </div>
            </div>
        </x-card>

        {{-- کارت ارتباط تیکت و وظایف — #2411: ticket contribution, hidden with Tickets --}}
        @if($ticketsEnabled)
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-link" class="w-5 h-5 text-secondary" />
                ارتباط تیکت و وظایف
            </h3>
            <div class="space-y-4">
                @php
                    $linkedPercent = $totalTodos > 0 ? round(($linkedTodos / $totalTodos) * 100) : 0;
                    $unlinkedTodos = $totalTodos - $linkedTodos;
                @endphp
                <div>
                    <div class="flex justify-between text-xs mb-1">
                        <span>وظایف با تیکت مرتبط</span>
                        <span class="font-bold">{{ $linkedTodos }} / {{ $totalTodos }} ({{ $linkedPercent }}%)</span>
                    </div>
                    <div class="w-full bg-base-200 rounded-full h-3">
                        <div id="linked-progress-fill" :style="{ width: '{{ $linkedPercent }}%' }" class="bg-secondary h-3 rounded-full transition-all duration-500"></div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-4 pt-4 border-t border-base-200">
                    <div class="text-center">
                        <div class="text-2xl font-bold text-secondary">{{ $linkedTodos }}</div>
                        <div class="text-xs text-base-content/50">با تیکت</div>
                    </div>
                    <div class="text-center">
                        <div class="text-2xl font-bold text-base-content/30">{{ $unlinkedTodos }}</div>
                        <div class="text-xs text-base-content/50">بدون تیکت</div>
                    </div>
                </div>

                <div class="pt-4 border-t border-base-200">
                    <div class="flex items-center gap-2 text-xs text-base-content/50">
                        <x-icon name="o-information-circle" class="w-4 h-4" />
                        <span>وظایفی که حداقل یک تیکت به آنها مرتبط شده است</span>
                    </div>
                </div>
            </div>
        </x-card>
        @endif
    </div>

    {{-- خلاصه امروز --}}
    <x-card shadow>
        <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
            <x-icon name="o-sun" class="w-5 h-5 text-warning" />
            خلاصه امروز
        </h3>
        <div class="grid {{ $ticketsEnabled ? 'grid-cols-3' : 'grid-cols-2' }} gap-4">
            @if($ticketsEnabled)
            <div class="text-center p-3 bg-info/10 rounded-xl">
                <div class="text-2xl font-bold text-info">{{ $todayTickets }}</div>
                <div class="text-xs text-base-content/50">تیکت جدید</div>
            </div>
            @endif
            <div class="text-center p-3 bg-success/10 rounded-xl">
                <div class="text-2xl font-bold text-success">{{ $todayTodos }}</div>
                <div class="text-xs text-base-content/50">وظیفه جدید</div>
            </div>
            <div class="text-center p-3 bg-warning/10 rounded-xl">
                <div class="text-2xl font-bold text-warning">{{ $todayActivities }}</div>
                <div class="text-xs text-base-content/50">فعالیت کل</div>
            </div>
        </div>
    </x-card>

    {{-- آمار تفصیلی تیکت‌ها — #2411: hidden with Tickets --}}
    @if($ticketsEnabled)
    <x-card shadow>
        <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
            <x-icon name="o-chart-bar" class="w-5 h-5 text-primary" />
            آمار تفصیلی تیکت‌ها
        </h3>
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
            <div class="stat bg-error/10 rounded-xl p-4">
                <div class="stat-title text-xs text-error">فوری</div>
                <div class="stat-value text-lg font-bold text-error">{{ $urgentTickets }}</div>
            </div>
            <div class="stat bg-warning/10 rounded-xl p-4">
                <div class="stat-title text-xs text-warning">عادی</div>
                <div class="stat-value text-lg font-bold text-warning">{{ $normalTickets }}</div>
            </div>
            <div class="stat bg-success/10 rounded-xl p-4">
                <div class="stat-title text-xs text-success">کم‌اهمیت</div>
                <div class="stat-value text-lg font-bold text-success">{{ $lowTickets }}</div>
            </div>
            <div class="stat bg-error/10 rounded-xl p-4">
                <div class="stat-title text-xs text-error">سررسید گذشته</div>
                <div class="stat-value text-lg font-bold text-error">{{ $overdueTickets }}</div>
            </div>
            <div class="stat bg-info/10 rounded-xl p-4">
                <div class="stat-title text-xs text-info">میانگین حل (روز)</div>
                <div class="stat-value text-lg font-bold text-info">{{ number_format($avgResolutionDays, 1) }}</div>
            </div>
        </div>
    </x-card>
    @endif

    {{-- آخرین فعالیت‌ها — #2339: هم‌گیت با صفحه‌ی activity-log (manage_users) --}}
    @can('manage_users')
    <x-card shadow>
        <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
            <x-icon name="o-clock" class="w-5 h-5 text-primary" />
            آخرین فعالیت‌ها
            <a href="/activity-log" class="text-xs text-primary hover:underline mr-auto" wire:navigate>مشاهده همه →</a>
        </h3>
        <div class="space-y-2">
            @forelse($this->recentActivities as $activity)
            @php
                $icon = match($activity->type) {
                    'created' => ['o-plus-circle', 'text-success'],
                    'updated' => ['o-pencil-square', 'text-info'],
                    'deleted' => ['o-trash', 'text-error'],
                    'login' => ['o-arrow-right-on-rectangle', 'text-primary'],
                    'logout' => ['o-arrow-left-on-rectangle', 'text-warning'],
                    default => ['o-document-text', 'text-base-content'],
                };
            @endphp
            <div class="flex items-center gap-3 p-2 rounded-lg hover:bg-base-200 transition">
                <x-icon name="{{ $icon[0] }}" class="w-5 h-5 {{ $icon[1] }}" />
                <div class="flex-1 min-w-0">
                    <p class="text-sm truncate">{{ $activity->description }}</p>
                    <p class="text-[10px] text-base-content/50">{{ \App\Support\ActorLabel::for($activity->user) }}</p>
                </div>
                <span class="text-[10px] text-base-content/40 whitespace-nowrap">{{ \Carbon\Carbon::parse($activity->created_at)->diffForHumans() }}</span>
            </div>
            @empty
            <div class="text-center py-8 text-base-content/30">
                <x-icon name="o-clock" class="w-10 h-10 mx-auto mb-2" />
                <p class="text-sm">هنوز فعالیتی ثبت نشده</p>
            </div>
            @endforelse
        </div>
    </x-card>
    @endcan

    @assets
    <script src="{{ asset('js/chart/highcharts.js') }}"></script>
    <script src="{{ asset('js/chart/accessibility.js') }}"></script>
    @endassets

    {{-- Issue #1352 / #1496: the progress-fill widths are data-driven. They are
         set via object `:style` (CSSOM, CSP-exempt — same precedent as
         map-dashboard) instead of a nonce'd `<style>` block: the nonce does
         not survive wire:navigate (the head-merge parses the new page with
         DOMParser, which strips it), so the block violated `style-src-elem`
         with a per-run hash. Do not move the widths back into `<style>`. --}}

</div>