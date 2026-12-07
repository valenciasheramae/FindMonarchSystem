<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign In — FindMonarchs</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-gradient-to-br from-slate-100 via-emerald-50/30 to-slate-200 text-slate-900 flex items-center justify-center p-6 sm:p-10">
    <main class="w-full max-w-xl bg-white rounded-2xl shadow-lg border border-slate-200/90 p-8 sm:p-10">
        <div class="mb-8 border-b border-slate-100 pb-6">
            <div class="inline-flex items-center gap-2 rounded-full bg-emerald-50 border border-emerald-200 px-3 py-1 text-xs font-semibold uppercase tracking-wider text-emerald-800 mb-3">
                Campus Wayfinding Staff Portal
            </div>
            <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">FindMonarchs Admin Sign In</h1>
            <p class="text-base text-slate-600 mt-2">Southville International School and Colleges — Map Management &amp; Publishing Console</p>
        </div>

        @if (!empty($timedOut))
            <div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Your session expired due to inactivity. Please sign in again.
            </div>
        @endif

        @if (!empty($throttleMessage))
            <div class="mb-4 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700">
                {{ $throttleMessage }}
            </div>
        @endif

        @if ($errors->any())
            <div class="mb-4 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700">
                <ul class="list-disc pl-4 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('login.submit') }}" class="space-y-5">
            @csrf

            <div>
                <label for="email" class="block text-sm font-semibold text-slate-700 mb-1.5">Email Address</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    value="{{ old('email') }}"
                    required
                    autofocus
                    autocomplete="email"
                    placeholder="staff@sisc.edu.ph"
                    class="w-full rounded-xl border border-slate-300 px-4 py-3 text-base focus:border-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-700/20"
                >
            </div>

            <div>
                <label for="password" class="block text-sm font-semibold text-slate-700 mb-1.5">Password</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    required
                    autocomplete="current-password"
                    class="w-full rounded-xl border border-slate-300 px-4 py-3 text-base focus:border-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-700/20"
                >
            </div>

            <button
                type="submit"
                class="w-full rounded-xl bg-emerald-800 px-5 py-3.5 text-base font-semibold text-white shadow-sm hover:bg-emerald-900 transition cursor-pointer"
            >
                Sign In to Admin Console
            </button>
        </form>

        <div class="mt-7 pt-5 border-t border-slate-100 flex items-center justify-between text-sm text-slate-500">
            <span>Authorized Map Editors &amp; Administrators</span>
            <a href="/" class="font-medium text-emerald-700 hover:text-emerald-800 hover:underline">Back to Kiosk View</a>
        </div>
    </main>
</body>
</html>
