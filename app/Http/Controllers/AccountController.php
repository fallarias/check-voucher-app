<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SecurityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    /**
     * Back to the page the request came from (Manage Accounts with its page, search and filter in the URL),
     * so a save never sends the list back to page 1. Falls back to the plain page when there is no referer.
     */
    private function backToList()
    {
        return redirect()->back(fallback: route('display.admin_manage_accounts'));
    }

    /** Add a new account (role: employee, status: Active) */
    public function store(Request $request)
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'name'     => ['required', 'string', 'max:100'],
            'email'    => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
        ], [
            'name.required'    => 'Please enter a name (up to 100 characters).',
            'name.max'         => 'Please enter a name (up to 100 characters).',
            'email.required'   => 'Please enter a valid email address.',
            'email.email'      => 'Please enter a valid email address.',
            'email.max'        => 'Please enter a valid email address.',
            'email.unique'     => 'An account with that email already exists.',
            'password.required' => 'The password must be at least 8 characters.',
            'password.min'     => 'The password must be at least 8 characters.',
        ]);

        DB::transaction(function () use ($data, $request) {
            // forceFill so role and status never need to be mass-assignable
            $user = (new User)->forceFill([
                'name'          => trim($data['name']),
                'email'         => $data['email'],
                // login only ever uses this hashed password
                'password'      => Hash::make($data['password']),
                // encrypted copy for the login page card (this account is always an employee)
                'password_card' => $data['password'],
                'role'          => 'employee',
                'status'        => 'Active',
            ]);
            $user->save();

            // The password itself is never written to the log
            SecurityLogger::record(
                $request->user()->id,
                'account_create',
                null,
                "Created account #{$user->id} ({$user->email}).",
                ['user_id' => $user->id, 'role' => 'employee']
            );
        });

        return $this->backToList()->with('success', 'Account created.');
    }

    public function resetPassword(Request $request, User $user)
    {
        $data = $request->validate([
            'new_password' => ['required', 'string', 'min:8'],
        ], [
            'new_password.required' => 'The new password must be at least 8 characters.',
            'new_password.min'      => 'The new password must be at least 8 characters.',
        ]);

        DB::transaction(function () use ($data, $user, $request) {
            $user->forceFill([
                // login only ever uses this hashed password
                'password'      => Hash::make($data['new_password']),
                // encrypted copy for the login page card: Employees only, an Admin keeps it empty
                'password_card' => $user->isEmployee() ? $data['new_password'] : null,
            ])->save();

            // The password itself is never written to the log
            SecurityLogger::record(
                $request->user()->id,
                'password_reset',
                null,
                "Reset the password of user #{$user->id}.",
                ['user_id' => $user->id]
            );
        });

        return $this->backToList()->with('success', 'Password updated.');
    }

    /** Activate / deactivate */
    public function updateStatus(Request $request, User $user)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['Active', 'Inactive'])],
        ]);

        if ($data['status'] === 'Inactive' && $user->id === $request->user()->id) {
            return back()->withErrors(['status' => "You can't deactivate your own account."]);
        }

        DB::transaction(function () use ($data, $user, $request) {
            $from = $user->status;

            $user->forceFill(['status' => $data['status']])->save();

            SecurityLogger::record(
                $request->user()->id,
                $data['status'] === 'Inactive' ? 'account_inactive' : 'account_active',
                null,
                "Changed the status of user #{$user->id} to {$data['status']}.",
                ['status' => ['from' => $from, 'to' => $data['status']]]
            );
        });

        return $this->backToList()->with('success', 'Account status updated.');
    }
}
