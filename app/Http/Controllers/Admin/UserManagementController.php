<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * Manages staff accounts, roles, and active status for Administrators.
 */
class UserManagementController extends Controller
{
    public function index(Request $request): View
    {
        $users = User::query()
            ->orderByDesc('is_active')
            ->orderBy('role')
            ->orderBy('name')
            ->get();

        $activeAdminCount = $users
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->count();

        $activeUserCount = $users->where('is_active', true)->count();

        return view('admin.users', [
            'user' => $request->user(),
            'users' => $users,
            'roles' => UserRole::cases(),
            'activeAdminCount' => $activeAdminCount,
            'activeUserCount' => $activeUserCount,
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $created = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => UserRole::from($validated['role']),
            'password' => Hash::make($validated['password']),
            'is_active' => true,
        ]);

        return redirect()
            ->route('admin.users')
            ->with('status', "Created account for {$created->name} ({$created->role->label()}).");
    }

    public function update(UpdateUserRequest $request, User $targetUser): RedirectResponse
    {
        $validated = $request->validated();
        $nextRole = UserRole::from($validated['role']);
        $actingUser = $request->user();

        if ($actingUser && $targetUser->id === $actingUser->id && $nextRole !== UserRole::Admin) {
            return redirect()
                ->route('admin.users')
                ->with('error', 'You cannot demote your own administrator role.');
        }

        if (
            $targetUser->role === UserRole::Admin &&
            $targetUser->is_active &&
            $nextRole !== UserRole::Admin &&
            ! $this->hasAnotherActiveAdmin($targetUser)
        ) {
            return redirect()
                ->route('admin.users')
                ->with('error', 'At least one active Administrator must remain in the system.');
        }

        $updates = [
            'name' => $validated['name'],
            'role' => $nextRole,
        ];

        if ($request->filled('password')) {
            $updates['password'] = Hash::make((string) $validated['password']);
        }

        $targetUser->update($updates);

        $passwordNote = $request->filled('password') ? ' Password updated.' : '';

        return redirect()
            ->route('admin.users')
            ->with('status', "Updated {$targetUser->name} ({$nextRole->label()}).{$passwordNote}");
    }

    public function toggleActive(Request $request, User $targetUser): RedirectResponse
    {
        $actingUser = $request->user();

        if ($actingUser && $targetUser->id === $actingUser->id) {
            return redirect()
                ->route('admin.users')
                ->with('error', 'You cannot deactivate your own account.');
        }

        if (
            $targetUser->is_active &&
            $targetUser->role === UserRole::Admin &&
            ! $this->hasAnotherActiveAdmin($targetUser)
        ) {
            return redirect()
                ->route('admin.users')
                ->with('error', 'At least one active Administrator must remain in the system.');
        }

        $targetUser->is_active = ! $targetUser->is_active;
        $targetUser->save();

        $actionWord = $targetUser->is_active ? 'Activated' : 'Deactivated';

        return redirect()
            ->route('admin.users')
            ->with('status', "{$actionWord} account for {$targetUser->name}.");
    }

    private function hasAnotherActiveAdmin(User $excluding): bool
    {
        return User::query()
            ->where('role', UserRole::Admin->value)
            ->where('is_active', true)
            ->where('id', '!=', $excluding->id)
            ->exists();
    }
}
