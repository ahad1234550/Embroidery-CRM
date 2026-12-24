<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AccountController extends Controller
{
    public function show(Request $request)
    {
        return view('account', ['user' => $request->user()]);
    }

    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => 'required|current_password',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => [$user->must_change_password ? 'required' : 'nullable', 'confirmed', 'different:current_password', Password::defaults()],
        ], ['current_password.current_password' => 'The current password is not correct.']);

        $user->email = mb_strtolower($data['email']);
        if ($request->filled('password')) {
            // Every other signed-in session of this user ends automatically (AuthenticateSession compares the password hash).
            $user->forceFill(['password' => $data['password'], 'must_change_password' => false]);
        }
        if ($user->isDirty('email')) {
            Audit::log('Change own email', 'User', $user->id, $user->getOriginal('email').' -> '.$user->email);
        }
        $user->save();
        $request->session()->regenerate();

        return redirect()->route('account')->with('success', 'Your account has been saved.');
    }
}
