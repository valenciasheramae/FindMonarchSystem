@extends('admin.layout')

@section('title', $sectionTitle . ' — FindMonarchs')

@section('content')
    <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-4">
            <h1 class="text-xl font-bold text-slate-900">{{ $sectionTitle }}</h1>
            <span class="inline-flex items-center rounded-full border border-brand-200 bg-brand-50 px-3 py-1 text-xs font-semibold text-brand-700">
                Access scope: {{ $requiredRoleLabel }}
            </span>
        </div>
        <p class="mt-3 text-sm text-slate-600">{{ $sectionDescription }}</p>
    </div>
@endsection
