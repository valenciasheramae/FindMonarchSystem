@extends('public.layout')

@section('title', 'Campus Directory — FindMonarchs')

@section('content')
    <div id="public-campus-root" data-bootstrap="{{ json_encode($bootstrap) }}" class="min-h-screen bg-lavender-bg text-slate-900">
        <div class="mx-auto flex min-h-screen max-w-2xl items-center justify-center px-6 py-12">
            <div class="w-full rounded-3xl border border-brand-200 bg-white px-8 py-12 text-center shadow-lg">
                <img
                    src="/images/logo.jpg"
                    alt="School Logo"
                    class="mx-auto mb-5 h-20 w-20 rounded-2xl object-cover shadow-sm"
                />
                <p class="text-xl font-bold text-brand-900">Loading campus directory...</p>
            </div>
        </div>
    </div>
@endsection
