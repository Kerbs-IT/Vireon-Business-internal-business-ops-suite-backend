<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the admin check lives in LeaveTypeController
    }

    public function rules(): array
    {
        // apiResource('leave-types') binds the model under the "leave_type" route parameter
        $current = $this->route('leave_type');

        return [
            'name' => [
                'required',
                'string',
                'max:100',
                // ignore soft-deleted rows so a deleted name can be reused
                Rule::unique('leave_types', 'name')
                    ->whereNull('deleted_at')
                    ->ignore($current?->id),
            ],
            'max_days_per_year' => ['nullable', 'integer', 'min:1', 'max:366'], // null = unlimited
            'min_gap_days'      => ['required', 'integer', 'min:0', 'max:365'],
        ];
    }
}
