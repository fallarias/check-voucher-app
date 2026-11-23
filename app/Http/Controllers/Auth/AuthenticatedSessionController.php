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
     * The list of Active accounts is sent in every environment (name, role and email only).
     * demoPassword stays null unless config/demo.php and DEMO_LOGIN_PASSWORD exist.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'demoAccounts' => $this->demoAccounts(),
            'demoPassword' => $this->demoPassword(),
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
