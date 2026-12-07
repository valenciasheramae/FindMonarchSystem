@extends('admin.layout')

@section('title', 'Map Editor Workspace — FindMonarchs')
@section('main_class', 'mx-auto max-w-[1600px] px-4 py-4')

@section('content')
    <div id="map-editor-root"
         data-user-role="{{ $user->role->value }}"
         data-can-publish="{{ $user->isAdmin() ? '1' : '0' }}"
         data-user-name="{{ $user->name }}">
        <div class="rounded-lg border border-slate-200 bg-white p-6 text-sm text-slate-600 shadow-sm">
            Loading FindMonarchs Map Editor Workspace...
        </div>
    </div>
@endsection
