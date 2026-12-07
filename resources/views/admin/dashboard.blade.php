@extends('admin.layout')

@section('title', 'Dashboard Shell — FindMonarchs')

@section('content')
    <div class="space-y-6">
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-100 pb-4">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">Administrative Dashboard</h1>
                    <p class="mt-1 text-sm text-slate-600">
                        Signed in as <strong class="text-slate-900">{{ $user->name }}</strong> ({{ $user->email }})
                    </p>
                </div>
                <span class="inline-flex items-center rounded-full border border-brand-200 bg-brand-50 px-3 py-1 text-xs font-semibold text-brand-700">
                    {{ $user->role->label() }}
                </span>
            </div>
            <p class="mt-3 text-xs text-slate-500">
                Idle session timeout: {{ $idleTimeoutMinutes }} minutes.
            </p>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <a href="{{ route('admin.map-workspace') }}" class="group flex items-start gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-brand-500 hover:shadow-md">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700 transition group-hover:bg-brand-700 group-hover:text-white">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 20l-5-2V6l5 2m0 12l6-2m-6 2V8m6 8l5 2V6l-5-2m0 12V4M9 8l6-4" />
                    </svg>
                </div>
                <div>
                    <h2 class="text-sm font-bold text-slate-900 group-hover:text-brand-700">Map Editor Workspace</h2>
                    <p class="mt-1 text-xs text-slate-600">Accessible to Administrator and Map Editor.</p>
                </div>
            </a>

            <a href="{{ route('admin.reports') }}" class="group flex items-start gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-brand-500 hover:shadow-md">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700 transition group-hover:bg-brand-700 group-hover:text-white">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 19h16M7 16V9m5 7V5m5 11v-4" />
                    </svg>
                </div>
                <div>
                    <h2 class="text-sm font-bold text-slate-900 group-hover:text-brand-700">Reports &amp; Aggregated Analytics</h2>
                    <p class="mt-1 text-xs text-slate-600">Search trends, popular routes, accessible usage, kiosk demand &amp; QR outcomes.</p>
                </div>
            </a>

            @if ($user->isAdmin())
                <a href="{{ route('admin.users') }}" class="group flex items-start gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-brand-500 hover:shadow-md">
                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700 transition group-hover:bg-brand-700 group-hover:text-white">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16 11a4 4 0 10-8 0 4 4 0 008 0zm-9 9a5 5 0 0110 0" />
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-sm font-bold text-slate-900 group-hover:text-brand-700">User &amp; Role Management</h2>
                        <p class="mt-1 text-xs text-slate-600">Administrator-only area.</p>
                    </div>
                </a>

                <a href="{{ route('admin.system') }}" class="group flex items-start gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-brand-500 hover:shadow-md">
                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700 transition group-hover:bg-brand-700 group-hover:text-white">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <circle cx="12" cy="12" r="3" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v2m0 8v2m6-6h-2M8 12H6" />
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-sm font-bold text-slate-900 group-hover:text-brand-700">System &amp; Publishing Controls</h2>
                        <p class="mt-1 text-xs text-slate-600">Administrator-only area.</p>
                    </div>
                </a>
            @else
                <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 sm:col-span-2">
                    <h2 class="text-sm font-bold text-amber-950">Draft-Only Map Editing Permissions</h2>
                    <p class="mt-1 text-xs text-amber-900">
                        You can create, clone, edit, validate, and verify draft maps inside the Map Workspace.
                        Publishing versions live is an Administrator-only action.
                    </p>
                </div>
            @endif
        </div>
    </div>
@endsection
