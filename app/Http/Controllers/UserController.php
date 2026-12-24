<?php

namespace App\Http\Controllers;

use App\Core\BusinessRuleException;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** User accounts (administrators only). Accounts are deactivated, never deleted, so the audit trail keeps its names. */
class UserController extends Controller
{
    public function index()
    {
        return view('users.index', ['users' => User::orderBy('name')->get()]);
    }

    public function create()
    {
        return view('users.form', ['user' => new User(['name' => '', 'email' => ''])]);
    }

    public function edit(User $user)
    {
        return view('users.form', compact('user'));
    }

    public function store(Request $request)
    {
        return $this->save($request, new User);
    }

    public function update(Request $request, User $user)
    {
        return $this->save($request, $user);
    }

    private function save(Request $request, User $user)
    {
        $new = ! $user->exists;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('users')->ignore($user->id)],   // the audit log shows names
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'role' => ['required', Rule::in([User::ADMIN, User::STAFF])],
            'password' => [$new ? 'required' : 'nullable', 'confirmed', Password::defaults()],
        ]);
        $active = $new || $request->boolean('is_active');

        DB::transaction(function () use ($request, $user, $data, $active, $new) {
            $admins = User::where('role', User::ADMIN)->where('is_active', true)->lockForUpdate()->pluck('id');
            $staysAdmin = $active && $data['role'] === User::ADMIN;
            if (! $new && ! $staysAdmin && $user->is($request->user())) {
                throw new BusinessRuleException('You cannot remove your own administrator access or deactivate your own account.');
            }
            if (! $new && ! $staysAdmin && $admins->all() === [$user->id]) {
                throw new BusinessRuleException('This is the only active administrator. Make someone else an administrator first.');
            }
            $user->fill(['name' => $data['name'], 'email' => mb_strtolower($data['email'])])->forceFill(['role' => $data['role'], 'is_active' => $active]);
            if ($request->filled('password')) {
                // Set by someone else, so it is temporary: the user must choose their own at the next sign-in.
                $user->forceFill(['password' => $data['password'], 'must_change_password' => ! $user->is($request->user())]);
            }
            $user->save();
            if (! $active || $request->filled('password')) {
                DB::table('sessions')->where('user_id', $user->id)->where('id', '<>', $request->session()->getId())->delete();
            }
            Audit::log($new ? 'Create user' : 'Update user', 'User', $user->id,
                "{$user->name}, {$user->email}, {$user->role}, ".($active ? 'active' : 'inactive').(! $new && $request->filled('password') ? ', password reset' : ''));
        });

        return redirect()->route('users.index')->with('success', "User {$user->name} saved.");
    }
}
