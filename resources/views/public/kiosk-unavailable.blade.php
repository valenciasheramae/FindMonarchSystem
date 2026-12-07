@extends('public.layout')

@section('title', 'Kiosk Unavailable — FindMonarchs')

@section('content')
    <div class="min-h-screen bg-[#F5F2FF] px-4 py-12 text-slate-900">
        <div class="mx-auto flex min-h-[80vh] max-w-xl items-center justify-center">
            <div class="w-full space-y-5 rounded-3xl border border-[#EDE9FE] bg-white px-6 py-10 text-center shadow-[0_12px_32px_-8px_rgba(91,33,182,0.18)] lg:px-8 lg:py-12">
                <div class="mx-auto flex h-20 w-20 items-center justify-center rounded-2xl border border-[#EDE9FE] bg-white p-1.5 shadow-sm">
                    <img
                        src="/images/logo.jpg"
                        alt="School Logo"
                        class="h-full w-full rounded-xl object-cover"
                    />
                </div>
                <span class="inline-block rounded-full bg-[#FBBF24] px-4 py-1 text-xs font-extrabold uppercase tracking-wide text-[#3B0764] lg:text-sm">
                    Kiosk Offline
                </span>
                <h1 class="text-2xl font-extrabold text-[#3B0764] lg:text-3xl">
                    This kiosk is not available
                </h1>
                <p class="text-base font-medium text-slate-600 lg:text-lg">
                    Please visit the main entrance kiosk or ask a staff member for directions.
                </p>
            </div>
        </div>
    </div>
@endsection
