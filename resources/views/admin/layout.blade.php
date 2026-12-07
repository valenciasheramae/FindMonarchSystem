<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Admin — FindMonarchs')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto max-w-5xl px-4 py-4 flex items-center justify-between gap-4">
            <div>
                <span class="text-base font-semibold text-slate-900">FindMonarchs</span>
                <span class="ml-2 inline-block rounded bg-emerald-50 border border-emerald-200 px-2 py-0.5 text-xs font-medium text-emerald-800">
                    {{ $user->role->label() }}
                </span>
            </div>

            <nav class="flex items-center gap-4 text-sm">
                <a href="{{ route('admin.dashboard') }}" class="text-slate-700 hover:text-slate-900">Dashboard</a>
                <a href="{{ route('admin.map-workspace') }}" class="text-slate-700 hover:text-slate-900">Map Workspace</a>
                <a href="{{ route('admin.reports') }}" class="text-slate-700 hover:text-slate-900">Reports</a>
                @if ($user->isAdmin())
                    <a href="{{ route('admin.users') }}" class="text-slate-700 hover:text-slate-900">Users</a>
                    <a href="{{ route('admin.system') }}" class="text-slate-700 hover:text-slate-900">System</a>
                @endif
                <form method="POST" action="{{ route('logout') }}" class="inline">
                    @csrf
                    <button type="submit" class="rounded border border-slate-300 px-3 py-1 text-slate-700 hover:bg-slate-100">
                        Sign Out
                    </button>
                </form>
            </nav>
        </div>
    </header>

    <main class="@yield('main_class', 'mx-auto max-w-5xl px-4 py-8')">
        @yield('content')
    </main>
</body>
</html>
