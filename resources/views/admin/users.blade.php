@extends('admin.layout')

@section('title', 'User & Role Management — FindMonarchs')

@section('content')
    @php
        $createHasErrors = $errors->any() && old('_form_mode') === 'create';
        $editHasErrors = $errors->any() && old('_form_mode') === 'edit' && old('_edit_user_id');
        $editingUserId = $editHasErrors ? (int) old('_edit_user_id') : null;
        $editingUser = $editingUserId ? $users->firstWhere('id', $editingUserId) : null;
    @endphp

    <div class="space-y-6">
        {{-- Success & Error Alerts --}}
        @if (session('status'))
            <div class="flex items-center justify-between gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-5 py-3.5 text-sm font-semibold text-emerald-900 shadow-2xs" role="status">
                <span>{{ session('status') }}</span>
            </div>
        @endif

        @if (session('error'))
            <div class="flex items-center justify-between gap-3 rounded-2xl border border-rose-200 bg-rose-50 px-5 py-3.5 text-sm font-semibold text-rose-900 shadow-2xs" role="alert">
                <span>{{ session('error') }}</span>
            </div>
        @endif

        @if ($errors->any())
            <div class="rounded-2xl border border-rose-200 bg-rose-50 px-5 py-3.5 text-sm text-rose-900 shadow-2xs" role="alert">
                <div class="font-bold">Please fix the following before saving:</div>
                <ul class="mt-1 list-disc space-y-0.5 pl-5 text-xs font-medium">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Header & Summary Metrics --}}
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">User &amp; Role Management</h1>
                    <p class="mt-1 text-sm text-slate-600">
                        Manage Administrator and Map Editor staff accounts, roles, password resets, and account status.
                    </p>
                </div>
                <button
                    type="button"
                    id="open-create-user-modal"
                    class="inline-flex cursor-pointer items-center gap-2 rounded-xl bg-brand-700 px-4 py-2.5 text-xs font-semibold text-white shadow-xs transition hover:bg-brand-800"
                >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m7-7H5" />
                    </svg>
                    <span>Add User</span>
                </button>
            </div>

            <div class="mt-6 grid gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-brand-200 bg-brand-50/70 p-4">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-brand-700">Total Staff Accounts</div>
                    <div class="mt-1 text-2xl font-bold text-brand-900">{{ $users->count() }}</div>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Active Administrators</div>
                    <div class="mt-1 text-2xl font-bold text-brand-900">{{ $activeAdminCount }}</div>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Active Accounts</div>
                    <div class="mt-1 text-2xl font-bold text-emerald-700">{{ $activeUserCount }}</div>
                </div>
            </div>
        </div>

        {{-- Users Directory Table --}}
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-base font-bold text-slate-900">Staff Directory ({{ $users->count() }})</h2>
                    <p class="mt-0.5 text-xs text-slate-500">
                        Deactivated accounts cannot sign in while keeping audit attribution intact. At least one active Administrator is always required.
                    </p>
                </div>
            </div>

            @if ($users->isEmpty())
                <div class="mt-4 rounded-xl border border-dashed border-slate-200 bg-slate-50 p-6 text-center text-xs text-slate-600">
                    No staff accounts found.
                </div>
            @else
                <div class="mt-4 overflow-x-auto rounded-xl border border-slate-200">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                        <thead class="bg-brand-50 text-[11px] uppercase text-brand-800">
                            <tr>
                                <th class="px-4 py-3 font-semibold">Name</th>
                                <th class="px-4 py-3 font-semibold">Email</th>
                                <th class="px-4 py-3 font-semibold">Role</th>
                                <th class="px-4 py-3 font-semibold">Status</th>
                                <th class="px-4 py-3 font-semibold">Last Login</th>
                                <th class="px-4 py-3 text-right font-semibold">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white">
                            @foreach ($users as $account)
                                @php
                                    $isSelf = $account->id === $user->id;
                                    $isLastActiveAdmin = $account->isAdmin() && $account->is_active && $activeAdminCount <= 1;
                                    $cannotDeactivate = $isSelf || $isLastActiveAdmin;
                                    $deactivateReason = $isSelf
                                        ? 'You cannot deactivate your own account.'
                                        : ($isLastActiveAdmin ? 'At least one active Administrator is required.' : '');
                                @endphp
                                <tr class="even:bg-brand-50/35 hover:bg-brand-50/60">
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2 font-semibold text-slate-900">
                                            <span>{{ $account->name }}</span>
                                            @if ($isSelf)
                                                <span class="rounded-full bg-brand-100 px-2 py-0.5 text-[10px] font-bold text-brand-800">
                                                    You
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-slate-700">
                                        {{ $account->email }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-block rounded-full px-2.5 py-0.5 text-[11px] font-bold {{ $account->isAdmin() ? 'bg-[#EDE9FE] text-[#5B21B6]' : 'bg-sky-100 text-sky-900' }}">
                                            {{ $account->role->label() }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        @if ($account->is_active)
                                            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-900">
                                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-600"></span>
                                                Active
                                            </span>
                                        @else
                                            <span class="inline-flex items-center gap-1 rounded-full bg-slate-200 px-2.5 py-0.5 text-[11px] font-bold text-slate-700">
                                                <span class="h-1.5 w-1.5 rounded-full bg-slate-500"></span>
                                                Inactive
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-slate-600">
                                        @if ($account->last_login_at)
                                            {{ $account->last_login_at->format('M d, Y · g:i A') }}
                                        @else
                                            <span class="text-slate-400">Never</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-2">
                                            <button
                                                type="button"
                                                data-edit-user="true"
                                                data-update-url="{{ route('admin.users.update', $account) }}"
                                                data-user-id="{{ $account->id }}"
                                                data-user-name="{{ $account->name }}"
                                                data-user-email="{{ $account->email }}"
                                                data-user-role="{{ $account->role->value }}"
                                                data-is-self="{{ $isSelf ? '1' : '0' }}"
                                                data-is-last-admin="{{ $isLastActiveAdmin ? '1' : '0' }}"
                                                class="cursor-pointer rounded-lg border border-brand-200 bg-brand-50 px-3 py-1.5 text-xs font-semibold text-brand-800 transition hover:bg-brand-100"
                                            >
                                                Edit
                                            </button>

                                            <form method="POST" action="{{ route('admin.users.toggle-active', $account) }}" class="inline">
                                                @csrf
                                                @method('PATCH')
                                                <button
                                                    type="submit"
                                                    @if ($cannotDeactivate && $account->is_active)
                                                        disabled
                                                        title="{{ $deactivateReason }}"
                                                    @endif
                                                    class="rounded-lg px-3 py-1.5 text-xs font-semibold transition {{ $account->is_active
                                                        ? ($cannotDeactivate
                                                            ? 'cursor-not-allowed border border-slate-200 bg-slate-100 text-slate-400'
                                                            : 'cursor-pointer border border-rose-200 bg-rose-50 text-rose-800 hover:bg-rose-100')
                                                        : 'cursor-pointer border border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100' }}"
                                                >
                                                    {{ $account->is_active ? 'Deactivate' : 'Activate' }}
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    {{-- Add User Modal --}}
    <div
        id="create-user-modal"
        class="{{ $createHasErrors ? 'flex' : 'hidden' }} fixed inset-0 z-50 items-center justify-center bg-brand-900/60 p-4 backdrop-blur-xs"
        role="dialog"
        aria-modal="true"
        aria-labelledby="create-user-title"
    >
        <div class="w-full max-w-lg overflow-hidden rounded-2xl border border-brand-200 bg-white shadow-2xl">
            <div class="flex items-center justify-between bg-gradient-to-r from-brand-900 via-brand-800 to-brand-700 px-6 py-4 text-white">
                <div>
                    <h2 id="create-user-title" class="text-base font-bold">Add Staff Account</h2>
                    <p class="text-xs text-brand-100">Create a new Administrator or Map Editor user.</p>
                </div>
                <button
                    type="button"
                    data-close-modal="create-user-modal"
                    aria-label="Close Add User dialog"
                    class="flex h-8 w-8 cursor-pointer items-center justify-center rounded-lg bg-white/15 text-sm font-bold text-white transition hover:bg-white/25"
                >
                    ✕
                </button>
            </div>

            <form method="POST" action="{{ route('admin.users.store') }}" class="space-y-4 p-6">
                @csrf
                <input type="hidden" name="_form_mode" value="create">

                <div>
                    <label for="create-name" class="block text-xs font-semibold text-slate-700">Full Name</label>
                    <input
                        id="create-name"
                        name="name"
                        type="text"
                        required
                        value="{{ old('_form_mode') === 'create' ? old('name') : '' }}"
                        placeholder="e.g. Maria Santos"
                        class="mt-1 w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                    >
                </div>

                <div>
                    <label for="create-email" class="block text-xs font-semibold text-slate-700">Email Address</label>
                    <input
                        id="create-email"
                        name="email"
                        type="email"
                        required
                        value="{{ old('_form_mode') === 'create' ? old('email') : '' }}"
                        placeholder="name@school.edu"
                        class="mt-1 w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                    >
                </div>

                <div>
                    <label for="create-role" class="block text-xs font-semibold text-slate-700">Role</label>
                    <select
                        id="create-role"
                        name="role"
                        required
                        class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                    >
                        @foreach ($roles as $roleOption)
                            <option
                                value="{{ $roleOption->value }}"
                                @selected((old('_form_mode') === 'create' ? old('role') : \App\Enums\UserRole::MapEditor->value) === $roleOption->value)
                            >
                                {{ $roleOption->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="create-password" class="block text-xs font-semibold text-slate-700">Password</label>
                        <input
                            id="create-password"
                            name="password"
                            type="password"
                            required
                            minlength="8"
                            placeholder="Min. 8 characters"
                            class="mt-1 w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                        >
                    </div>
                    <div>
                        <label for="create-password-confirmation" class="block text-xs font-semibold text-slate-700">Confirm Password</label>
                        <input
                            id="create-password-confirmation"
                            name="password_confirmation"
                            type="password"
                            required
                            minlength="8"
                            placeholder="Re-enter password"
                            class="mt-1 w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                        >
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2.5 border-t border-slate-100 pt-4">
                    <button
                        type="button"
                        data-close-modal="create-user-modal"
                        class="cursor-pointer rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        class="cursor-pointer rounded-xl bg-brand-700 px-4 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-brand-800"
                    >
                        Create User
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- Edit User Modal --}}
    <div
        id="edit-user-modal"
        class="{{ $editHasErrors ? 'flex' : 'hidden' }} fixed inset-0 z-50 items-center justify-center bg-brand-900/60 p-4 backdrop-blur-xs"
        role="dialog"
        aria-modal="true"
        aria-labelledby="edit-user-title"
    >
        <div class="w-full max-w-lg overflow-hidden rounded-2xl border border-brand-200 bg-white shadow-2xl">
            <div class="flex items-center justify-between bg-gradient-to-r from-brand-900 via-brand-800 to-brand-700 px-6 py-4 text-white">
                <div>
                    <h2 id="edit-user-title" class="text-base font-bold">Edit Staff Account</h2>
                    <p id="edit-user-email-label" class="text-xs text-brand-100">
                        {{ $editingUser?->email ?? '' }}
                    </p>
                </div>
                <button
                    type="button"
                    data-close-modal="edit-user-modal"
                    aria-label="Close Edit User dialog"
                    class="flex h-8 w-8 cursor-pointer items-center justify-center rounded-lg bg-white/15 text-sm font-bold text-white transition hover:bg-white/25"
                >
                    ✕
                </button>
            </div>

            <form
                id="edit-user-form"
                method="POST"
                action="{{ $editingUser ? route('admin.users.update', $editingUser) : '#' }}"
                class="space-y-4 p-6"
            >
                @csrf
                @method('PATCH')
                <input type="hidden" name="_form_mode" value="edit">
                <input type="hidden" id="edit-user-id-input" name="_edit_user_id" value="{{ $editingUserId ?? '' }}">

                <div>
                    <label for="edit-name" class="block text-xs font-semibold text-slate-700">Full Name</label>
                    <input
                        id="edit-name"
                        name="name"
                        type="text"
                        required
                        value="{{ $editHasErrors ? old('name') : ($editingUser?->name ?? '') }}"
                        class="mt-1 w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                    >
                </div>

                <div>
                    <label for="edit-role" class="block text-xs font-semibold text-slate-700">Role</label>
                    <select
                        id="edit-role"
                        name="role"
                        required
                        class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                    >
                        @foreach ($roles as $roleOption)
                            <option
                                value="{{ $roleOption->value }}"
                                @selected(($editHasErrors ? old('role') : $editingUser?->role->value) === $roleOption->value)
                            >
                                {{ $roleOption->label() }}
                            </option>
                        @endforeach
                    </select>
                    <p id="edit-role-guard-note" class="mt-1 hidden text-[11px] font-medium text-amber-800"></p>
                </div>

                <div class="rounded-xl border border-brand-100 bg-brand-50/50 p-4">
                    <div class="text-xs font-bold text-brand-900">Optional Password Reset</div>
                    <p class="mt-0.5 text-[11px] text-slate-600">Leave blank to keep the user's current password.</p>
                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="edit-password" class="block text-xs font-semibold text-slate-700">New Password</label>
                            <input
                                id="edit-password"
                                name="password"
                                type="password"
                                minlength="8"
                                placeholder="Min. 8 characters"
                                class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                            >
                        </div>
                        <div>
                            <label for="edit-password-confirmation" class="block text-xs font-semibold text-slate-700">Confirm Password</label>
                            <input
                                id="edit-password-confirmation"
                                name="password_confirmation"
                                type="password"
                                minlength="8"
                                placeholder="Re-enter password"
                                class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-sm text-slate-900 focus:border-brand-600 focus:ring-2 focus:ring-brand-200 focus:outline-none"
                            >
                        </div>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2.5 border-t border-slate-100 pt-4">
                    <button
                        type="button"
                        data-close-modal="edit-user-modal"
                        class="cursor-pointer rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        class="cursor-pointer rounded-xl bg-brand-700 px-4 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-brand-800"
                    >
                        Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        (function () {
            const createModal = document.getElementById('create-user-modal');
            const editModal = document.getElementById('edit-user-modal');
            const openCreateBtn = document.getElementById('open-create-user-modal');
            const editForm = document.getElementById('edit-user-form');
            const editIdInput = document.getElementById('edit-user-id-input');
            const editEmailLabel = document.getElementById('edit-user-email-label');
            const editNameInput = document.getElementById('edit-name');
            const editRoleSelect = document.getElementById('edit-role');
            const editRoleNote = document.getElementById('edit-role-guard-note');
            const editPassInput = document.getElementById('edit-password');
            const editPassConfirmInput = document.getElementById('edit-password-confirmation');

            function showModal(modal) {
                if (!modal) return;
                modal.classList.remove('hidden');
                modal.classList.add('flex');
            }

            function hideModal(modal) {
                if (!modal) return;
                modal.classList.add('hidden');
                modal.classList.remove('flex');
            }

            if (openCreateBtn) {
                openCreateBtn.addEventListener('click', () => showModal(createModal));
            }

            document.querySelectorAll('[data-close-modal]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    hideModal(document.getElementById(btn.getAttribute('data-close-modal')));
                });
            });

            [createModal, editModal].forEach((modal) => {
                if (!modal) return;
                modal.addEventListener('click', (event) => {
                    if (event.target === modal) {
                        hideModal(modal);
                    }
                });
            });

            document.querySelectorAll('[data-edit-user]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const ds = btn.dataset;
                    if (editForm) editForm.action = ds.updateUrl || '#';
                    if (editIdInput) editIdInput.value = ds.userId || '';
                    if (editEmailLabel) editEmailLabel.textContent = ds.userEmail || '';
                    if (editNameInput) editNameInput.value = ds.userName || '';
                    if (editRoleSelect) editRoleSelect.value = ds.userRole || 'map_editor';
                    if (editPassInput) editPassInput.value = '';
                    if (editPassConfirmInput) editPassConfirmInput.value = '';

                    const isSelf = ds.isSelf === '1';
                    const isLastAdmin = ds.isLastAdmin === '1';
                    if (editRoleNote) {
                        if (isSelf) {
                            editRoleNote.textContent = 'You cannot demote your own administrator role.';
                            editRoleNote.classList.remove('hidden');
                        } else if (isLastAdmin) {
                            editRoleNote.textContent = 'This is the only active Administrator account and cannot be demoted.';
                            editRoleNote.classList.remove('hidden');
                        } else {
                            editRoleNote.textContent = '';
                            editRoleNote.classList.add('hidden');
                        }
                    }

                    showModal(editModal);
                });
            });
        })();
    </script>
@endsection
