<?php

namespace App\Services\DrillFlow;

use App\Models\DrillFlow\Activity;
use App\Models\DrillFlow\Consumable;
use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\ShiftActivity;
use App\Models\DrillFlow\ShiftConsumable;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DrillFlowMetricsService
{
    /**
     * Active statuses counted in operational totals & KPIs.
     *
     * @return array<int, string>
     */
    public function activeStatuses(bool $onlyApproved = false): array
    {
        return $onlyApproved
            ? [ShiftReport::STATUS_APPROVED]
            : [ShiftReport::STATUS_SUBMITTED, ShiftReport::STATUS_APPROVED];
    }

    /**
     * Base ShiftReport query scoped by user permissions and dashboard/export filters.
     *
     * @param  array<string, mixed>  $filters
     */
    public function scopedShiftReportsQuery(User $user, array $filters = []): Builder
    {
        $onlyApproved = (bool) ($filters['only_approved'] ?? false);
        $statuses = $this->activeStatuses($onlyApproved);

        $query = ShiftReport::query()->whereIn('status', $statuses);

        if ($user->isContractor()) {
            $query->where('contractor_id', $user->contractor_id);
        } else {
            if (! empty($filters['contractor_id'])) {
                $query->where('contractor_id', (int) $filters['contractor_id']);
            }

            $hasGlobal = (bool) $user->df_all_projects
                || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin'));

            if (! $hasGlobal) {
                $proyectoIds = $user->accessibleDrillFlowProyectoIds();
                $query->where(function (Builder $q) use ($proyectoIds): void {
                    $q->whereNull('proyecto_id')
                        ->orWhereIn('proyecto_id', $proyectoIds);
                });
            }
        }

        if (! empty($filters['sede_id'])) {
            $query->where('sede_id', (int) $filters['sede_id']);
        }

        if (! empty($filters['proyecto_id'])) {
            $query->where('proyecto_id', (int) $filters['proyecto_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('report_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('report_date', '<=', $filters['date_to']);
        }

        return $query;
    }

    /**
     * Distinct ShiftReport IDs associated with a drill hole (prevents double counting
     * when a single shift has multiple runs like DIAMANTE + CASING for the same hole).
     *
     * @return Collection<int, int>
     */
    public function getDistinctReportIdsForHole(
        DfDrillHole $hole,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $onlyApproved = false,
    ): Collection {
        $statuses = $this->activeStatuses($onlyApproved);

        return ShiftDrillingRun::query()
            ->where('df_drill_hole_id', $hole->id)
            ->whereHas('shiftReport', function (Builder $q) use ($statuses, $dateFrom, $dateTo): void {
                $q->whereIn('status', $statuses)
                    ->when($dateFrom, fn (Builder $sub) => $sub->whereDate('report_date', '>=', $dateFrom))
                    ->when($dateTo, fn (Builder $sub) => $sub->whereDate('report_date', '<=', $dateTo));
            })
            ->distinct()
            ->pluck('shift_report_id')
            ->map(fn ($id): int => (int) $id);
    }

    /**
     * Comprehensive accumulated summary for a single drill hole.
     *
     * @return array<string, mixed>
     */
    public function getDrillHoleSummary(
        DfDrillHole $hole,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $onlyApproved = false,
    ): array {
        $reportIds = $this->getDistinctReportIdsForHole($hole, $dateFrom, $dateTo, $onlyApproved);

        $reports = $reportIds->isEmpty()
            ? collect()
            : ShiftReport::query()
                ->whereIn('id', $reportIds)
                ->orderByDesc('report_date')
                ->orderByRaw("CASE WHEN shift = 'NOCHE' THEN 2 WHEN shift = 'DIA' THEN 1 ELSE 0 END DESC")
                ->get();

        $approvedIds = $reports->where('status', ShiftReport::STATUS_APPROVED)->pluck('id');
        $submittedIds = $reports->where('status', ShiftReport::STATUS_SUBMITTED)->pluck('id');

        $drilledRunsQuery = ShiftDrillingRun::query()
            ->where('df_drill_hole_id', $hole->id)
            ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
            ->whereIn('shift_report_id', $reportIds);

        $totalMeters = round((float) (clone $drilledRunsQuery)->sum('advance'), 2);
        $approvedMeters = $approvedIds->isEmpty()
            ? 0.0
            : round((float) ShiftDrillingRun::query()
                ->where('df_drill_hole_id', $hole->id)
                ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
                ->whereIn('shift_report_id', $approvedIds)
                ->sum('advance'), 2);
        $pendingMeters = $submittedIds->isEmpty()
            ? 0.0
            : round((float) ShiftDrillingRun::query()
                ->where('df_drill_hole_id', $hole->id)
                ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
                ->whereIn('shift_report_id', $submittedIds)
                ->sum('advance'), 2);

        $waterGal = round((float) $reports->sum('flowmeter_total_gal'), 2);
        $waterM3 = round((float) $reports->sum('flowmeter_total_m3'), 3);
        $dieselLiters = round((float) $reports->sum('diesel_liters'), 2);

        $activities = $reportIds->isEmpty()
            ? collect()
            : ShiftActivity::query()
                ->whereIn('shift_report_id', $reportIds)
                ->with('activity')
                ->get();

        $productiveHours = round((float) $activities
            ->filter(fn (ShiftActivity $a): bool => (bool) $a->activity?->counts_toward_shift_hours && (bool) $a->activity?->is_productive)
            ->sum('hours'), 2);

        $nonProductiveHours = round((float) $activities
            ->filter(fn (ShiftActivity $a): bool => (bool) $a->activity?->counts_toward_shift_hours && ! (bool) $a->activity?->is_productive)
            ->sum('hours'), 2);

        $effectiveHours = round($productiveHours + $nonProductiveHours, 2);
        $informativeHours = round((float) $activities
            ->filter(fn (ShiftActivity $a): bool => ! (bool) $a->activity?->counts_toward_shift_hours)
            ->sum('hours'), 2);

        $shiftsCount = $reports->count();
        $plannedDepth = $hole->planned_depth !== null ? (float) $hole->planned_depth : null;
        $currentDepth = (float) $hole->current_depth;

        $progressPct = ($plannedDepth && $plannedDepth > 0)
            ? round(min(100, ($currentDepth / $plannedDepth) * 100), 1)
            : null;

        $efficiencyPct = $effectiveHours > 0
            ? round(($productiveHours / $effectiveHours) * 100, 1)
            : 0.0;

        $avgMetersPerShift = $shiftsCount > 0 ? round($totalMeters / $shiftsCount, 2) : 0.0;
        $avgMetersPerProductiveHour = $productiveHours > 0 ? round($totalMeters / $productiveHours, 2) : 0.0;
        $dieselPerMeter = $totalMeters > 0 ? round($dieselLiters / $totalMeters, 2) : 0.0;

        /** @var ?ShiftReport $lastReport */
        $lastReport = $reports->first();

        return [
            'shifts_count' => $shiftsCount,
            'approved_shifts' => $approvedIds->count(),
            'pending_shifts' => $submittedIds->count(),
            'current_depth' => $currentDepth,
            'planned_depth' => $plannedDepth,
            'progress_pct' => $progressPct,
            'total_meters' => $totalMeters,
            'approved_meters' => $approvedMeters,
            'pending_meters' => $pendingMeters,
            'water_gal' => $waterGal,
            'water_m3' => $waterM3,
            'diesel_liters' => $dieselLiters,
            'diesel_per_meter' => $dieselPerMeter,
            'productive_hours' => $productiveHours,
            'non_productive_hours' => $nonProductiveHours,
            'effective_hours' => $effectiveHours,
            'informative_hours' => $informativeHours,
            'efficiency_pct' => $efficiencyPct,
            'avg_meters_per_shift' => $avgMetersPerShift,
            'avg_meters_per_productive_hour' => $avgMetersPerProductiveHour,
            'last_report_date' => $lastReport?->report_date,
            'last_report_shift' => $lastReport?->shift,
        ];
    }

    /**
     * Aggregated consumables for a single drill hole across its distinct shift reports.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getDrillHoleConsumablesSummary(
        DfDrillHole $hole,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $onlyApproved = false,
    ): Collection {
        $reportIds = $this->getDistinctReportIdsForHole($hole, $dateFrom, $dateTo, $onlyApproved);

        if ($reportIds->isEmpty()) {
            return collect();
        }

        return ShiftConsumable::query()
            ->whereIn('shift_report_id', $reportIds)
            ->with('consumable')
            ->get()
            ->groupBy('consumable_id')
            ->map(function (Collection $items): array {
                /** @var ?Consumable $consumable */
                $consumable = $items->first()?->consumable;

                return [
                    'code' => $consumable?->code ?? '—',
                    'name' => $consumable?->name ?? 'Desconocido',
                    'brand' => $consumable?->brand ?? '—',
                    'presentation' => $consumable?->presentation ?? '—',
                    'total_quantity' => round((float) $items->sum('quantity'), 2),
                    'occurrences' => $items->count(),
                ];
            })
            ->sortByDesc('total_quantity')
            ->values();
    }

    /**
     * Aggregated hours by activity for a single drill hole across its distinct shift reports.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getDrillHoleActivitiesBreakdown(
        DfDrillHole $hole,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $onlyApproved = false,
    ): Collection {
        $reportIds = $this->getDistinctReportIdsForHole($hole, $dateFrom, $dateTo, $onlyApproved);

        if ($reportIds->isEmpty()) {
            return collect();
        }

        $items = ShiftActivity::query()
            ->whereIn('shift_report_id', $reportIds)
            ->with('activity')
            ->get();

        $totalEffective = (float) $items
            ->filter(fn (ShiftActivity $a): bool => (bool) $a->activity?->counts_toward_shift_hours)
            ->sum('hours');

        return $items
            ->groupBy('activity_id')
            ->map(function (Collection $group) use ($totalEffective): array {
                /** @var ?Activity $activity */
                $activity = $group->first()?->activity;
                $hours = round((float) $group->sum('hours'), 2);
                $counts = (bool) ($activity?->counts_toward_shift_hours ?? true);

                return [
                    'code' => $activity?->code ?? '—',
                    'name' => $activity?->name ?? 'Desconocida',
                    'category' => Activity::CATEGORY_LABELS[$activity?->category ?? ''] ?? ($activity?->category ?? '—'),
                    'counts_toward_shift_hours' => $counts,
                    'is_productive' => (bool) ($activity?->is_productive ?? false),
                    'hours' => $hours,
                    'pct' => ($counts && $totalEffective > 0) ? round(($hours / $totalEffective) * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('hours')
            ->values();
    }

    /**
     * Period KPIs for the DrillFlow Dashboard.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getPeriodDashboardMetrics(User $user, array $filters = []): array
    {
        $reports = $this->scopedShiftReportsQuery($user, $filters)->get();
        $reportIds = $reports->pluck('id');

        $approvedIds = $reports->where('status', ShiftReport::STATUS_APPROVED)->pluck('id');
        $submittedIds = $reports->where('status', ShiftReport::STATUS_SUBMITTED)->pluck('id');

        $totalMeters = $reportIds->isEmpty()
            ? 0.0
            : round((float) ShiftDrillingRun::query()
                ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
                ->whereIn('shift_report_id', $reportIds)
                ->sum('advance'), 2);

        $approvedMeters = $approvedIds->isEmpty()
            ? 0.0
            : round((float) ShiftDrillingRun::query()
                ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
                ->whereIn('shift_report_id', $approvedIds)
                ->sum('advance'), 2);

        $pendingMeters = $submittedIds->isEmpty()
            ? 0.0
            : round((float) ShiftDrillingRun::query()
                ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
                ->whereIn('shift_report_id', $submittedIds)
                ->sum('advance'), 2);

        $activeHolesCount = $reportIds->isEmpty()
            ? 0
            : ShiftDrillingRun::query()
                ->whereIn('shift_report_id', $reportIds)
                ->distinct('df_drill_hole_id')
                ->count('df_drill_hole_id');

        $pendingValidationCount = $this->scopedShiftReportsQuery($user, array_merge($filters, ['only_approved' => false]))
            ->where('status', ShiftReport::STATUS_SUBMITTED)
            ->count();

        $rejectedCount = ShiftReport::query()
            ->where('status', ShiftReport::STATUS_REJECTED)
            ->when($user->isContractor(), fn (Builder $q) => $q->where('contractor_id', $user->contractor_id))
            ->when(! $user->isContractor() && ! empty($filters['contractor_id']), fn (Builder $q) => $q->where('contractor_id', (int) $filters['contractor_id']))
            ->when(! empty($filters['sede_id']), fn (Builder $q) => $q->where('sede_id', (int) $filters['sede_id']))
            ->when(! empty($filters['proyecto_id']), fn (Builder $q) => $q->where('proyecto_id', (int) $filters['proyecto_id']))
            ->when(! empty($filters['date_from']), fn (Builder $q) => $q->whereDate('report_date', '>=', $filters['date_from']))
            ->when(! empty($filters['date_to']), fn (Builder $q) => $q->whereDate('report_date', '<=', $filters['date_to']))
            ->count();

        return [
            'reports_count' => $reports->count(),
            'active_holes_count' => $activeHolesCount,
            'total_meters' => $totalMeters,
            'approved_meters' => $approvedMeters,
            'pending_meters' => $pendingMeters,
            'water_gal' => round((float) $reports->sum('flowmeter_total_gal'), 2),
            'water_m3' => round((float) $reports->sum('flowmeter_total_m3'), 3),
            'diesel_liters' => round((float) $reports->sum('diesel_liters'), 2),
            'pending_validation_count' => $pendingValidationCount,
            'rejected_count' => $rejectedCount,
        ];
    }

    /**
     * Daily drilled meters series for ChartWidget.
     *
     * @param  array<string, mixed>  $filters
     * @return array{labels: array<int, string>, meters: array<int, float>}
     */
    public function getDailyDrillingSeries(User $user, array $filters = []): array
    {
        $reports = $this->scopedShiftReportsQuery($user, $filters)
            ->with(['drillingRuns' => fn ($q) => $q->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)])
            ->orderBy('report_date')
            ->get();

        $byDate = $reports
            ->groupBy(fn (ShiftReport $r): string => $r->report_date->format('Y-m-d'))
            ->map(fn (Collection $dayReports): float => round(
                (float) $dayReports->sum(fn (ShiftReport $r): float => (float) $r->drillingRuns->sum('advance')),
                2,
            ));

        return [
            'labels' => $byDate->keys()->map(fn (string $d): string => date('d/m', strtotime($d)))->values()->all(),
            'meters' => $byDate->values()->all(),
        ];
    }

    /**
     * Effective activity hours grouped by activity code for ChartWidget.
     *
     * @param  array<string, mixed>  $filters
     * @return array{labels: array<int, string>, hours: array<int, float>}
     */
    public function getActivityHoursDistribution(User $user, array $filters = []): array
    {
        $reportIds = $this->scopedShiftReportsQuery($user, $filters)->pluck('id');

        if ($reportIds->isEmpty()) {
            return ['labels' => [], 'hours' => []];
        }

        $grouped = ShiftActivity::query()
            ->whereIn('shift_report_id', $reportIds)
            ->whereHas('activity', fn (Builder $q) => $q->where('counts_toward_shift_hours', true))
            ->with('activity')
            ->get()
            ->groupBy(fn (ShiftActivity $a): string => $a->activity?->code ?? 'OTR')
            ->map(fn (Collection $rows, string $code): array => [
                'label' => $code.' — '.($rows->first()?->activity?->name ?? $code),
                'hours' => round((float) $rows->sum('hours'), 2),
            ])
            ->sortByDesc('hours')
            ->take(8)
            ->values();

        return [
            'labels' => $grouped->pluck('label')->all(),
            'hours' => $grouped->pluck('hours')->all(),
        ];
    }
}
