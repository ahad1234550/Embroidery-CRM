<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function show()
    {
        return view('auth.login', ['noUsers' => ! User::query()->exists()]);
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|string|email|max:255', 'password' => 'required|string|max:255']);
        $email = mb_strtolower($data['email']);
        $who = hash('sha256', $email);
        $from = $this->network((string) $request->ip());
        $limits = ["login:$who|$from" => [5, 300], "login-from:$from" => [20, 300], "login-for:$who" => [50, 900]];

        // Counted before the password is checked, so many attempts at the same moment cannot slip through.
        foreach ($limits as $key => [$max, $seconds]) {
            if (RateLimiter::hit($key, $seconds) > $max) {
                Log::warning('Sign-in blocked after too many attempts', ['ip' => $request->ip()]);
                throw ValidationException::withMessages(['email' => 'Too many failed attempts. Try again in '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' minute(s).']);
            }
        }
        // An unknown address costs the same time and gives the same message as a wrong password.
        $user = User::where('email', $email)->first();
        $unknown = Cache::rememberForever('login-unknown-'.config('hashing.bcrypt.rounds'), fn () => Hash::make(Str::random(40)));
        if (! Hash::check($data['password'], $user->password ?? $unknown) || ! $user?->is_active) {
            Log::notice('Failed sign-in', ['ip' => $request->ip()]);
            throw ValidationException::withMessages(['email' => 'The email address or password is not correct.']);
        }
        RateLimiter::clear("login:$who|$from");
        RateLimiter::decrement("login-from:$from", 300);
        RateLimiter::decrement("login-for:$who", 900);
        Auth::login($user);
        $request->session()->regenerate();
        $user->timestamps = false;
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();

        return redirect()->intended(route('dashboard'));
    }

    /** The visitor's address; for IPv6 the /64 network, because one computer can use all addresses in it. */
    private function network(string $ip): string
    {
        $packed = @inet_pton($ip);

        return $packed !== false && strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) : $ip;
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'You have signed out.');
    }
}
