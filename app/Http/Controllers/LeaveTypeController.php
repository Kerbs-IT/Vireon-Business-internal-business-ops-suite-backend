<?php

namespace App\Http\Controllers;

use App\Http\Requests\LeaveTypeRequest;
use App\Models\Leave_types;
use Illuminate\Http\Request;

class LeaveTypeController extends Controller
{
    private const ROLE_ADMIN = 1;

    /**
     * Everyone logged in can read the list (soft-deleted types are hidden automatically).
     */
    public function index()
    {
        return response()->json(Leave_types::orderBy('name')->get());
    }

    public function store(LeaveTypeRequest $request)
    {
        $this->ensureAdmin($request);

        $leaveType = Leave_types::create($request->validated());

        return response()->json([
            'message'   => 'Leave type created.',
            'leaveType' => $leaveType,
        ], 201);
    }

    public function update(LeaveTypeRequest $request, Leave_types $leaveType)
    {
        $this->ensureAdmin($request);

        $leaveType->update($request->validated());

        return response()->json([
            'message'   => 'Leave type updated.',
            'leaveType' => $leaveType->fresh(),
        ]);
    }

    /**
     * Soft delete: old requests keep pointing at the type, so history stays intact.
     */
    public function destroy(Request $request, Leave_types $leaveType)
    {
        $this->ensureAdmin($request);

        $leaveType->delete();

        return response()->json(['message' => 'Leave type deleted.']);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless(
            (int) $request->user()->role_id === self::ROLE_ADMIN,
            403,
            'Only admins can manage leave types.'
        );
    }
}
