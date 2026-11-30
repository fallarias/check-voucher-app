<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     *
     * The list of Active Employee accounts is sent in every environment (name, role, email and the
     * saved password copy). Admin accounts are never in the list, and the password_card column of an
     * Admin is never read.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'demoAccounts' => $this->demoAccounts(),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $isAdmin = strtolower((string) $request->user()->role) === 'admin';

        return redirect()->route(
            $isAdmin ? 'display.admin_voucher_logs' : 'display.employee_homepage'
        );
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Active Employee accounts for the card. Only name, role, email and the saved password copy
     * leave the server (each row is built by hand, so nothing else can slip in).
     * password is null for an account that has no saved copy yet: its card fills the email only.
     *
     * @return array<int, array{name: string, role: ?string, email: string, password: ?string}>
     */
    private function demoAccounts(): array
    {
        return User::query()
            ->where('status', 'Active') // same value LoginRequest signs in with
            ->where('role', 'Employee')
            ->orderBy('name')
            ->get(['name', 'role', 'email', 'password_card'])
            ->map(fn (User $user) => [
                'name'     => (string) $user->name,
                'role'     => filled($user->role) ? (string) $user->role : null,
                'email'    => (string) $user->email,
                'password' => $this->cardPassword($user),
            ])
            ->values()
            ->all();
    }

    /**
     * The decrypted password copy of an Employee, or null when there is none.
     * A copy that cannot be decrypted (APP_KEY was changed) also counts as none, so the page still opens.
     */
    private function cardPassword(User $user): ?string
    {
        try {
            $plain = $user->password_card; // the 'encrypted' cast decrypts it here
        } catch (DecryptException) {
            return null;
        }

        return filled($plain) ? (string) $plain : null;
    }
}
