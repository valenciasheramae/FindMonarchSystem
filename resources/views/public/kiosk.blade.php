@extends('public.layout')

@section('title', 'Kiosk Wayfinding — FindMonarchs')

@section('content')
    <div id="kiosk-root" data-bootstrap="{{ json_encode($bootstrap) }}">
        <div class="mx-auto max-w-4xl px-4 py-12 text-center text-sm text-slate-600">
            Loading FindMonarchs Kiosk Terminal...
        </div>
    </div>
@endsection
