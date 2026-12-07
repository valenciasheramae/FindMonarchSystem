<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Admin — FindMonarchs')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <div class="flex min-h-screen flex-col lg:flex-row">
        {{-- Formal Purple Sidebar --}}
        <aside class="w-full shrink-0 bg-gradient-to-b from-brand-900 via-brand-800 to-brand-900 text-white shadow-lg lg:w-60">
            <div class="flex items-center gap-3 border-b border-white/15 px-5 py-4">
                <img
                    src="/images/logo.jpg"
                    alt="School Logo"
                    class="h-10 w-10 shrink-0 rounded-xl border border-white/25 object-cover shadow-xs"
                />
                <div class="min-w-0">
                    <div class="truncate text-base font-bold tracking-tight text-white">FindMonarchs</div>
                    <div class="text-[11px] font-medium text-brand-200">Admin Console</div>
                </div>
            </div>

            <nav class="flex flex-wrap gap-1.5 p-3 lg:flex-col lg:gap-1" aria-label="Admin Navigation">
                <a
                    href="{{ route('admin.dashboard') }}"
                    class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition {{ request()->routeIs('admin.dashboard') ? 'bg-white/15 text-white font-semibold shadow-xs' : 'text-brand-100 hover:bg-white/10 hover:text-white' }}"
                >
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="9" rx="1.5" />
                        <rect x="14" y="3" width="7" height="5" rx="1.5" />
                        <rect x="14" y="12" width="7" height="9" rx="1.5" />
                        <rect x="3" y="16" width="7" height="5" rx="1.5" />
                    </svg>
                    <span>Dashboard</span>
                </a>

                <a
                    href="{{ route('admin.map-workspace') }}"
                    class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition {{ request()->routeIs('admin.map-workspace') ? 'bg-white/15 text-white font-semibold shadow-xs' : 'text-brand-100 hover:bg-white/10 hover:text-white' }}"
                >
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 20l-5-2V6l5 2m0 12l6-2m-6 2V8m6 8l5 2V6l-5-2m0 12V4M9 8l6-4" />
                    </svg>
                    <span>Map Workspace</span>
                </a>

                <a
                    href="{{ route('admin.reports') }}"
                    class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition {{ request()->routeIs('admin.reports') ? 'bg-white/15 text-white font-semibold shadow-xs' : 'text-brand-100 hover:bg-white/10 hover:text-white' }}"
                >
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 19h16M7 16V9m5 7V5m5 11v-4" />
                    </svg>
                    <span>Reports</span>
                </a>

                <div class="w-full pt-2 lg:pt-3">
                    <div class="px-3.5 pb-1 text-[10px] font-bold uppercase tracking-wider text-brand-200/80">
                        Previews
                    </div>
                    <div class="flex flex-wrap gap-1.5 lg:flex-col lg:gap-1">
                        <a
                            href="{{ route('admin.preview.directory') }}"
                            class="flex items-center gap-3 rounded-xl px-3.5 py-2 text-sm font-medium transition {{ request()->routeIs('admin.preview.directory') ? 'bg-white/15 text-white font-semibold shadow-xs' : 'text-brand-100 hover:bg-white/10 hover:text-white' }}"
                        >
                            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <circle cx="11" cy="11" r="7" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M20 20l-3.5-3.5" />
                            </svg>
                            <span>Campus Directory</span>
                        </a>
                        <a
                            href="{{ route('admin.preview.kiosks') }}"
                            class="flex items-center gap-3 rounded-xl px-3.5 py-2 text-sm font-medium transition {{ request()->routeIs('admin.preview.kiosks') ? 'bg-white/15 text-white font-semibold shadow-xs' : 'text-brand-100 hover:bg-white/10 hover:text-white' }}"
                        >
                            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <rect x="3" y="4" width="18" height="14" rx="2" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 21h8m-4-3v3" />
                            </svg>
                            <span>Choose Kiosk</span>
                        </a>
                    </div>
                </div>

                @if ($user->isAdmin())
                    <a
                        href="{{ route('admin.users') }}"
                        class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition {{ request()->routeIs('admin.users') ? 'bg-white/15 text-white font-semibold shadow-xs' : 'text-brand-100 hover:bg-white/10 hover:text-white' }}"
                    >
                        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16 11a4 4 0 10-8 0 4 4 0 008 0zm-9 9a5 5 0 0110 0" />
                        </svg>
                        <span>Users</span>
                    </a>

                    <a
                        href="{{ route('admin.system') }}"
                        class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition {{ request()->routeIs('admin.system') ? 'bg-white/15 text-white font-semibold shadow-xs' : 'text-brand-100 hover:bg-white/10 hover:text-white' }}"
                    >
                        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v2m0 8v2m6-6h-2M8 12H6m10.24-4.24l-1.41 1.41M9.17 14.83l-1.41 1.41m0-8.48l1.41 1.41m5.66 5.66l1.41 1.41" />
                            <circle cx="12" cy="12" r="3" />
                        </svg>
                        <span>System</span>
                    </a>
                @endif
            </nav>
        </aside>

        {{-- Main White Content Shell --}}
        <div class="flex min-w-0 flex-1 flex-col">
            <header class="border-b border-slate-200 bg-white px-6 py-3.5 shadow-2xs">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div class="flex items-center gap-2.5">
                        <span class="text-sm font-semibold text-slate-800">Campus Wayfinding Administration</span>
                        <span class="inline-block rounded-full border border-brand-200 bg-brand-50 px-2.5 py-0.5 text-xs font-semibold text-brand-700">
                            {{ $user->role->label() }}
                        </span>
                    </div>

                    <div class="flex items-center gap-3">
                        <div class="text-right">
                            <div class="text-sm font-semibold text-slate-900">{{ $user->name }}</div>
                        </div>
                        <form method="POST" action="{{ route('logout') }}" class="inline">
                            @csrf
                            <button type="submit" class="inline-flex items-center gap-1.5 rounded-lg border border-brand-200 bg-brand-50 px-3.5 py-1.5 text-xs font-semibold text-brand-800 transition hover:bg-brand-100 cursor-pointer">
                                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 3h4a2 2 0 012 2v14a2 2 0 01-2 2h-4M10 17l5-5-5-5M15 12H3" />
                                </svg>
                                <span>Sign Out</span>
                            </button>
                        </form>
                    </div>
                </div>
            </header>

            <main class="w-full flex-1 @yield('main_class', 'mx-auto max-w-5xl px-6 py-8')">
                @yield('content')
            </main>
        </div>
    </div>
</body>
</html>
