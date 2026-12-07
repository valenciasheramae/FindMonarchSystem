@extends('admin.layout')

@section('title', 'Dashboard Shell — FindMonarchs')

@section('content')
    <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <h1 class="text-lg font-semibold text-slate-900">Administrative Dashboard Shell</h1>
        <p class="mt-1 text-sm text-slate-600">
            Signed in as <strong>{{ $user->name }}</strong> ({{ $user->email }}) &mdash; Role: <strong>{{ $user->role->label() }}</strong>.
        </p>
        <p class="mt-2 text-xs text-slate-500">
            Idle session timeout: {{ $idleTimeoutMinutes }} minutes. Phase 2 foundation only (no campus data loaded).
        </p>

        <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2">
            <a href="{{ route('admin.map-workspace') }}" class="block rounded-lg border border-slate-200 p-4 hover:border-emerald-600">
                <h2 class="text-sm font-semibold text-slate-900">Map Editor Workspace</h2>
                <p class="mt-1 text-xs text-slate-600">Accessible to Administrator and Map Editor.</p>
            </a>

            <a href="{{ route('admin.reports') }}" class="block rounded-lg border border-slate-200 p-4 hover:border-emerald-600">
                <h2 class="text-sm font-semibold text-slate-900">Reports &amp; Aggregated Analytics</h2>
                <p class="mt-1 text-xs text-slate-600">Search trends, popular routes, accessible usage, kiosk demand &amp; QR outcomes.</p>
            </a>

            @if ($user->isAdmin())
                <a href="{{ route('admin.users') }}" class="block rounded-lg border border-slate-200 p-4 hover:border-emerald-600">
                    <h2 class="text-sm font-semibold text-slate-900">User &amp; Role Management</h2>
                    <p class="mt-1 text-xs text-slate-600">Administrator-only area.</p>
                </a>

                <a href="{{ route('admin.system') }}" class="block rounded-lg border border-slate-200 p-4 hover:border-emerald-600">
                    <h2 class="text-sm font-semibold text-slate-900">System &amp; Publishing Controls</h2>
                    <p class="mt-1 text-xs text-slate-600">Administrator-only area.</p>
                </a>
            @else
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4">
                    <h2 class="text-sm font-semibold text-amber-950">Draft-Only Map Editing Permissions</h2>
                    <p class="mt-1 text-xs text-amber-900">
                        You can create, clone, edit, validate, and verify draft maps inside the Map Workspace.
                        Publishing versions live is an Administrator-only action.
                    </p>
                </div>
            @endif
        </div>
    </div>
@endsection
