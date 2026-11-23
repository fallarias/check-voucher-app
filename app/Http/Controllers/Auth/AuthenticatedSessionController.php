<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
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
     * The demo account list and the demo password are sent ONLY when APP_ENV is "local".
     * In any other environment the list is empty and the password is null, so the page
     * shows nothing extra.
     */
    public function create(): Response
    {
        $isLocal = app()->environment('local');

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'demoAccounts' => $isLocal ? $this->demoAccounts() : [],
            'demoPassword' => $isLocal ? $this->demoPassword() : null,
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
     * Active accounts for the demo list. Only name, role and email leave the server
     * (each row is built by hand, so nothing else can slip in).
     *
     * @return array<int, array{name: string, role: ?string, email: string}>
     */
    private function demoAccounts(): array
    {
        return User::query()
            ->where('status', 'Active') // same value LoginRequest signs in with
            ->where('role', 'Employee')
            ->orderBy('name')
            ->get(['name', 'role', 'email'])
            ->map(fn (User $user) => [
                'name'  => (string) $user->name,
                'role'  => filled($user->role) ? (string) $user->role : null,
                'email' => (string) $user->email,
            ])
            ->values()
            ->all();
    }

    /** The demo password from config/demo.php, or null when DEMO_LOGIN_PASSWORD is empty. */
    private function demoPassword(): ?string
    {
        $password = (string) config('demo.login_password');

        return $password !== '' ? $password : null;
    }
}
