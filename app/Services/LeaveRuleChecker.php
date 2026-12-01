<?php

namespace App\Services;

use App\Models\Leave_types;
use App\Models\Leave_requests;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Validation\ValidationException;

/**
 * All leave rules live here so store(), update() and approve() share one source of truth.
 *
 * Rules:
 *  1. Overlap  - a person can't have two leaves on the same day (any type).
 *  2. Gap      - the requested type's min_gap_days must separate it from the person's other leaves.
 *  3. Balance  - days used in a calendar year can't exceed the type's max_days_per_year.
 *                The allowance resets every Jan 1. A request that spans two years is
 *                split, and each year's part is checked against that year's balance.
 */
class LeaveRuleChecker
{
    /**
     * Statuses that use up the yearly allowance.
     * Only approved leave counts. Add 'pending' here if you want people to be
     * unable to stack more pending requests than they have days for.
     */
    public const BALANCE_STATUSES = ['approved'];

    /** Statuses that block overlapping / too-close requests. */
    public const BLOCKING_STATUSES = ['pending', 'approved'];

    /**
     * Full check used when an employee submits or edits a request.
     *
     * @throws ValidationException
     */
    public function validate(int $userId, Leave_types $type, $start, $end, ?int $ignoreId = null): void
    {
        $start = Carbon::parse($start)->startOfDay();
        $end   = Carbon::parse($end)->startOfDay();

        $this->assertNoConflict($userId, $type, $start, $end, $ignoreId);
        $this->assertBalance($userId, $type, $start, $end, $ignoreId);
    }

    /**
     * Balance only. Also called when a manager approves a request, because
     * pending requests don't count, so the balance may have changed since it was submitted.
     *
     * @throws ValidationException
     */
    public function assertBalance(int $userId, Leave_types $type, $start, $end, ?int $ignoreId = null): void
    {
        $limit = $type->max_days_per_year;

        if ($limit === null) {
            return; // unlimited
        }

        $start = Carbon::parse($start)->startOfDay();
        $end   = Carbon::parse($end)->startOfDay();

        foreach (range($start->year, $end->year) as $year) {
            $requested = $this->daysInYear($start, $end, $year);
            $used      = $this->usedDays($userId, $year, $ignoreId)[$type->id] ?? 0;

            if ($used + $requested > $limit) {
                $left = max(0, $limit - $used);

                throw ValidationException::withMessages([
                    'leave_type_id' => "Not enough {$type->name} balance for {$year}: {$left} day(s) left, this request needs {$requested}.",
                ]);
            }
        }
    }

    /**
     * Balances for every leave type in a given year (used by GET /leave-balances).
     */
    public function balances(int $userId, int $year, ?int $ignoreId = null): array
    {
        $used = $this->usedDays($userId, $year, $ignoreId);

        return Leave_types::orderBy('name')->get()->map(function (Leave_types $type) use ($used) {
            $usedDays = $used[$type->id] ?? 0;

            return [
                'leave_type_id' => $type->id,
                'name'          => $type->name,
                'allowed'       => $type->max_days_per_year,
                'used'          => $usedDays,
                'remaining'     => $type->max_days_per_year === null
                    ? null
                    : max(0, $type->max_days_per_year - $usedDays),
                'min_gap_days'  => $type->min_gap_days,
            ];
        })->all();
    }

    // ---------------------------------------------------------------------
    // internals
    // ---------------------------------------------------------------------

    private function assertNoConflict(int $userId, Leave_types $type, Carbon $start, Carbon $end, ?int $ignoreId): void
    {
        $others = Leave_requests::where('user_id', $userId)
            ->whereIn('status', self::BLOCKING_STATUSES)
            ->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId));

        // 1. real overlap, whatever the gap setting is
        $overlap = (clone $others)
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->first(['start_date', 'end_date']);

        if ($overlap) {
            throw ValidationException::withMessages([
                'start_date' => 'You already have leave on ' . $this->describe($overlap) . '.',
            ]);
        }

        // 2. gap: widen the new range by the gap on both sides and look for neighbours.
        //    gap = 7 means at least 7 free days between the two leaves.
        $gap = (int) $type->min_gap_days;

        if ($gap > 0) {
            $tooClose = (clone $others)
                ->whereDate('start_date', '<=', $end->copy()->addDays($gap)->toDateString())
                ->whereDate('end_date', '>=', $start->copy()->subDays($gap)->toDateString())
                ->first(['start_date', 'end_date']);

            if ($tooClose) {
                throw ValidationException::withMessages([
                    'start_date' => "{$type->name} needs at least {$gap} day(s) between leave requests. "
                        . 'Your other leave is on ' . $this->describe($tooClose) . '.',
                ]);
            }
        }
    }

    /**
     * Days already used per leave type in $year.
     * Returns [leave_type_id => days]. Leave that crosses into/out of the year
     * only counts the days that fall inside $year.
     */
    private function usedDays(int $userId, int $year, ?int $ignoreId = null): array
    {
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd   = Carbon::create($year, 12, 31)->startOfDay();

        return Leave_requests::where('user_id', $userId)
            ->whereIn('status', self::BALANCE_STATUSES)
            ->whereDate('start_date', '<=', $yearEnd->toDateString())
            ->whereDate('end_date', '>=', $yearStart->toDateString())
            ->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId))
            ->get(['leave_type_id', 'start_date', 'end_date'])
            ->groupBy('leave_type_id')
            ->map(fn($rows) => $rows->sum(
                fn($r) => $this->daysInYear(Carbon::parse($r->start_date), Carbon::parse($r->end_date), $year)
            ))
            ->all();
    }

    /**
     * Working days (Mon-Fri) of [start, end] that fall inside $year.
     * The React dialog counts the same way, keep the two in sync.
     */
    public function daysInYear(Carbon $start, Carbon $end, int $year): int
    {
        $from = $start->copy()->max(Carbon::create($year, 1, 1)->startOfDay());
        $to   = $end->copy()->min(Carbon::create($year, 12, 31)->startOfDay());

        if ($from->gt($to)) {
            return 0;
        }

        // weekdays only (Mon-Fri), same as the original LeaveBalance::workingDays()
        return collect(CarbonPeriod::create($from, $to))
            ->filter(fn($d) => $d->isWeekday())
            ->count();
    }

    private function describe(Leave_requests $leave): string
    {
        $s = Carbon::parse($leave->start_date);
        $e = Carbon::parse($leave->end_date);

        return $s->isSameDay($e)
            ? $s->format('M j, Y')
            : $s->format('M j, Y') . ' to ' . $e->format('M j, Y');
    }
}
