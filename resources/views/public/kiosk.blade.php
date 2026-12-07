@extends('public.layout')

@section('title', 'Kiosk Wayfinding — FindMonarchs')

@section('content')
    <div id="kiosk-root" data-bootstrap="{{ json_encode($bootstrap) }}" class="min-h-screen bg-[#F5F2FF] text-slate-900">
        <div class="mx-auto max-w-full space-y-4 overflow-x-hidden px-4 py-4 lg:max-w-[1600px] lg:space-y-5 lg:px-5 lg:py-5">
            {{-- Skeleton matching the real purple kiosk header & layout so React mount has zero visual jump --}}
            <header class="flex flex-col gap-3 rounded-3xl bg-gradient-to-r from-[#3B0764] via-[#5B21B6] to-[#7C3AED] px-4 py-3.5 text-white shadow-[0_12px_32px_-8px_rgba(91,33,182,0.35)] lg:flex-row lg:items-center lg:justify-between lg:gap-4 lg:px-6 lg:py-5">
                <div class="grid min-w-0 grid-cols-[40px_minmax(0,1fr)] items-center gap-x-3 gap-y-2 lg:flex lg:items-center lg:gap-4">
                    <div class="col-start-1 row-start-1 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white p-1 shadow-md lg:h-20 lg:w-20 lg:rounded-2xl lg:p-1.5">
                        <img
                            src="/images/logo.jpg"
                            alt="School Logo"
                            class="h-full w-full rounded-lg object-cover lg:rounded-xl"
                        />
                    </div>
                    <div class="contents lg:block lg:min-w-0 lg:space-y-1.5">
                        <div class="col-start-2 row-start-1 flex min-w-0 items-center gap-2">
                            <span class="inline-flex items-center gap-2 rounded-full bg-[#FBBF24] px-3 py-1 text-xs font-extrabold uppercase tracking-wide text-[#3B0764] shadow-xs lg:px-4 lg:text-sm">
                                <span class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-[#3B0764]/25 border-t-[#3B0764]" aria-hidden="true"></span>
                                <span>Loading…</span>
                            </span>
                        </div>
                        <div class="col-span-2 row-start-2 text-2xl font-extrabold tracking-tight text-white lg:text-3xl">
                            Where do you want to go?
                        </div>
                    </div>
                </div>
                <div class="grid w-full grid-cols-2 gap-2.5 lg:flex lg:w-auto lg:items-center lg:gap-3" aria-hidden="true">
                    <div class="h-10 rounded-xl border-2 border-white/25 bg-white/10 lg:h-[60px] lg:w-36 lg:rounded-2xl"></div>
                    <div class="h-10 rounded-xl bg-[#FBBF24]/90 lg:h-[60px] lg:w-36 lg:rounded-2xl"></div>
                </div>
            </header>

            <div class="rounded-3xl border border-[#EDE9FE] bg-white p-2.5 shadow-[0_8px_28px_-6px_rgba(91,33,182,0.14)] lg:p-4" aria-hidden="true">
                <div class="flex items-center gap-2 lg:gap-3">
                    <div class="h-12 flex-1 rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 lg:h-[64px]"></div>
                    <div class="h-12 w-14 rounded-2xl bg-[#5B21B6]/80 sm:w-32 lg:h-[64px]"></div>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-6" aria-hidden="true">
                <div class="h-64 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:h-96 lg:p-6"></div>
                <div class="h-64 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:h-96 lg:p-6"></div>
            </div>
        </div>
    </div>
@endsection
