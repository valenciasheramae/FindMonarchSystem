@extends('public.layout')

@section('title', 'Guided Walk — FindMonarchs')

@section('content')
    <div id="mobile-nav-root" data-bootstrap="{{ json_encode($bootstrap) }}">
        <div class="mx-auto max-w-3xl px-4 py-12 text-center text-sm text-slate-600">
            Loading FindMonarchs Guided Walk...
        </div>
    </div>
@endsection
