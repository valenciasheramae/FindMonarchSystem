import { useState } from 'react';
import { extractApiErrorMessage, reportsApi } from '../../lib/reportsApi';
import type {
    ActivityScope,
    AnalyticsReportPayload,
    DaysScope,
    QrReasonCounts,
} from '../../types/reports';

interface Props {
    bootstrap: AnalyticsReportPayload;
}

const ACTIVITY_OPTIONS: Array<{ value: ActivityScope; label: string; description: string }> = [
    { value: 'real', label: 'Real Activity Only', description: 'Live visitor & kiosk usage (is_test = false)' },
    { value: 'test', label: 'Test Activity Only', description: 'Draft previews, Route Tester & staff ?is_test=1' },
    { value: 'all', label: 'Combined (Real + Test)', description: 'Both live and test telemetry together' },
];

const DAYS_OPTIONS: Array<{ value: DaysScope; label: string }> = [
    { value: 'all', label: 'All Time' },
    { value: '7', label: 'Last 7 Days' },
    { value: '30', label: 'Last 30 Days' },
    { value: '90', label: 'Last 90 Days' },
    { value: '365', label: 'Last 365 Days' },
];

const REASON_LABELS: Array<{ key: keyof QrReasonCounts; label: string; barClass: string; badgeClass: string }> = [
    { key: 'user_ended', label: 'Ended by Visitor', barClass: 'bg-brand-600', badgeClass: 'bg-brand-100 text-brand-900' },
    { key: 'expired', label: 'Expired (8h Lifetime)', barClass: 'bg-amber-500', badgeClass: 'bg-amber-100 text-amber-900' },
    { key: 'active', label: 'Currently Active', barClass: 'bg-brand-400', badgeClass: 'bg-brand-50 text-brand-800' },
    { key: 'completed', label: 'Completed', barClass: 'bg-emerald-500', badgeClass: 'bg-emerald-100 text-emerald-900' },
    { key: 'other', label: 'Other Ended', barClass: 'bg-slate-400', badgeClass: 'bg-slate-200 text-slate-800' },
];

function formatDateTime(iso: string | null): string {
    if (!iso) {
        return '—';
    }
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return parsed.toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function ReportsDashboardApp({ bootstrap }: Props) {
    const [report, setReport] = useState<AnalyticsReportPayload>(bootstrap);
    const [activity, setActivity] = useState<ActivityScope>(bootstrap.filters?.activity ?? 'real');
    const [days, setDays] = useState<DaysScope>(bootstrap.filters?.days ?? 'all');
    const [mapVersionId, setMapVersionId] = useState<number | null>(bootstrap.filters?.map_version_id ?? null);
    const [loading, setLoading] = useState<boolean>(false);
    const [error, setError] = useState<string | null>(null);

    async function applyFilters(next: {
        activity: ActivityScope;
        days: DaysScope;
        map_version_id: number | null;
    }) {
        setActivity(next.activity);
        setDays(next.days);
        setMapVersionId(next.map_version_id);
        setLoading(true);
        setError(null);

        try {
            const updated = await reportsApi.fetchReport(next);
            setReport(updated);
        } catch (err) {
            setError(extractApiErrorMessage(err));
        } finally {
            setLoading(false);
        }
    }

    const activeOverview =
        activity === 'real'
            ? report.overview.real
            : activity === 'test'
              ? report.overview.test
              : {
                    searches: report.overview.real.searches + report.overview.test.searches,
                    routes: report.overview.real.routes + report.overview.test.routes,
                    qr_generated: report.overview.real.qr_generated + report.overview.test.qr_generated,
                    qr_sessions: report.overview.real.qr_sessions + report.overview.test.qr_sessions,
                };

    const maxHourlyEvents = Math.max(
        1,
        ...report.kiosk_usage_by_hour.map((h) => h.total_events),
    );

    const acc = report.accessible_usage;
    const qrEnd = report.qr_sessions_by_end_reason;

    return (
        <div className="space-y-6">
            {/* Header & Privacy Assurance */}
            <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-2.5">
                            <h1 className="text-xl font-bold text-slate-900">Reports &amp; Aggregated Analytics</h1>
                            <span
                                className={`rounded-full px-3 py-0.5 text-[11px] font-semibold ${
                                    activity === 'real'
                                        ? 'border border-brand-200 bg-brand-50 text-brand-800'
                                        : activity === 'test'
                                          ? 'border border-amber-200 bg-amber-50 text-amber-900'
                                          : 'border border-brand-300 bg-brand-100 text-brand-900'
                                }`}
                            >
                                {ACTIVITY_OPTIONS.find((o) => o.value === activity)?.label}
                            </span>
                        </div>
                        <p className="mt-1 text-xs text-slate-600">
                            Privacy Policy: Aggregated counts only — zero user identifiers, IP addresses, user agents, or device coordinates stored.
                        </p>
                    </div>

                    <button
                        type="button"
                        disabled={loading}
                        onClick={() => applyFilters({ activity, days, map_version_id: mapVersionId })}
                        className="rounded-xl bg-brand-700 px-4 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-brand-800 disabled:opacity-50"
                    >
                        {loading ? 'Refreshing...' : 'Refresh Reports'}
                    </button>
                </div>

                {/* Activity Scope Toggles + Date & Version Filters */}
                <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                    <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Activity data filter">
                        {ACTIVITY_OPTIONS.map((opt) => {
                            const selected = activity === opt.value;
                            return (
                                <button
                                    key={opt.value}
                                    type="button"
                                    title={opt.description}
                                    disabled={loading}
                                    onClick={() => applyFilters({ activity: opt.value, days, map_version_id: mapVersionId })}
                                    className={`rounded-xl px-3.5 py-2 text-xs font-semibold transition ${
                                        selected
                                            ? opt.value === 'test'
                                                ? 'bg-amber-600 text-white shadow-sm'
                                                : opt.value === 'all'
                                                  ? 'bg-brand-900 text-white shadow-sm'
                                                  : 'bg-brand-700 text-white shadow-sm'
                                            : 'border border-slate-200 bg-slate-50 text-slate-700 hover:bg-brand-50 hover:text-brand-900'
                                    }`}
                                >
                                    {opt.label}
                                </button>
                            );
                        })}
                    </div>

                    <div className="flex flex-wrap items-center gap-2.5">
                        <label className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                            Window
                            <select
                                value={days}
                                disabled={loading}
                                onChange={(e) =>
                                    applyFilters({
                                        activity,
                                        days: e.target.value as DaysScope,
                                        map_version_id: mapVersionId,
                                    })
                                }
                                className="ml-1.5 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-800 focus:border-brand-700 focus:outline-none"
                            >
                                {DAYS_OPTIONS.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </label>

                        <label className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                            Map Version
                            <select
                                value={mapVersionId ?? ''}
                                disabled={loading}
                                onChange={(e) => {
                                    const raw = e.target.value;
                                    applyFilters({
                                        activity,
                                        days,
                                        map_version_id: raw === '' ? null : Number(raw),
                                    });
                                }}
                                className="ml-1.5 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-800 focus:border-brand-700 focus:outline-none"
                            >
                                <option value="">All Map Versions</option>
                                {report.versions.map((ver) => (
                                    <option key={ver.id} value={ver.id}>
                                        v{ver.version_number} — {ver.label} ({ver.status})
                                    </option>
                                ))}
                            </select>
                        </label>
                    </div>
                </div>

                {/* Test Activity Separation Strip */}
                <div className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-brand-100 bg-brand-50/60 px-3.5 py-2.5 text-[11px] text-slate-700">
                    <div>
                        <span className="font-semibold text-brand-800">Real totals:</span>{' '}
                        {report.overview.real.searches} searches · {report.overview.real.routes} routes ·{' '}
                        {report.overview.real.qr_sessions} QR sessions
                    </div>
                    <div>
                        <span className="font-semibold text-amber-800">Tagged Test totals (is_test = true):</span>{' '}
                        {report.overview.test.searches} searches · {report.overview.test.routes} routes ·{' '}
                        {report.overview.test.qr_sessions} QR sessions
                    </div>
                </div>

                {error && (
                    <div className="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-800">
                        {error}
                    </div>
                )}
            </div>

            {/* KPI Summary Cards */}
            <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div className="rounded-2xl border border-slate-200 border-t-4 border-t-brand-700 bg-white p-4 shadow-sm">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Search Queries</div>
                    <div className="mt-1 text-2xl font-bold text-brand-900">{activeOverview.searches}</div>
                </div>
                <div className="rounded-2xl border border-slate-200 border-t-4 border-t-brand-600 bg-white p-4 shadow-sm">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Route Requests</div>
                    <div className="mt-1 text-2xl font-bold text-brand-900">{activeOverview.routes}</div>
                </div>
                <div className="rounded-2xl border border-slate-200 border-t-4 border-t-brand-500 bg-white p-4 shadow-sm">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">QR Links Generated</div>
                    <div className="mt-1 text-2xl font-bold text-brand-900">{activeOverview.qr_generated}</div>
                </div>
                <div className="rounded-2xl border border-slate-200 border-t-4 border-t-accent-500 bg-white p-4 shadow-sm">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">QR Mobile Sessions</div>
                    <div className="mt-1 text-2xl font-bold text-brand-900">{activeOverview.qr_sessions}</div>
                </div>
            </div>

            {/* Report 1 & Report 2: Popular Searches & Failed Searches */}
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 className="text-base font-bold text-slate-900">1. Popular Searches (Matched)</h2>
                    <p className="mt-0.5 text-xs text-slate-500">
                        Case-insensitive top room and landmark searches with at least 1 match.
                    </p>
                    {report.popular_searches.length === 0 ? (
                        <div className="mt-4 rounded-xl border border-dashed border-slate-200 p-4 text-xs text-slate-500">
                            No matched search activity recorded in the current filter window.
                        </div>
                    ) : (
                        <div className="mt-3 overflow-x-auto rounded-xl border border-slate-200">
                            <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                                <thead className="bg-brand-50 text-[11px] uppercase text-brand-800">
                                    <tr>
                                        <th className="px-3 py-2.5 font-semibold">Query</th>
                                        <th className="px-3 py-2.5 font-semibold">Top Matched Place</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Searches</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Avg Hits</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 bg-white">
                                    {report.popular_searches.map((row) => (
                                        <tr key={row.query_normalized} className="even:bg-brand-50/35 hover:bg-brand-50/60">
                                            <td className="px-3 py-2.5">
                                                <div className="font-semibold text-slate-900">{row.display_query}</div>
                                                <div className="text-[10px] text-slate-400">
                                                    {row.kiosk_count} kiosk · {row.portal_count} web
                                                </div>
                                            </td>
                                            <td className="px-3 py-2.5 text-slate-700">
                                                {row.matched_room ? (
                                                    <>
                                                        <div>{row.matched_room.name}</div>
                                                        <div className="text-[10px] text-slate-400">
                                                            {row.matched_room.building_code} · {row.matched_room.floor_name}
                                                        </div>
                                                    </>
                                                ) : (
                                                    <span className="text-slate-400">—</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-bold text-brand-900">
                                                {row.search_count}
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-slate-600">
                                                {row.avg_result_count}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 className="text-base font-bold text-slate-900">2. Failed Searches (Zero Matches)</h2>
                    <p className="mt-0.5 text-xs text-slate-500">
                        Searches returning 0 results — useful for adding room aliases or keywords in draft maps.
                    </p>
                    {report.failed_searches.length === 0 ? (
                        <div className="mt-4 rounded-xl border border-dashed border-slate-200 p-4 text-xs text-slate-500">
                            No zero-result search queries recorded in the current filter window.
                        </div>
                    ) : (
                        <div className="mt-3 overflow-x-auto rounded-xl border border-slate-200">
                            <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                                <thead className="bg-brand-50 text-[11px] uppercase text-brand-800">
                                    <tr>
                                        <th className="px-3 py-2.5 font-semibold">Unmatched Query</th>
                                        <th className="px-3 py-2.5 font-semibold">Channel</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Misses</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Share</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 bg-white">
                                    {report.failed_searches.map((row) => (
                                        <tr key={row.query_normalized} className="even:bg-brand-50/35 hover:bg-brand-50/60">
                                            <td className="px-3 py-2.5">
                                                <div className="font-semibold text-rose-900">{row.display_query}</div>
                                                <div className="text-[10px] text-slate-400">
                                                    Last: {formatDateTime(row.last_searched_at)}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2.5 text-[11px] text-slate-600">
                                                {row.kiosk_count} kiosk · {row.portal_count} web
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-bold text-rose-800">
                                                {row.failed_count}
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-slate-600">
                                                {row.share_percent}%
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>

            {/* Report 3 & Report 4: Popular Routes & Accessible-Route Usage */}
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
                    <h2 className="text-base font-bold text-slate-900">3. Popular Routes</h2>
                    <p className="mt-0.5 text-xs text-slate-500">
                        Top origin-to-destination navigation corridors ranked by successful route completions.
                    </p>
                    {report.popular_routes.length === 0 ? (
                        <div className="mt-4 rounded-xl border border-dashed border-slate-200 p-4 text-xs text-slate-500">
                            No route calculations recorded in the current filter window.
                        </div>
                    ) : (
                        <div className="mt-3 overflow-x-auto rounded-xl border border-slate-200">
                            <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                                <thead className="bg-brand-50 text-[11px] uppercase text-brand-800">
                                    <tr>
                                        <th className="px-3 py-2.5 font-semibold">Origin &rarr; Destination</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Found</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Blocked</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Std / Acc</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">QR Sent</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 bg-white">
                                    {report.popular_routes.map((route, idx) => (
                                        <tr key={`${route.origin_node_id ?? 0}-${route.destination_room_id ?? 0}-${idx}`} className="even:bg-brand-50/35 hover:bg-brand-50/60">
                                            <td className="px-3 py-2.5">
                                                <div className="font-semibold text-slate-900">
                                                    {route.origin_label} &rarr; {route.destination_room_name}
                                                </div>
                                                <div className="text-[10px] text-slate-400">
                                                    {route.origin_context} &middot; {route.destination_label}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-bold text-emerald-800">
                                                {route.route_found_count}
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-amber-800">
                                                {route.route_blocked_count}
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-slate-600">
                                                {route.standard_count} / {route.accessible_count}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-semibold text-brand-700">
                                                {route.qr_generated_count}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 className="text-base font-bold text-slate-900">4. Accessible-Route Usage</h2>
                    <p className="mt-0.5 text-xs text-slate-500">
                        Share of navigation requests and QR handoffs using strict step-free verified accessible mode.
                    </p>

                    <div className="mt-4 space-y-4">
                        <div>
                            <div className="flex items-center justify-between text-xs">
                                <span className="font-semibold text-slate-800">Accessible Share (Routes)</span>
                                <span className="font-bold text-brand-700">{acc.accessible_share_percent}%</span>
                            </div>
                            <div className="mt-1.5 h-3 w-full overflow-hidden rounded-full bg-brand-100">
                                <div
                                    className="h-full bg-brand-600 transition-all"
                                    style={{ width: `${Math.min(100, acc.accessible_share_percent)}%` }}
                                />
                            </div>
                            <div className="mt-1.5 flex justify-between text-[11px] text-slate-600">
                                <span>Accessible: {acc.accessible_count}</span>
                                <span>Standard: {acc.standard_count}</span>
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-2.5 rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs">
                            <div>
                                <div className="text-[10px] font-bold uppercase text-slate-500">Accessible Found</div>
                                <div className="mt-0.5 text-base font-bold text-brand-800">
                                    {acc.accessible_found_count}
                                </div>
                            </div>
                            <div>
                                <div className="text-[10px] font-bold uppercase text-slate-500">Accessible Blocked</div>
                                <div className="mt-0.5 text-base font-bold text-amber-800">
                                    {acc.accessible_blocked_count}
                                </div>
                            </div>
                            <div>
                                <div className="text-[10px] font-bold uppercase text-slate-500">Standard Found</div>
                                <div className="mt-0.5 text-base font-bold text-slate-900">
                                    {acc.standard_found_count}
                                </div>
                            </div>
                            <div>
                                <div className="text-[10px] font-bold uppercase text-slate-500">Standard Blocked</div>
                                <div className="mt-0.5 text-base font-bold text-slate-600">
                                    {acc.standard_blocked_count}
                                </div>
                            </div>
                        </div>

                        <div className="rounded-xl border border-brand-200 bg-brand-50/70 p-3.5 text-xs">
                            <div className="flex items-center justify-between">
                                <span className="font-semibold text-brand-900">QR Mobile Sessions</span>
                                <span className="font-bold text-brand-700">
                                    {acc.qr_sessions.accessible_share_percent}% accessible
                                </span>
                            </div>
                            <div className="mt-1 text-[11px] text-brand-800">
                                {acc.qr_sessions.accessible_count} accessible &middot; {acc.qr_sessions.standard_count} standard ({acc.qr_sessions.total} total)
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            {/* Report 5 & Report 6: Kiosk Usage by Hour & QR Session Counts by End Reason */}
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="text-base font-bold text-slate-900">5. Kiosk Usage by Hour (24-Hour Clock)</h2>
                            <p className="mt-0.5 text-xs text-slate-500">
                                Kiosk searches, routes, and QR handoffs bucketed by local hour of day.
                            </p>
                        </div>
                        <div className="rounded-lg border border-brand-200 bg-brand-50 px-3 py-1 text-[11px] font-medium text-brand-800">
                            Web Portal (non-kiosk): {report.non_kiosk_portal_counts.searches} searches &middot;{' '}
                            {report.non_kiosk_portal_counts.routes} routes &middot;{' '}
                            {report.non_kiosk_portal_counts.qr_sessions} QR
                        </div>
                    </div>

                    {/* 24-Hour CSS Histogram */}
                    <div className="mt-4">
                        <div className="flex h-36 items-end gap-1 border-b border-slate-200 pb-1">
                            {report.kiosk_usage_by_hour.map((bucket) => {
                                const heightPct =
                                    bucket.total_events > 0
                                        ? Math.max(8, Math.round((bucket.total_events / maxHourlyEvents) * 100))
                                        : 2;
                                return (
                                    <div
                                        key={bucket.hour}
                                        title={`${bucket.hour_label}: ${bucket.total_events} events (${bucket.searches} searches, ${bucket.routes} routes, ${bucket.qr_sessions} QR)`}
                                        className="flex flex-1 flex-col items-center justify-end"
                                    >
                                        <div
                                            className={`w-full rounded-t transition-all ${
                                                bucket.total_events > 0 ? 'bg-brand-600 hover:bg-brand-700' : 'bg-slate-200'
                                            }`}
                                            style={{ height: `${heightPct}%` }}
                                        />
                                    </div>
                                );
                            })}
                        </div>
                        <div className="mt-1 flex justify-between text-[10px] font-medium text-slate-400">
                            <span>00:00</span>
                            <span>06:00</span>
                            <span>12:00</span>
                            <span>18:00</span>
                            <span>23:00</span>
                        </div>
                    </div>

                    {/* Active Kiosk Breakdown Table */}
                    {report.kiosk_totals.length > 0 && (
                        <div className="mt-4 overflow-x-auto rounded-xl border border-slate-200">
                            <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                                <thead className="bg-brand-50 text-[11px] uppercase text-brand-800">
                                    <tr>
                                        <th className="px-3 py-2.5 font-semibold">Kiosk</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Searches</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Routes</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">QR Sessions</th>
                                        <th className="px-3 py-2.5 font-semibold text-right">Total</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 bg-white">
                                    {report.kiosk_totals.map((kiosk) => (
                                        <tr key={kiosk.kiosk_id} className="even:bg-brand-50/35 hover:bg-brand-50/60">
                                            <td className="px-3 py-2.5">
                                                <div className="font-semibold text-slate-900">
                                                    {kiosk.code} &mdash; {kiosk.name}
                                                </div>
                                                <div className="text-[10px] text-slate-400">{kiosk.location_label}</div>
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-slate-700">{kiosk.searches}</td>
                                            <td className="px-3 py-2.5 text-right text-slate-700">{kiosk.routes}</td>
                                            <td className="px-3 py-2.5 text-right text-slate-700">{kiosk.qr_sessions}</td>
                                            <td className="px-3 py-2.5 text-right font-bold text-brand-900">
                                                {kiosk.total_events}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 className="text-base font-bold text-slate-900">6. QR Session Counts by End Reason</h2>
                    <p className="mt-0.5 text-xs text-slate-500">
                        Includes explicit End Session taps, automatic 8-hour expirations, and active sessions.
                    </p>

                    <div className="mt-3 rounded-xl border border-brand-100 bg-brand-50/60 px-3.5 py-2.5 text-xs">
                        <div className="flex items-center justify-between">
                            <span className="text-slate-700">Total QR Sessions (filtered)</span>
                            <span className="font-bold text-brand-900">{qrEnd.total}</span>
                        </div>
                        <div className="mt-1 flex items-center justify-between text-[11px] text-slate-600">
                            <span>Avg. manually confirmed steps</span>
                            <span className="font-semibold text-slate-900">{qrEnd.avg_confirmed_steps}</span>
                        </div>
                    </div>

                    <div className="mt-4 space-y-3">
                        {REASON_LABELS.map((item) => {
                            const count = qrEnd.counts[item.key];
                            const share = qrEnd.shares[item.key];
                            return (
                                <div key={item.key}>
                                    <div className="flex items-center justify-between text-xs">
                                        <span className={`rounded-full px-2.5 py-0.5 text-[10px] font-bold ${item.badgeClass}`}>
                                            {item.label}
                                        </span>
                                        <span className="font-semibold text-slate-900">
                                            {count} <span className="text-slate-400">({share}%)</span>
                                        </span>
                                    </div>
                                    <div className="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                                        <div
                                            className={`h-full rounded-full ${item.barClass}`}
                                            style={{ width: `${Math.min(100, share)}%` }}
                                        />
                                    </div>
                                </div>
                            );
                        })}
                    </div>

                    <div className="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-[11px] text-slate-600">
                        <div className="font-semibold text-slate-800">Real vs. Test QR Breakdown</div>
                        <div className="mt-1">
                            Real: {qrEnd.real_vs_test.real.user_ended} ended · {qrEnd.real_vs_test.real.expired} expired ·{' '}
                            {qrEnd.real_vs_test.real.active} active
                        </div>
                        <div className="mt-0.5 text-amber-800">
                            Test: {qrEnd.real_vs_test.test.user_ended} ended · {qrEnd.real_vs_test.test.expired} expired ·{' '}
                            {qrEnd.real_vs_test.test.active} active
                        </div>
                    </div>
                </section>
            </div>
        </div>
    );
}
