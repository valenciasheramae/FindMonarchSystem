@extends('admin.layout')

@section('title', 'System & Publishing Controls — FindMonarchs')

@section('content')
    <div class="space-y-6">
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">System &amp; Publishing Controls</h1>
                    <p class="mt-1 text-sm text-slate-600">
                        Administrator-only version history audit, live map status, and non-destructive rollback overview.
                    </p>
                </div>
                <a href="{{ route('admin.map-workspace') }}"
                   class="rounded-xl bg-brand-700 px-4 py-2.5 text-xs font-semibold text-white shadow-xs transition hover:bg-brand-800">
                    Open Map Workspace (Version History &amp; Rollback)
                </a>
            </div>

            <div class="mt-6 grid gap-4 sm:grid-cols-4">
                <div class="rounded-xl border border-brand-200 bg-brand-50/70 p-4 sm:col-span-2">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-brand-700">
                        Currently Live Published Version
                    </div>
                    @if ($publishedVersion)
                        <div class="mt-1 text-base font-bold text-brand-900">
                            v{{ $publishedVersion->version_number }} — {{ $publishedVersion->label }}
                        </div>
                        <div class="mt-1 text-xs text-brand-800">
                            Published by {{ $publishedVersion->publisher?->name ?? 'Administrator' }}
                            @if ($publishedVersion->published_at)
                                on {{ $publishedVersion->published_at->format('Y-m-d H:i') }}
                            @endif
                        </div>
                    @else
                        <div class="mt-1 text-sm font-semibold text-amber-900">
                            No map version published yet.
                        </div>
                    @endif
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Editable Drafts</div>
                    <div class="mt-1 text-2xl font-bold text-brand-900">{{ $countsByStatus['draft'] }}</div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Archived Snapshots</div>
                    <div class="mt-1 text-2xl font-bold text-slate-900">{{ $countsByStatus['archived'] }}</div>
                </div>
            </div>
        </div>

        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-base font-bold text-slate-900">Map Version History ({{ $versions->count() }} total)</h2>
            <p class="mt-1 text-xs text-slate-500">
                Published and archived versions remain permanently preserved. Rollbacks publish archived content as a new version inside the Map Workspace.
            </p>

            @if ($versions->isEmpty())
                <div class="mt-4 rounded-xl border border-dashed border-slate-200 bg-slate-50 p-5 text-xs text-slate-600">
                    No map versions recorded yet.
                </div>
            @else
                <div class="mt-4 overflow-x-auto rounded-xl border border-slate-200">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                        <thead class="bg-brand-50 text-[11px] uppercase text-brand-800">
                            <tr>
                                <th class="px-3.5 py-2.5 font-semibold">Version</th>
                                <th class="px-3.5 py-2.5 font-semibold">Status</th>
                                <th class="px-3.5 py-2.5 font-semibold">Label &amp; Lineage</th>
                                <th class="px-3.5 py-2.5 font-semibold">Created By</th>
                                <th class="px-3.5 py-2.5 font-semibold">Published By</th>
                                <th class="px-3.5 py-2.5 font-semibold">Entities</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white">
                            @foreach ($versions as $ver)
                                <tr class="even:bg-brand-50/35 hover:bg-brand-50/60">
                                    <td class="px-3.5 py-2.5 font-bold text-brand-900">v{{ $ver->version_number }}</td>
                                    <td class="px-3.5 py-2.5">
                                        <span class="inline-block rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase
                                            {{ $ver->status->value === 'published' ? 'bg-emerald-100 text-emerald-900' : '' }}
                                            {{ $ver->status->value === 'draft' ? 'bg-amber-100 text-amber-900' : '' }}
                                            {{ $ver->status->value === 'archived' ? 'bg-slate-200 text-slate-800' : '' }}">
                                            {{ $ver->status->value }}
                                        </span>
                                    </td>
                                    <td class="px-3.5 py-2.5">
                                        <div class="font-semibold text-slate-900">{{ $ver->label }}</div>
                                        @if ($ver->rolledBackFrom)
                                            <div class="text-[11px] text-brand-700">
                                                Rolled back from v{{ $ver->rolledBackFrom->version_number }} ({{ $ver->rolledBackFrom->label }})
                                            </div>
                                        @elseif ($ver->clonedFrom)
                                            <div class="text-[11px] text-brand-600">
                                                Cloned from v{{ $ver->clonedFrom->version_number }} ({{ $ver->clonedFrom->label }})
                                            </div>
                                        @endif
                                        @if ($ver->notes)
                                            <div class="text-[11px] text-slate-500">{{ $ver->notes }}</div>
                                        @endif
                                    </td>
                                    <td class="px-3.5 py-2.5 text-slate-700">
                                        {{ $ver->creator?->name ?? 'System' }}
                                        <div class="text-[10px] text-slate-400">{{ $ver->created_at?->format('Y-m-d H:i') }}</div>
                                    </td>
                                    <td class="px-3.5 py-2.5 text-slate-700">
                                        @if ($ver->published_at)
                                            {{ $ver->publisher?->name ?? 'Administrator' }}
                                            <div class="text-[10px] text-slate-400">{{ $ver->published_at->format('Y-m-d H:i') }}</div>
                                        @else
                                            <span class="text-slate-400">—</span>
                                        @endif
                                    </td>
                                    <td class="px-3.5 py-2.5 text-[11px] text-slate-600">
                                        {{ $ver->buildings_count }} bldg · {{ $ver->floors_count }} fl · {{ $ver->rooms_count }} rm · {{ $ver->nav_nodes_count }} nodes · {{ $ver->kiosks_count }} kiosk
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endsection
