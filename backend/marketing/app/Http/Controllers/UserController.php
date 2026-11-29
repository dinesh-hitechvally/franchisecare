<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\TwoFactorMethod;
use App\Models\User;
use App\Services\TwoFactor\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The people of the signed-in user's company, and what each may do (see App\Enums\Role). Only admins and the owner reach this controller (route middleware).
 * A user created here always joins the creator's company: the company is never taken from the request.
 *
 * The rules that keep a company from locking itself out or being taken over:
 *  - only the owner can make someone an owner, or change or remove an owner;
 *  - nobody changes their own role;
 *  - a company always has an owner.
 */
class UserController extends Controller
{
    public function index(Request $request)
    {
        $secured = TwoFactorMethod::confirmed()->pluck('user_id')->flip(); // who has a second step set up

        return User::where('company_id', $request->user()->company_id)->orderBy('id')->get(['id', 'name', 'email', 'role', 'created_at'])
            ->each(fn ($u) => $u->setAttribute('two_factor', $secured->has($u->id)));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', Rule::unique('users')->whereNull('deleted_at')],
            'password' => 'required|string|min:8',
            'role' => ['nullable', Rule::enum(Role::class)],
        ]);
        $role = Role::tryFrom($data['role'] ?? '') ?? Role::Editor; // a new person starts able to work, not to administer
        $this->mayGive($request, $role);

        $user = User::create(['role' => $role] + $data + ['company_id' => $request->user()->company_id]);

        return response($user->only('id', 'name', 'email', 'role'), 201);
    }

    public function update(Request $request, User $user)
    {
        $this->sameCompany($request, $user);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', Rule::unique('users')->whereNull('deleted_at')->ignore($user->id)],
            'password' => 'nullable|string|min:8',
            'role' => ['nullable', Rule::enum(Role::class)],
        ]);
        abort_if($user->role === Role::Owner && ! $request->user()->hasRole(Role::Owner), 403, 'Only the owner can change the owner.');

        if (isset($data['role']) && $data['role'] !== $user->role->value) {
            abort_if($user->id === $request->user()->id, 422, 'You cannot change your own role.');
            $this->mayGive($request, Role::from($data['role']));
            abort_if($user->role === Role::Owner && $this->owners($user) < 2, 422, 'A company needs an owner: make someone else the owner first.');
            $user->role = Role::from($data['role']);
        }

        $user->fill(collect($data)->except(['password', 'role'])->all());
        if (filled($data['password'] ?? null)) {
            $user->password = $data['password'];
            $user->tokens()->delete(); // a changed password signs that person out everywhere
            TwoFactor::forgetDevices($user);
        }
        $user->save();

        return $user->only('id', 'name', 'email', 'role');
    }

    public function destroy(Request $request, User $user)
    {
        $this->sameCompany($request, $user);
        abort_if($user->id === $request->user()->id, 422, 'You cannot delete your own account.');
        abort_if($user->role === Role::Owner && ! $request->user()->hasRole(Role::Owner), 403, 'Only the owner can remove the owner.');
        abort_if($user->role === Role::Owner && $this->owners($user) < 2, 422, 'A company needs an owner: make someone else the owner first.');

        $user->tokens()->delete();
        $user->delete();

        return response()->noContent();
    }

    /** Someone from another company is simply "not found". */
    protected function sameCompany(Request $request, User $user): void
    {
        abort_unless($user->company_id === $request->user()->company_id, 404);
    }

    /** An admin can give any role below the owner's; only the owner can give the owner role. */
    protected function mayGive(Request $request, Role $role): void
    {
        abort_if($role === Role::Owner && ! $request->user()->hasRole(Role::Owner), 403, 'Only the owner can make someone an owner.');
    }

    /** How many owners the user's company has. */
    protected function owners(User $user): int
    {
        return User::where('company_id', $user->company_id)->where('role', Role::Owner)->count();
    }
}
