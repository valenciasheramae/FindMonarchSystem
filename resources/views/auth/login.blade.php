<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign In — FindMonarchs</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-gradient-to-br from-brand-50 via-white to-brand-100 text-slate-900 flex items-center justify-center p-6 sm:p-10">
    <main class="w-full max-w-lg bg-white rounded-3xl shadow-xl border border-brand-200/80 p-8 sm:p-10">
        <div class="mb-7 border-b border-brand-100 pb-6 text-center">
            <img
                src="/images/logo.jpg"
                alt="School Logo"
                class="mx-auto mb-4 h-16 w-16 rounded-2xl border border-brand-200 object-cover shadow-sm"
            />
            <div class="inline-flex items-center gap-2 rounded-full bg-brand-50 border border-brand-200 px-3.5 py-1 text-xs font-semibold uppercase tracking-wider text-brand-700 mb-3">
                Staff Portal
            </div>
            <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-brand-900">FindMonarchs Admin</h1>
            <p class="text-sm text-slate-600 mt-1.5">Southville International School and Colleges — Map Management Console</p>
        </div>

        @if (!empty($timedOut))
            <div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Your session expired due to inactivity. Please sign in again.
            </div>
        @endif

        @if (!empty($throttleMessage))
            <div class="mb-4 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700">
                {{ $throttleMessage }}
            </div>
        @endif

        @if ($errors->any())
            <div class="mb-4 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700">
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
                    class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base text-slate-900 focus:border-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-700/20"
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
                    class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base text-slate-900 focus:border-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-700/20"
                >
            </div>

            <button
                type="submit"
                class="w-full rounded-xl bg-brand-700 px-5 py-3.5 text-base font-semibold text-white shadow-sm hover:bg-brand-800 transition cursor-pointer"
            >
                Sign In
            </button>
        </form>

        <div class="mt-7 pt-5 border-t border-brand-100 flex items-center justify-between text-sm text-slate-500">
            <span>Authorized Personnel Only</span>
            <a href="/" class="font-semibold text-brand-700 hover:text-brand-800 hover:underline">Back to Directory</a>
        </div>
    </main>
</body>
</html>
