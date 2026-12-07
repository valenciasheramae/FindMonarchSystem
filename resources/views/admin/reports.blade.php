@extends('admin.layout')

@section('title', 'Reports & Aggregated Analytics — FindMonarchs')
@section('main_class', 'mx-auto max-w-6xl px-4 py-6')

@section('content')
    <div id="admin-reports-root"
         data-bootstrap="{{ json_encode($initialReport, JSON_THROW_ON_ERROR) }}">
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-lg font-semibold text-slate-900">Reports &amp; Aggregated Analytics</h1>
                    <p class="mt-1 text-xs text-slate-600">
                        Privacy-first aggregated telemetry across searches, routes, accessible navigation, hourly kiosk load, and QR session outcomes.
                    </p>
                </div>
                <span class="rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-900">
                    @if (($initialReport['filters']['activity'] ?? 'real') === 'real')
                        Real Activity Only
                    @elseif (($initialReport['filters']['activity'] ?? 'real') === 'test')
                        Test Activity Only
                    @else
                        Combined (Real + Test)
                    @endif
                </span>
            </div>
            <p class="mt-4 text-xs text-slate-500">Loading interactive reports dashboard...</p>
        </div>
    </div>
@endsection
