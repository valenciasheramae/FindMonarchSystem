<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'FindMonarchs — SISC Campus Wayfinding')</title>
    <link rel="preload" href="/fonts/poppins-400.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/fonts/poppins-600.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/fonts/poppins-700.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/fonts/poppins-800.woff2" as="font" type="font/woff2" crossorigin>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-[#F5F2FF] font-['Poppins',ui-sans-serif,system-ui,sans-serif] text-slate-900 antialiased">
    @if (! empty($isStaffPreview))
        <div class="w-full border-b border-white/15 bg-[#2E1065] text-white">
            <div class="mx-auto flex min-h-12 max-w-[1600px] flex-wrap items-center justify-between gap-2 px-4 py-2 text-xs sm:px-5 sm:text-sm">
                <div class="flex items-center gap-2 font-medium text-white/95">
                    <span aria-hidden="true">👁</span>
                    <span>Staff Preview — this page is not visible to students</span>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <a
                        href="{{ $staffPreviewBackUrl ?? route('admin.dashboard') }}"
                        class="inline-flex items-center rounded-lg bg-white/15 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-white/25"
                    >
                        {{ $staffPreviewBackLabel ?? '← Back to Admin Dashboard' }}
                    </a>
                    <a
                        href="{{ route('admin.map-workspace') }}"
                        class="text-xs font-medium text-purple-200 underline-offset-4 transition hover:text-white hover:underline"
                    >
                        Map Workspace
                    </a>
                    @if (! empty($staffPreviewBackUrl))
                        <a
                            href="{{ route('admin.dashboard') }}"
                            class="text-xs font-medium text-purple-200 underline-offset-4 transition hover:text-white hover:underline"
                        >
                            Admin Dashboard
                        </a>
                    @endif
                </div>
            </div>
        </div>
    @endif
    @yield('content')
</body>
</html>
