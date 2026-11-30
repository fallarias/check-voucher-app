<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();

        $user->forceFill([
            // login only ever uses this hashed password
            'password' => Hash::make($validated['password']),
            // encrypted copy for the login page card: Employees only, an Admin keeps it empty
            'password_card' => $user->isEmployee() ? $validated['password'] : null,
        ])->save();

        return back();
    }
}
