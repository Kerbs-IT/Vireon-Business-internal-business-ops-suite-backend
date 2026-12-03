<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $rules = [
            'first_name'  => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name'   => ['required', 'string', 'max:255'],
            'email'       => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->user()->id)],
        ];

        // Only admins may change their own work details.
        // role_id and status are left out so an admin can't lock themselves out.
        if ($this->user()->role_id === 1) {
            $rules += [
                'department_id' => ['nullable', 'integer', 'exists:departments,id'],
                'position'      => ['required', 'string', 'max:255'],
                'date_hired'    => ['required', 'date', 'before_or_equal:today'],
            ];
        }

        return $rules;
    }
}
