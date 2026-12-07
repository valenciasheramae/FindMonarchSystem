@extends('admin.layout')

@section('title', $sectionTitle . ' — FindMonarchs')

@section('content')
    <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <h1 class="text-lg font-semibold text-slate-900">{{ $sectionTitle }}</h1>
        <p class="mt-2 text-sm text-slate-600">{{ $sectionDescription }}</p>
        <p class="mt-3 text-xs text-slate-500">Access scope: {{ $requiredRoleLabel }}</p>
    </div>
@endsection
