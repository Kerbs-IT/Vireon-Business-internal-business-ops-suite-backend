<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use Illuminate\Support\Facades\Hash;
use Throwable;

class ProfileController extends Controller
{
    public function update(UpdateProfileRequest $request)
    {
        $user = $request->user();

        try {
            $user->update($request->validated());
        } catch (Throwable $e) {
            report($e);
            return response()->json(['message' => 'Failed to update profile. Please try again.'], 500);
        }

        return response()->json([
            'message' => 'Profile updated.',
            'data'    => $user->load('department', 'role'),
        ]);
    }

    public function updatePassword(UpdatePasswordRequest $request)
    {
        try {
            $request->user()->update([
                'password' => Hash::make($request->validated('password')),
            ]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['message' => 'Failed to change password. Please try again.'], 500);
        }

        return response()->json(['message' => 'Password updated.']);
    }
}
