@extends('public.layout')

@section('title', 'Campus Directory — FindMonarchs')

@section('content')
    <div id="public-campus-root" data-bootstrap="{{ json_encode($bootstrap) }}">
        <div class="mx-auto max-w-4xl px-4 py-12 text-center text-sm text-slate-600">
            Loading FindMonarchs Campus Directory...
        </div>
    </div>
@endsection
