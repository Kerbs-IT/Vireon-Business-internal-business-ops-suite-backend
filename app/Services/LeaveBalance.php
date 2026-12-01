<?php

namespace App\Services;

use App\Models\{Leave_requests, User};
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Leave balance summary for the AI assistant.
 * Numbers come from LeaveRuleChecker so the assistant and the request form never disagree.
 */
class LeaveBalance
{
    public function __construct(private LeaveRuleChecker $checker)
    {
    }

     public static function workingDays(Carbon $from, Carbon $to, Carbon $winStart, Carbon $winEnd): int

    {

        $s = $from->copy()->max($winStart);
        $e = $to->copy()->min($winEnd);

        if ($s->gt($e)) return 0;

        return collect(CarbonPeriod::create($s, $e))->filter(fn($d) => $d->isWeekday())->count();
    }
    public function forYear(User $user, Carbon $today): array
    {
        $year      = $today->year;
        $yearStart = $today->copy()->startOfYear();
        $yearEnd   = $today->copy()->endOfYear();

        $requests = Leave_requests::with('leave_type:id,name')
            ->where('user_id', $user->id)
            ->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $yearEnd->toDateString())
            ->whereDate('end_date', '>=', $yearStart->toDateString())
            ->get()
            ->map(function ($l) use ($year) {
                $start = Carbon::parse($l->start_date);
                $end   = Carbon::parse($l->end_date);

                return [
                    'status'        => $l->status,
                    'leave_type_id' => $l->leave_type_id,
                    'leave_type'    => $l->leave_type?->name,
                    'start_date'    => $start->toDateString(),
                    'end_date'      => $end->toDateString(),
                    // only the days that fall inside this year
                    'days'          => $this->checker->daysInYear($start, $end, $year),
                ];
            });

        $approved = $requests->where('status', 'approved');
        $pending  = $requests->where('status', 'pending');

        $pendingByType = $pending
            ->groupBy('leave_type_id')
            ->map(fn ($rows) => $rows->sum('days'));

        $balances = collect($this->checker->balances($user->id, $year))
            ->map(fn ($b) => $b + [
                // pending days are NOT deducted yet, they only count once approved
                'pending_days' => $pendingByType[$b['leave_type_id']] ?? 0,
            ])
            ->all();

        return [
            'year'              => $year,
            'balances'          => $balances,
            'approved_requests' => $approved->map(fn ($r) => collect($r)->except('status'))->values(),
            'pending_requests'  => $pending->map(fn ($r) => collect($r)->except('status'))->values(),
        ];
    }
}