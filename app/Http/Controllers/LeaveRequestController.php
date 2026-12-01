<?php

namespace App\Http\Controllers;

use App\Http\Requests\LeaveRequest;

use App\Models\Leave_requests;
use App\Models\Leave_types;
use App\Services\LeaveRuleChecker;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\now;

class LeaveRequestController extends Controller
{
    public function __construct(private LeaveRuleChecker $checker) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $status = in_array($request->query('status'), ['pending', 'approved', 'rejected'], true)
                ? $request->query('status')
                : null; // "all" or junk -> no filter

            $perPage = min((int) $request->input('per_page', 10), 100);

            $myLeaveRequest = Leave_requests::with('leave_type')
                ->where('user_id', Auth::user()->id)
                ->when($status, fn($q, $v) => $q->where('status', $v))
                ->orderByDesc('created_at')
                ->orderByDesc('id') // tiebreaker so pages stay stable
                ->paginate($perPage);

            return response()->json($myLeaveRequest, 200);
        } catch (\Throwable $e) {
            Log::error('my leave requests failed: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to load leave requests.'], 500);
        }
    }

    public function teamLeaveRequest(Request $request)
    {
        try {
            $user = Auth::user();
            if ($user->role_id != 1 && $user->role_id != 2) {
                return response()->json(['message' => 'You are not authorized to view team leave request.'], 403);
            }

            $perPage = min((int) $request->input('per_page', 10), 100);

            $teamLeaveRequest = Leave_requests::with('user.department', 'leave_type')
                ->where('status', 'pending')
                ->when($user->role_id == 2, function ($query) use ($user) {
                    $query->whereHas('user', function ($q) use ($user) {
                        $q->where('department_id', $user->department_id);
                    });
                })
                ->where('user_id', '!=', $user->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate($perPage);

            return response()->json($teamLeaveRequest, 200);
        } catch (\Throwable $e) {
            Log::error('team leave requests failed: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to load team leave requests.'], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(LeaveRequest $request)
    {
        $data = $request->validated();
        $type = Leave_types::findOrFail($data['leave_type_id']);

        // Runs BEFORE the try block on purpose: the ValidationException must reach Laravel
        // so it becomes a 422 with an `errors` payload, not the generic 500 below.
        $this->checker->validate(
            $request->user()->id,
            $type,
            $data['start_date'],
            $data['end_date'],
        );

        try {
            Leave_requests::create([
                ...$data,
                'user_id' => $request->user()->id,
                'status'  => 'pending',
            ]);

            return response()->json(['message' => 'Leave request submitted successfully.'], 201);
        } catch (\Throwable $e) {
            Log::error('leave store failed: ' . $e->getMessage());
            return response()->json(['message' => 'Something went wrong.'], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Leave_requests $leave_requests)
    {
        return response()->json(['message' => 'Leave Requests created (stub)']);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(LeaveRequest $request, Leave_requests $leaveRequest)
    {
        // only the owner can edit
        if ((int) $leaveRequest->user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Not authorized.'], 403);
        }

        try {
            return DB::transaction(function () use ($request, $leaveRequest) {
                // re-read with a lock so an approval can't slip in between the check and the update
                $leave = Leave_requests::lockForUpdate()->findOrFail($leaveRequest->id);

                if ($leave->status !== 'pending') {
                    return response()->json([
                        'message' => 'This request was already reviewed and can no longer be edited.',
                    ], 409);
                }

                $data = $request->validated();
                $type = Leave_types::findOrFail($data['leave_type_id']);

                // ignore this request itself, otherwise it conflicts with its own old dates
                $this->checker->validate(
                    $leave->user_id,
                    $type,
                    $data['start_date'],
                    $data['end_date'],
                    $leave->id,
                );

                $leave->update($data);

                return response()->json([
                    'message'      => 'Leave request updated.',
                    'leaveRequest' => $leave->fresh('leave_type'),
                ], 200);
            });
        } catch (ValidationException $e) {
            // must come before Throwable, otherwise rule errors turn into a 500
            throw $e;
        } catch (\Throwable $e) {
            Log::error('leave update failed: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to update the leave request.'], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Leave_requests $leave_requests)
    {
        return response()->json(['message' => 'Leave Requests created (stub)']);
    }

    /**
     * GET /leave-balances?year=2026&exclude=12
     * Per-type allowance, used and remaining days for the logged-in user.
     */
    public function balances(Request $request)
    {
        $request->validate([
            'year'    => 'nullable|integer|min:2000|max:2100',
            'exclude' => 'nullable|integer',
        ]);

        $year = (int) ($request->query('year') ?: now()->year);

        return response()->json(
            $this->checker->balances($request->user()->id, $year, $request->query('exclude') ? (int) $request->query('exclude') : null)
        );
    }

    /**
     * GET /leave-requests/booked?exclude=12
     * The user's pending/approved date ranges, so the form can grey those dates out.
     */
    public function booked(Request $request)
    {
        $booked = Leave_requests::where('user_id', $request->user()->id)
            ->whereIn('status', LeaveRuleChecker::BLOCKING_STATUSES)
            ->when($request->query('exclude'), fn($q, $id) => $q->where('id', '!=', $id))
            ->get(['id', 'start_date', 'end_date', 'status']);

        return response()->json($booked);
    }

    public function approve(Request $request, Leave_requests $leave_requests)
    {
        return $this->review($request, $leave_requests, 'approved');
    }

    public function reject(Request $request, Leave_requests $leave_requests)
    {
        return $this->review($request, $leave_requests, 'rejected');
    }

    // helper to review the request
    private function review(Request $request, Leave_requests $leave_requests, string $status)
    {
        // first check the user logged in
        $user = Auth::user();

        if ($user->role_id === 3) {
            return response()->json(['message' => 'You are not authorized to review leave requests.'], 403);
        }

        if ($user->role_id == 2 && $user->department_id != $leave_requests->user->department_id) {
            return response()->json(['message' => 'This leave request is not under your department.'], 403);
        }

        if ($leave_requests->status != 'pending') {
            return response()->json(['message' => 'This leave request has already been reviewed.'], 422);
        }

        try {
            return DB::transaction(function () use ($request, $leave_requests, $status, $user) {
                // Lock the employee's row so two approvals for the same person
                // can't both pass the balance check at the same time.
                DB::table('users')->where('id', $leave_requests->user_id)->lockForUpdate()->first();

                $leave = Leave_requests::lockForUpdate()->findOrFail($leave_requests->id);

                if ($leave->status !== 'pending') {
                    return response()->json(['message' => 'This leave request has already been reviewed.'], 422);
                }

                // Only approved leave uses up the balance, so re-check it at approval time.
                // Rejecting never needs a balance check.
                if ($status === 'approved') {
                    $type = Leave_types::withTrashed()->findOrFail($leave->leave_type_id);

                    $this->checker->assertBalance(
                        $leave->user_id,
                        $type,
                        $leave->start_date,
                        $leave->end_date,
                        $leave->id,
                    );
                }

                $leave->update([
                    'status'        => $status,
                    'approved_by'   => $user->id,
                    'approved_date' => now(),
                    'comments'      => $request->comment,
                ]);

                return response()->json(['message' => "Leave request {$status} successfully."]);
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('leave review failed: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to review the leave request.'], 500);
        }
    }

    

    public function calendar(Request $request)
    {
        $user = $request->user();

        if ($user->role_id == 3) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $request->validate([
            'start' => 'required|date',
            'end'   => 'required|date|after_or_equal:start',
        ]);

        $leaves = Leave_requests::with('user:id,first_name,last_name,department_id', 'leave_type:id,name')
            ->where('status', 'approved')
            // overlap: starts before the range ends AND ends after the range starts
            ->where('start_date', '<=', $request->end)
            ->where('end_date', '>=', $request->start)
            ->when($user->role_id == 2, function ($query) use ($user) {
                $query->whereHas('user', fn($q) => $q->where('department_id', $user->department_id));
            })
            ->get();

        return response()->json($leaves);
    }
}
