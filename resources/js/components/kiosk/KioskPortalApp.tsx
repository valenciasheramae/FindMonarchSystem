import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    extractPublicApiFailure,
    publicApi,
    type PublicApiFailure,
    type PublicMapCanvasResponse,
    type PublicPortalBootstrap,
    type PublicRoomResult,
    type PublicRouteResult,
    type QrSessionCreateResponse,
} from '../../lib/publicApi';
import type { RoomRecord } from '../../types/campusMap';
import { FloorPlanViewer } from '../FloorPlanViewer';
import { QrHandoffModal } from '../public/QrHandoffModal';
import { RouteNavigator } from '../public/RouteNavigator';

interface KioskPortalAppProps {
    bootstrap: PublicPortalBootstrap;
}

const IDLE_PROMPT_DELAY_MS = 75_000;
const COUNTDOWN_SECONDS = 15;

const QUICK_TILES = [
    { label: 'School Clinic', query: 'CLINIC', badge: 'Health' },
    { label: 'Monarchs Park', query: 'MONARCHS PARK', badge: 'Outdoor' },
    { label: 'Registrar', query: 'REGISTRAR', badge: 'Admin' },
    { label: 'Accounting / Finance', query: 'ACCOUNTING', badge: 'Admin' },
    { label: 'OSAD', query: 'OFFICE OF THE STUDENT AFFAIRS', badge: 'Student' },
    { label: 'Restrooms (CR)', query: 'Restroom', badge: 'Facilities' },
    { label: 'College Library', query: 'LIBRARY', badge: 'Library' },
    { label: 'Luxembourg Hall', query: 'HALL AREA', badge: 'Events' },
];

export const KioskPortalApp: React.FC<KioskPortalAppProps> = ({ bootstrap }) => {
    const previewDraft = bootstrap.is_preview;
    const draftVersionId = bootstrap.is_preview ? bootstrap.map_version?.id ?? null : null;
    const activeKiosk = bootstrap.active_kiosk;

    const previewQuerySuffix =
        previewDraft && draftVersionId
            ? `?preview_draft=1&draft_version_id=${draftVersionId}`
            : '';

    const [query, setQuery] = useState('');
    const [selectedBuilding, setSelectedBuilding] = useState('');
    const [routeMode, setRouteMode] = useState<'standard' | 'accessible'>('standard');
    const [rooms, setRooms] = useState<PublicRoomResult[]>([]);
    const [selectedDetailRoom, setSelectedDetailRoom] = useState<PublicRoomResult | null>(null);
    const [destinations, setDestinations] = useState<PublicRoomResult[]>([]);
    const [activeRoute, setActiveRoute] = useState<PublicRouteResult | null>(null);
    const [routeFailure, setRouteFailure] = useState<PublicApiFailure | null>(null);
    const [currentStepIndex, setCurrentStepIndex] = useState(0);
    const [confirmedSteps, setConfirmedSteps] = useState<number[]>([]);
    const [qrSession, setQrSession] = useState<QrSessionCreateResponse | null>(null);
    const [busyRoute, setBusyRoute] = useState(false);

    // Interactive Browse Canvas state (Campus Overview + Building/Floor explorer)
    const [browseScope, setBrowseScope] = useState<'overview' | 'floor'>('overview');
    const [browseBuildingId, setBrowseBuildingId] = useState<number | null>(
        activeKiosk?.building_id ?? bootstrap.buildings.find((b) => b.has_indoor_plans)?.id ?? null,
    );
    const [browseFloorId, setBrowseFloorId] = useState<number | null>(null);
    const [browseCanvas, setBrowseCanvas] = useState<PublicMapCanvasResponse | null>(null);
    const [browseHighlightRoomId, setBrowseHighlightRoomId] = useState<number | null>(null);
    const [loadingCanvas, setLoadingCanvas] = useState(false);

    // Inactivity countdown state: 75s idle -> 15s countdown -> 90s reset
    const [countdownSeconds, setCountdownSeconds] = useState<number | null>(null);
    const countdownRef = useRef<number | null>(null);
    const promptTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
    const countdownIntervalRef = useRef<ReturnType<typeof setInterval> | null>(null);

    countdownRef.current = countdownSeconds;

    const allFloors = bootstrap.floors ?? [];
    const indoorBuildings = useMemo(
        () => bootstrap.buildings.filter((b) => b.has_indoor_plans),
        [bootstrap.buildings],
    );
    const selectedBuildingFloors = useMemo(
        () => allFloors.filter((f) => f.building_id === browseBuildingId),
        [allFloors, browseBuildingId],
    );

    const hasSessionActivity = Boolean(
        query.trim() !== '' ||
            selectedBuilding !== '' ||
            routeMode !== 'standard' ||
            selectedDetailRoom !== null ||
            destinations.length > 0 ||
            activeRoute !== null ||
            routeFailure !== null ||
            qrSession !== null ||
            browseScope !== 'overview' ||
            browseHighlightRoomId !== null,
    );

    const handleResetKiosk = useCallback(() => {
        setQuery('');
        setSelectedBuilding('');
        setRouteMode('standard');
        setSelectedDetailRoom(null);
        setDestinations([]);
        setActiveRoute(null);
        setRouteFailure(null);
        setCurrentStepIndex(0);
        setConfirmedSteps([]);
        setQrSession(null);
        setBrowseScope('overview');
        setBrowseFloorId(null);
        setBrowseHighlightRoomId(null);
        setCountdownSeconds(null);
    }, []);

    const clearIdleTimers = useCallback(() => {
        if (promptTimerRef.current) {
            clearTimeout(promptTimerRef.current);
            promptTimerRef.current = null;
        }
        if (countdownIntervalRef.current) {
            clearInterval(countdownIntervalRef.current);
            countdownIntervalRef.current = null;
        }
    }, []);

    const armIdleTimer = useCallback(() => {
        if (!activeKiosk) return;
        clearIdleTimers();
        setCountdownSeconds(null);

        if (!hasSessionActivity) {
            return;
        }

        promptTimerRef.current = setTimeout(() => {
            setCountdownSeconds(COUNTDOWN_SECONDS);
            countdownIntervalRef.current = setInterval(() => {
                setCountdownSeconds((prev) => {
                    if (prev === null || prev <= 1) {
                        clearIdleTimers();
                        handleResetKiosk();
                        return null;
                    }
                    return prev - 1;
                });
            }, 1000);
        }, IDLE_PROMPT_DELAY_MS);
    }, [activeKiosk, clearIdleTimers, handleResetKiosk, hasSessionActivity]);

    useEffect(() => {
        if (!activeKiosk) return;
        armIdleTimer();

        const events = ['pointerdown', 'keydown', 'touchstart', 'wheel'];
        const onActivity = () => {
            if (countdownRef.current === null) {
                armIdleTimer();
            }
        };
        for (const evt of events) {
            window.addEventListener(evt, onActivity, { passive: true });
        }

        return () => {
            clearIdleTimers();
            for (const evt of events) {
                window.removeEventListener(evt, onActivity);
            }
        };
    }, [activeKiosk, armIdleTimer, clearIdleTimers]);

    // Fetch public search results
    useEffect(() => {
        if (!bootstrap.map_version || !activeKiosk) return;
        let active = true;

        const timer = setTimeout(() => {
            void publicApi
                .searchRooms({
                    q: query,
                    building: selectedBuilding || undefined,
                    kiosk_id: activeKiosk.id,
                    preview_draft: previewDraft,
                    draft_version_id: draftVersionId,
                    log: query.trim().length >= 2,
                })
                .then((list) => {
                    if (active) setRooms(list);
                })
                .catch((err) => {
                    if (active) setRouteFailure(extractPublicApiFailure(err));
                });
        }, 150);

        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [query, selectedBuilding, bootstrap.map_version?.id, activeKiosk?.id, previewDraft, draftVersionId]);

    // Fetch read-only Campus Overview or selected Floor drawing for browsing
    useEffect(() => {
        if (!bootstrap.map_version || !activeKiosk) return;
        let active = true;
        setLoadingCanvas(true);

        void publicApi
            .getMapCanvas({
                scope: browseScope,
                floor_id: browseScope === 'floor' ? browseFloorId : null,
                preview_draft: previewDraft,
                draft_version_id: draftVersionId,
            })
            .then((canvas) => {
                if (active) setBrowseCanvas(canvas);
            })
            .catch(() => {
                if (active) setBrowseCanvas(null);
            })
            .finally(() => {
                if (active) setLoadingCanvas(false);
            });

        return () => {
            active = false;
        };
    }, [bootstrap.map_version?.id, activeKiosk?.id, browseScope, browseFloorId, previewDraft, draftVersionId]);

    const duplicateNameCounts = useMemo(() => {
        const counts = new Map<string, number>();
        for (const r of rooms) {
            const key = r.name.trim().toLowerCase();
            counts.set(key, (counts.get(key) ?? 0) + 1);
        }
        return counts;
    }, [rooms]);

    const calculateFromKiosk = async (nextStops: PublicRoomResult[], nextMode: 'standard' | 'accessible') => {
        if (!activeKiosk || nextStops.length === 0) {
            setActiveRoute(null);
            setRouteFailure(null);
            return;
        }
        setBusyRoute(true);
        setRouteFailure(null);
        setSelectedDetailRoom(null);
        try {
            const res = await publicApi.calculateRoute({
                origin_node_id: activeKiosk.assigned_node_id,
                destination_room_ids: nextStops.map((s) => s.id),
                route_mode: nextMode,
                kiosk_id: activeKiosk.id,
                preview_draft: previewDraft,
                draft_version_id: draftVersionId,
            });
            setActiveRoute(res);
            setCurrentStepIndex(0);
            setConfirmedSteps([]);
        } catch (err) {
            setRouteFailure(extractPublicApiFailure(err));
            setActiveRoute(null);
        } finally {
            setBusyRoute(false);
        }
    };

    const handleMoveStop = (index: number, delta: -1 | 1) => {
        const target = index + delta;
        if (target < 0 || target >= destinations.length) return;
        const copy = [...destinations];
        [copy[index], copy[target]] = [copy[target], copy[index]];
        setDestinations(copy);
        void calculateFromKiosk(copy, routeMode);
    };

    const handleApplyNearestFirst = () => {
        const recIds = activeRoute?.multi_destination?.nearest_first_recommendation.room_ids ?? [];
        if (recIds.length === 0) return;
        const mapById = new Map(destinations.map((d) => [d.id, d]));
        const reordered = recIds.map((id) => mapById.get(id)).filter((d): d is PublicRoomResult => Boolean(d));
        if (reordered.length === destinations.length) {
            setDestinations(reordered);
            void calculateFromKiosk(reordered, routeMode);
        }
    };

    const handleLaunchQr = async () => {
        if (!activeKiosk || destinations.length === 0) return;
        setBusyRoute(true);
        setRouteFailure(null);
        try {
            const res = await publicApi.createQrSession({
                origin_node_id: activeKiosk.assigned_node_id,
                destination_room_ids: destinations.map((d) => d.id),
                route_mode: routeMode,
                kiosk_id: activeKiosk.id,
                preview_draft: previewDraft,
                draft_version_id: draftVersionId,
            });
            setQrSession(res);
        } catch (err) {
            setRouteFailure(extractPublicApiFailure(err));
        } finally {
            setBusyRoute(false);
        }
    };

    const handlePreviewRoomOnPlan = (room: PublicRoomResult) => {
        setActiveRoute(null);
        setRouteFailure(null);
        setSelectedDetailRoom(null);
        if (room.floor_id) {
            setBrowseBuildingId(room.building_id);
            setBrowseFloorId(room.floor_id);
            setBrowseScope('floor');
        } else {
            setBrowseFloorId(null);
            setBrowseScope('overview');
        }
        setBrowseHighlightRoomId(room.id);
    };

    const handleMapRoomTap = (room: RoomRecord) => {
        const matched = rooms.find((r) => r.id === room.id);
        if (matched) {
            setSelectedDetailRoom(matched);
            return;
        }
        const bldg = bootstrap.buildings.find((b) => b.id === room.building_id);
        const floor = allFloors.find((f) => f.id === room.floor_id);
        setSelectedDetailRoom({
            id: room.id,
            name: room.name,
            room_number: room.room_number,
            category: room.category,
            building_id: room.building_id,
            building_code: bldg?.code ?? '',
            building_name: bldg?.name ?? 'Campus',
            floor_id: room.floor_id,
            floor_name: floor?.display_name ?? 'Campus Outdoors',
            floor_level_order: floor?.level_order ?? 0,
            has_indoor_plans: bldg?.has_indoor_plans ?? false,
            primary_node_id: room.primary_node_id,
            can_route: room.primary_node_id !== null,
            aliases_json: room.aliases_json ?? [],
            area_sqm: room.area_sqm !== null ? Number(room.area_sqm) : null,
            hotspot_x: room.hotspot_x !== null ? Number(room.hotspot_x) : null,
            hotspot_y: room.hotspot_y !== null ? Number(room.hotspot_y) : null,
            hotspot_polygon_json: room.hotspot_polygon_json,
        });
    };

    if (!bootstrap.map_version) {
        return (
            <div className="mx-auto max-w-3xl px-4 py-12 text-center">
                <div className="space-y-4 rounded-2xl border-2 border-slate-300 bg-white p-8 shadow-sm">
                    <h1 className="text-2xl font-extrabold text-slate-900">FindMonarchs Kiosk Terminal</h1>
                    <p className="text-sm font-medium text-slate-700">
                        The campus directory map is currently offline for verification. Please ask a staff member at
                        the lobby information desk for directions.
                    </p>
                </div>
            </div>
        );
    }

    // Station Launcher Screen (/kiosk) — only rendered when no specific station code is locked
    if (!activeKiosk) {
        return (
            <div className="mx-auto max-w-5xl space-y-6 px-4 py-8">
                <header className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-6 py-4 shadow-sm">
                    <div>
                        <h1 className="text-2xl font-extrabold text-slate-900">Select Physical Kiosk Station</h1>
                        <p className="text-xs text-slate-600">
                            {previewDraft
                                ? `Draft Preview — v${bootstrap.map_version.version_number}`
                                : `Published Map v${bootstrap.map_version.version_number}`}{' '}
                            · Touch a kiosk station to launch fullscreen campus navigation.
                        </p>
                    </div>
                    <a
                        href={`/${previewQuerySuffix}`}
                        className="rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50"
                    >
                        ← Public Search Directory
                    </a>
                </header>

                {bootstrap.kiosks.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center text-sm text-slate-600">
                        No active verified kiosks are configured for this map version yet.
                    </div>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        {bootstrap.kiosks.map((k) => (
                            <a
                                key={k.id}
                                href={`/kiosk/${encodeURIComponent(k.code)}${previewQuerySuffix}`}
                                className="flex flex-col justify-between rounded-2xl border-2 border-slate-200 bg-white p-5 shadow-sm transition hover:border-sky-600 hover:shadow-md"
                            >
                                <div>
                                    <span className="inline-block rounded bg-sky-100 px-2 py-0.5 font-mono text-xs font-bold text-sky-900">
                                        {k.code}
                                    </span>
                                    <h2 className="mt-2 text-lg font-bold text-slate-900">{k.name}</h2>
                                    <p className="mt-1 text-xs font-medium text-slate-600">
                                        {k.building_name} · {k.floor_name}
                                    </p>
                                </div>
                                <div className="mt-4 text-xs font-bold text-sky-700">Launch Kiosk Touch UI →</div>
                            </a>
                        ))}
                    </div>
                )}
            </div>
        );
    }

    const youAreHereBrowseNodeId =
        browseCanvas?.is_overview
            ? activeKiosk.overview_node_id ?? null
            : browseCanvas?.floor_record.id === activeKiosk.floor_id
              ? activeKiosk.assigned_node_id
              : null;

    // Station-Locked High-Contrast Touch UI (/kiosk/{code}) — Zero admin controls
    return (
        <div className="mx-auto max-w-[1600px] space-y-3 px-4 py-3">
            {/* Fixed "YOU ARE HERE" High-Contrast Touch Header */}
            <header className="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-slate-950 px-5 py-3.5 text-white shadow-md">
                <div className="space-y-0.5">
                    <div className="flex flex-wrap items-center gap-2 text-xs font-extrabold uppercase tracking-wider text-amber-300">
                        <span className="rounded bg-pink-600 px-2 py-0.5 text-white">★ YOU ARE HERE</span>
                        <span>{activeKiosk.code}</span>
                        {previewDraft && (
                            <span className="rounded bg-amber-400 px-2 py-0.5 text-[10px] text-slate-950">
                                DRAFT PREVIEW
                            </span>
                        )}
                    </div>
                    <h1 className="text-xl font-extrabold">{activeKiosk.name}</h1>
                    <p className="text-xs font-medium text-slate-300">
                        {activeKiosk.building_name} — {activeKiosk.floor_name} · Resets after 90s inactivity
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={() => {
                            const nextMode = routeMode === 'accessible' ? 'standard' : 'accessible';
                            setRouteMode(nextMode);
                            if (destinations.length > 0) {
                                void calculateFromKiosk(destinations, nextMode);
                            }
                        }}
                        className={`min-h-12 rounded-xl px-5 py-2 text-sm font-extrabold transition ${
                            routeMode === 'accessible'
                                ? 'bg-emerald-400 text-slate-950 shadow-sm'
                                : 'border-2 border-slate-500 bg-slate-800 text-white hover:bg-slate-700'
                        }`}
                    >
                        {routeMode === 'accessible' ? 'Wheelchair Accessible: ON ✓' : 'Wheelchair Route: OFF'}
                    </button>

                    <button
                        type="button"
                        onClick={handleResetKiosk}
                        className="min-h-12 rounded-xl bg-amber-400 px-5 py-2 text-sm font-extrabold text-slate-950 hover:bg-amber-300"
                    >
                        Reset / Start Over
                    </button>
                </div>
            </header>

            <div className="grid gap-4 lg:grid-cols-[440px_minmax(0,1fr)]">
                {/* Left Search, Suggestions, Multi-Stop Basket & Results Dock */}
                <aside className="space-y-3 rounded-2xl border-2 border-slate-300 bg-white p-4 shadow-sm">
                    <div className="flex items-center gap-2">
                        <input
                            type="search"
                            placeholder="Search room #, office, alias, restroom, Clinic..."
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            className="min-h-12 flex-1 rounded-xl border-2 border-slate-400 px-4 text-base font-semibold text-slate-950 focus:border-sky-700 focus:outline-none"
                        />
                        {query !== '' && (
                            <button
                                type="button"
                                onClick={() => setQuery('')}
                                className="min-h-12 rounded-xl border-2 border-slate-300 px-3 text-xs font-extrabold text-slate-800 hover:bg-slate-100"
                            >
                                Clear
                            </button>
                        )}
                    </div>

                    {/* Quick Tap Campus Shortcuts */}
                    {query.trim() === '' && selectedBuilding === '' && (
                        <div className="space-y-1.5">
                            <div className="text-[11px] font-extrabold uppercase tracking-wider text-slate-600">
                                Quick Campus Destinations
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                {QUICK_TILES.map((tile) => (
                                    <button
                                        key={tile.label}
                                        type="button"
                                        onClick={() => setQuery(tile.query)}
                                        className="min-h-12 rounded-xl border-2 border-slate-200 bg-slate-50 px-3 py-2 text-left transition hover:border-sky-600 hover:bg-sky-50"
                                    >
                                        <div className="text-[10px] font-extrabold uppercase text-sky-800">{tile.badge}</div>
                                        <div className="text-xs font-extrabold text-slate-950">{tile.label}</div>
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Building Filter Chips */}
                    <div className="flex flex-wrap gap-1.5">
                        <button
                            type="button"
                            onClick={() => setSelectedBuilding('')}
                            className={`min-h-10 rounded-full px-3.5 text-xs font-extrabold ${
                                selectedBuilding === ''
                                    ? 'bg-slate-950 text-white'
                                    : 'border border-slate-300 bg-slate-100 text-slate-800'
                            }`}
                        >
                            All Buildings
                        </button>
                        {bootstrap.buildings.map((b) => (
                            <button
                                key={b.code}
                                type="button"
                                onClick={() => setSelectedBuilding(b.code)}
                                className={`min-h-10 rounded-full px-3.5 text-xs font-extrabold ${
                                    selectedBuilding === b.code
                                        ? 'bg-sky-700 text-white'
                                        : 'border border-slate-300 bg-slate-100 text-slate-800'
                                }`}
                            >
                                {b.name}
                            </button>
                        ))}
                    </div>

                    {/* Multi-Stop Basket with Up/Down Reorder + Remove + Nearest-First Apply */}
                    {destinations.length > 0 && (
                        <div className="space-y-2 rounded-xl border-2 border-emerald-400 bg-emerald-50 p-3">
                            <div className="flex items-center justify-between text-xs font-extrabold text-emerald-950">
                                <span>Selected Stops ({destinations.length})</span>
                                <span className="uppercase">{routeMode}</span>
                            </div>

                            {destinations.map((dest, idx) => (
                                <div
                                    key={dest.id}
                                    className="flex items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-white px-3 py-2 text-xs font-bold text-slate-950"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="truncate">
                                            {idx + 1}. {dest.name}
                                        </div>
                                        <div className="text-[11px] font-semibold text-sky-900">
                                            {dest.building_name} · {dest.floor_name}
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-1">
                                        {destinations.length > 1 && (
                                            <>
                                                <button
                                                    type="button"
                                                    disabled={busyRoute || idx === 0}
                                                    onClick={() => handleMoveStop(idx, -1)}
                                                    aria-label={`Move ${dest.name} up`}
                                                    className="min-h-10 rounded-lg border border-slate-300 bg-slate-100 px-2.5 font-extrabold text-slate-900 disabled:opacity-35"
                                                >
                                                    ↑
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={busyRoute || idx === destinations.length - 1}
                                                    onClick={() => handleMoveStop(idx, 1)}
                                                    aria-label={`Move ${dest.name} down`}
                                                    className="min-h-10 rounded-lg border border-slate-300 bg-slate-100 px-2.5 font-extrabold text-slate-900 disabled:opacity-35"
                                                >
                                                    ↓
                                                </button>
                                            </>
                                        )}
                                        <button
                                            type="button"
                                            disabled={busyRoute}
                                            onClick={() => {
                                                const next = destinations.filter((d) => d.id !== dest.id);
                                                setDestinations(next);
                                                void calculateFromKiosk(next, routeMode);
                                            }}
                                            className="min-h-10 rounded-lg bg-rose-100 px-2.5 font-extrabold text-rose-900 hover:bg-rose-200"
                                        >
                                            Remove
                                        </button>
                                    </div>
                                </div>
                            ))}

                            {activeRoute?.multi_destination?.nearest_first_recommendation.differs_from_user_order && (
                                <div className="space-y-1.5 rounded-lg border border-sky-300 bg-sky-50 p-2.5 text-xs text-sky-950">
                                    <div className="font-extrabold">
                                        Nearest-First Suggestion (saves ~
                                        {activeRoute.multi_destination.nearest_first_recommendation.estimated_savings_meters.toFixed(
                                            1,
                                        )}
                                        m):
                                    </div>
                                    <div className="font-semibold">
                                        {activeRoute.multi_destination.nearest_first_recommendation.room_names.join(
                                            ' → ',
                                        )}
                                    </div>
                                    <div className="text-[11px] text-slate-700">
                                        {activeRoute.multi_destination.nearest_first_recommendation.note}
                                    </div>
                                    <button
                                        type="button"
                                        disabled={busyRoute}
                                        onClick={handleApplyNearestFirst}
                                        className="min-h-10 w-full rounded-lg bg-sky-700 px-3 text-xs font-extrabold text-white hover:bg-sky-800"
                                    >
                                        Apply Nearest-First Order
                                    </button>
                                </div>
                            )}
                        </div>
                    )}

                    {/* Search Results, Duplicate Prompt, & No-Result Suggestions */}
                    <div className="max-h-[420px] space-y-2 overflow-y-auto pr-1">
                        {rooms.length === 0 ? (
                            <div className="space-y-3 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50 p-4 text-center">
                                <div className="text-sm font-extrabold text-slate-900">
                                    No public room matched "{query.trim() || 'this filter'}".
                                </div>
                                <p className="text-xs font-medium text-slate-600">
                                    Staff-only areas are excluded from public navigation. Try clearing your building
                                    filter or tap a suggested destination below:
                                </p>
                                <div className="flex flex-wrap justify-center gap-1.5">
                                    {selectedBuilding !== '' && (
                                        <button
                                            type="button"
                                            onClick={() => setSelectedBuilding('')}
                                            className="min-h-10 rounded-lg bg-slate-900 px-3 text-xs font-extrabold text-white"
                                        >
                                            Search All Buildings
                                        </button>
                                    )}
                                    {QUICK_TILES.slice(0, 4).map((t) => (
                                        <button
                                            key={t.label}
                                            type="button"
                                            onClick={() => {
                                                setSelectedBuilding('');
                                                setQuery(t.query);
                                            }}
                                            className="min-h-10 rounded-lg border border-slate-300 bg-white px-3 text-xs font-bold text-slate-900 hover:bg-sky-50"
                                        >
                                            {t.label}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        ) : (
                            rooms.map((room) => {
                                const dupCount = duplicateNameCounts.get(room.name.trim().toLowerCase()) ?? 1;
                                const isDuplicate = dupCount > 1;

                                return (
                                    <div
                                        key={room.id}
                                        className={`flex items-center justify-between gap-2 rounded-xl border-2 p-3 ${
                                            selectedDetailRoom?.id === room.id
                                                ? 'border-sky-600 bg-sky-50'
                                                : 'border-slate-200 bg-white'
                                        }`}
                                    >
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="text-sm font-extrabold text-slate-950">
                                                    {room.name}
                                                </span>
                                                {isDuplicate && (
                                                    <span className="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-extrabold text-amber-950">
                                                        Choose Building & Floor ({dupCount} matches)
                                                    </span>
                                                )}
                                            </div>
                                            <div className="text-xs font-bold text-sky-900">
                                                {room.building_name} · {room.floor_name}
                                            </div>
                                            {room.aliases_json.length > 0 && (
                                                <div className="truncate text-[11px] font-medium text-slate-600">
                                                    Aliases: {room.aliases_json.join(', ')}
                                                </div>
                                            )}
                                            {!room.can_route && (
                                                <div className="text-[11px] font-bold text-amber-800">
                                                    Doorway not mapped on drawing
                                                </div>
                                            )}
                                        </div>

                                        <div className="flex shrink-0 gap-1.5">
                                            <button
                                                type="button"
                                                onClick={() => setSelectedDetailRoom(room)}
                                                className="min-h-11 rounded-xl border-2 border-slate-300 bg-slate-50 px-3 text-xs font-extrabold text-slate-900 hover:bg-slate-100"
                                            >
                                                Details
                                            </button>
                                            {room.can_route && (
                                                <>
                                                    <button
                                                        type="button"
                                                        disabled={busyRoute}
                                                        onClick={() => {
                                                            const next = [room];
                                                            setDestinations(next);
                                                            void calculateFromKiosk(next, routeMode);
                                                        }}
                                                        className="min-h-11 rounded-xl bg-sky-700 px-4 text-xs font-extrabold text-white hover:bg-sky-800"
                                                    >
                                                        Go
                                                    </button>
                                                    {destinations.length > 0 && (
                                                        <button
                                                            type="button"
                                                            disabled={busyRoute}
                                                            onClick={() => {
                                                                if (destinations.some((d) => d.id === room.id)) return;
                                                                const next = [...destinations, room];
                                                                setDestinations(next);
                                                                void calculateFromKiosk(next, routeMode);
                                                            }}
                                                            className="min-h-11 rounded-xl border-2 border-emerald-600 px-3 text-xs font-extrabold text-emerald-900 hover:bg-emerald-50"
                                                        >
                                                            + Stop
                                                        </button>
                                                    )}
                                                </>
                                            )}
                                        </div>
                                    </div>
                                );
                            })
                        )}
                    </div>
                </aside>

                {/* Right Stage: Destination Detail -> Diagnostic Failure -> Route Navigator -> Browse Overview/Floors */}
                <main className="min-w-0 space-y-3">
                    {routeFailure && (
                        <div className="space-y-3 rounded-2xl border-2 border-rose-500 bg-rose-50 p-5 shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="rounded bg-rose-700 px-2.5 py-1 text-xs font-extrabold uppercase tracking-wider text-white">
                                    {routeFailure.error_code ?? 'ROUTE UNAVAILABLE'}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setRouteFailure(null)}
                                    className="min-h-10 rounded-lg border border-rose-300 bg-white px-3 text-xs font-bold text-rose-900"
                                >
                                    Dismiss
                                </button>
                            </div>
                            <p className="text-sm font-extrabold text-rose-950">{routeFailure.message}</p>

                            {routeFailure.blocking_links && routeFailure.blocking_links.length > 0 && (
                                <div className="space-y-1 rounded-xl border border-rose-300 bg-white p-3 text-xs text-slate-900">
                                    <div className="font-extrabold text-rose-900">Blocking Link(s) Identified:</div>
                                    {routeFailure.blocking_links.map((b) => (
                                        <div key={`${b.edge_id}-${b.blocking_reason}`} className="font-mono text-[11px]">
                                            • Edge #{b.edge_id}: {b.from_label} → {b.to_label} [{b.edge_type} /{' '}
                                            {b.blocking_reason}] ({b.source_reference})
                                        </div>
                                    ))}
                                </div>
                            )}

                            {routeFailure.accessible_alternative_hint && routeMode === 'accessible' && (
                                <button
                                    type="button"
                                    disabled={busyRoute}
                                    onClick={() => {
                                        setRouteMode('standard');
                                        void calculateFromKiosk(destinations, 'standard');
                                    }}
                                    className="min-h-12 rounded-xl bg-slate-950 px-5 text-sm font-extrabold text-white hover:bg-slate-800"
                                >
                                    Switch to Standard Walking Route (Uses Stairs)
                                </button>
                            )}
                        </div>
                    )}

                    {selectedDetailRoom ? (
                        <div className="space-y-5 rounded-2xl border-2 border-slate-300 bg-white p-6 shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-3">
                                <span className="rounded bg-sky-100 px-2.5 py-1 text-xs font-extrabold uppercase text-sky-900">
                                    Destination Detail · {selectedDetailRoom.category}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setSelectedDetailRoom(null)}
                                    className="min-h-11 rounded-xl border-2 border-slate-300 px-4 text-xs font-extrabold text-slate-800 hover:bg-slate-100"
                                >
                                    ← Back to Map Browser
                                </button>
                            </div>

                            <div className="space-y-2">
                                <h2 className="text-2xl font-extrabold text-slate-950">
                                    {selectedDetailRoom.name}
                                    {selectedDetailRoom.room_number &&
                                    !selectedDetailRoom.name.includes(selectedDetailRoom.room_number)
                                        ? ` (${selectedDetailRoom.room_number})`
                                        : ''}
                                </h2>
                                <p className="text-base font-bold text-sky-900">
                                    {selectedDetailRoom.building_name} — {selectedDetailRoom.floor_name}
                                </p>
                                <div className="flex flex-wrap gap-3 text-xs font-semibold text-slate-700">
                                    {selectedDetailRoom.area_sqm !== null && (
                                        <span className="rounded bg-slate-100 px-2.5 py-1">
                                            Area: {selectedDetailRoom.area_sqm} sqm
                                        </span>
                                    )}
                                    <span className="rounded bg-slate-100 px-2.5 py-1">
                                        {selectedDetailRoom.can_route
                                            ? 'Doorway routing enabled'
                                            : 'Doorway not mapped on drawing'}
                                    </span>
                                    {selectedDetailRoom.aliases_json.length > 0 && (
                                        <span className="rounded bg-slate-100 px-2.5 py-1">
                                            Aliases: {selectedDetailRoom.aliases_json.join(', ')}
                                        </span>
                                    )}
                                </div>
                            </div>

                            {/* High-Contrast Standard vs Accessible Mode Choice */}
                            <div className="space-y-2">
                                <div className="text-xs font-extrabold uppercase tracking-wider text-slate-600">
                                    Select Route Mode
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <button
                                        type="button"
                                        onClick={() => setRouteMode('standard')}
                                        className={`min-h-16 rounded-2xl border-2 p-4 text-left transition ${
                                            routeMode === 'standard'
                                                ? 'border-sky-700 bg-sky-50 text-sky-950 shadow-sm'
                                                : 'border-slate-300 bg-white text-slate-800'
                                        }`}
                                    >
                                        <div className="text-sm font-extrabold">Standard Walking</div>
                                        <div className="mt-0.5 text-xs font-medium text-slate-600">
                                            Fastest path across corridors, ramps, elevators, and stairs.
                                        </div>
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setRouteMode('accessible')}
                                        className={`min-h-16 rounded-2xl border-2 p-4 text-left transition ${
                                            routeMode === 'accessible'
                                                ? 'border-emerald-700 bg-emerald-50 text-emerald-950 shadow-sm'
                                                : 'border-slate-300 bg-white text-slate-800'
                                        }`}
                                    >
                                        <div className="text-sm font-extrabold">Wheelchair Accessible</div>
                                        <div className="mt-0.5 text-xs font-medium text-slate-600">
                                            Zero stairs — strictly uses verified step-free routes.
                                        </div>
                                    </button>
                                </div>
                            </div>

                            <div className="flex flex-wrap gap-3 pt-2">
                                {selectedDetailRoom.can_route && (
                                    <>
                                        <button
                                            type="button"
                                            disabled={busyRoute}
                                            onClick={() => {
                                                const next = [selectedDetailRoom];
                                                setDestinations(next);
                                                void calculateFromKiosk(next, routeMode);
                                            }}
                                            className="min-h-14 flex-1 rounded-2xl bg-sky-700 px-6 text-base font-extrabold text-white shadow-sm hover:bg-sky-800"
                                        >
                                            Start Route Here
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busyRoute}
                                            onClick={() => {
                                                const exists = destinations.some((d) => d.id === selectedDetailRoom.id);
                                                const next = exists
                                                    ? destinations
                                                    : [...destinations, selectedDetailRoom];
                                                setDestinations(next);
                                                void calculateFromKiosk(next, routeMode);
                                            }}
                                            className="min-h-14 rounded-2xl border-2 border-emerald-700 bg-emerald-50 px-5 text-sm font-extrabold text-emerald-950 hover:bg-emerald-100"
                                        >
                                            + Add to Multi-Stop Route
                                        </button>
                                    </>
                                )}
                                <button
                                    type="button"
                                    onClick={() => handlePreviewRoomOnPlan(selectedDetailRoom)}
                                    className="min-h-14 rounded-2xl border-2 border-slate-300 bg-slate-50 px-5 text-sm font-extrabold text-slate-900 hover:bg-slate-100"
                                >
                                    Preview on Floor Drawing
                                </button>
                            </div>
                        </div>
                    ) : activeRoute ? (
                        <RouteNavigator
                            route={activeRoute}
                            currentStepIndex={currentStepIndex}
                            confirmedSteps={confirmedSteps}
                            onSelectStep={(idx) => setCurrentStepIndex(idx)}
                            onConfirmStep={(idx) => {
                                setConfirmedSteps((prev) => (prev.includes(idx) ? prev : [...prev, idx]));
                                const total = activeRoute.steps?.length ?? 1;
                                if (idx < total - 1) {
                                    setCurrentStepIndex(idx + 1);
                                }
                            }}
                            onOpenQr={handleLaunchQr}
                            touchLarge={true}
                            busy={busyRoute}
                        />
                    ) : (
                        /* Screen 1: Interactive Campus Overview + Building & Floor Explorer */
                        <div className="space-y-3 rounded-2xl border-2 border-slate-300 bg-white p-4 shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setBrowseScope('overview');
                                            setBrowseFloorId(null);
                                            setBrowseHighlightRoomId(null);
                                        }}
                                        className={`min-h-11 rounded-xl px-4 text-xs font-extrabold ${
                                            browseScope === 'overview'
                                                ? 'bg-slate-950 text-white'
                                                : 'border-2 border-slate-300 bg-slate-50 text-slate-900'
                                        }`}
                                    >
                                        Campus Overview (Schematic)
                                    </button>
                                    {activeKiosk.floor_id && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (activeKiosk.building_id) {
                                                    setBrowseBuildingId(activeKiosk.building_id);
                                                }
                                                setBrowseScope('floor');
                                                setBrowseFloorId(activeKiosk.floor_id);
                                                setBrowseHighlightRoomId(null);
                                            }}
                                            className={`min-h-11 rounded-xl px-4 text-xs font-extrabold ${
                                                browseScope === 'floor' && browseFloorId === activeKiosk.floor_id
                                                    ? 'bg-pink-700 text-white'
                                                    : 'border-2 border-pink-300 bg-pink-50 text-pink-950'
                                            }`}
                                        >
                                            ★ My Location ({activeKiosk.floor_name})
                                        </button>
                                    )}
                                </div>

                                <div className="text-xs font-bold text-slate-600">
                                    {loadingCanvas ? 'Loading drawing...' : 'Tap any room on the map to inspect or route'}
                                </div>
                            </div>

                            {/* Building & Building-Named Floor Selector */}
                            <div className="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-2.5">
                                <span className="text-[11px] font-extrabold uppercase text-slate-600">Building:</span>
                                {indoorBuildings.map((b) => {
                                    const active = browseScope === 'floor' && browseBuildingId === b.id;
                                    return (
                                        <button
                                            key={b.id}
                                            type="button"
                                            onClick={() => {
                                                setBrowseBuildingId(b.id);
                                                const firstFloor = allFloors.find((f) => f.building_id === b.id);
                                                if (firstFloor) {
                                                    setBrowseFloorId(firstFloor.id);
                                                    setBrowseScope('floor');
                                                }
                                                setBrowseHighlightRoomId(null);
                                            }}
                                            className={`min-h-9 rounded-lg px-3 text-xs font-extrabold ${
                                                active
                                                    ? 'bg-sky-700 text-white'
                                                    : 'border border-slate-300 bg-white text-slate-900 hover:bg-sky-50'
                                            }`}
                                        >
                                            {b.name}
                                        </button>
                                    );
                                })}
                            </div>

                            {browseScope === 'floor' && selectedBuildingFloors.length > 0 && (
                                <div className="flex flex-wrap items-center gap-1.5">
                                    <span className="text-[11px] font-extrabold uppercase text-slate-600">Floor:</span>
                                    {selectedBuildingFloors.map((fl) => (
                                        <button
                                            key={fl.id}
                                            type="button"
                                            onClick={() => {
                                                setBrowseFloorId(fl.id);
                                                setBrowseHighlightRoomId(null);
                                            }}
                                            className={`min-h-9 rounded-lg px-3 text-xs font-extrabold ${
                                                browseFloorId === fl.id
                                                    ? 'bg-emerald-700 text-white'
                                                    : 'border border-slate-300 bg-white text-slate-800 hover:bg-emerald-50'
                                            }`}
                                        >
                                            {fl.display_name}
                                        </button>
                                    ))}
                                </div>
                            )}

                            <div style={{ minHeight: '500px' }}>
                                <FloorPlanViewer
                                    floor={browseCanvas?.floor_record ?? null}
                                    imageUrl={browseCanvas?.image_url ?? null}
                                    rooms={browseCanvas?.rooms ?? []}
                                    nodes={browseCanvas?.nodes ?? []}
                                    edges={browseCanvas?.edges ?? []}
                                    kiosks={[]}
                                    toolMode="select"
                                    selectedEntity={null}
                                    draftPolygon={[]}
                                    pendingEdgeFromNodeId={null}
                                    calibPointA={null}
                                    calibPointB={null}
                                    highlightedRoomIds={browseHighlightRoomId ? [browseHighlightRoomId] : []}
                                    youAreHereNodeId={youAreHereBrowseNodeId}
                                    showLegend={true}
                                    readOnly={true}
                                    initialLayers={{
                                        rooms: true,
                                        nodes: true,
                                        edges: true,
                                        kiosks: false,
                                        labels: true,
                                        unverifiedHighlight: false,
                                    }}
                                    onSelectEntity={() => {}}
                                    onRoomClick={handleMapRoomTap}
                                    onCanvasClick={() => {}}
                                    onNodeClick={() => {}}
                                    onNodeMove={() => {}}
                                />
                            </div>
                        </div>
                    )}
                </main>
            </div>

            {qrSession && <QrHandoffModal session={qrSession} onClose={() => setQrSession(null)} />}

            {/* High-Contrast Inactivity Countdown Prompt (75s idle -> 15s countdown) */}
            {countdownSeconds !== null && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="idle-countdown-title"
                >
                    <div className="w-full max-w-md space-y-5 rounded-2xl border-4 border-amber-400 bg-white p-7 text-center shadow-2xl">
                        <h2 id="idle-countdown-title" className="text-2xl font-extrabold text-slate-950">
                            Are You Still There?
                        </h2>
                        <p className="text-base font-bold text-slate-800">
                            Clearing kiosk screen selections in{' '}
                            <span className="rounded bg-amber-200 px-2 py-0.5 font-mono text-rose-900">
                                {countdownSeconds}s
                            </span>
                            .
                        </p>
                        <p className="text-xs font-medium text-slate-600">
                            Any QR navigation session already opened on your phone will stay active for 8 hours.
                        </p>
                        <div className="grid grid-cols-2 gap-3 pt-2">
                            <button
                                type="button"
                                onClick={() => armIdleTimer()}
                                className="min-h-14 rounded-2xl bg-sky-700 px-4 text-base font-extrabold text-white hover:bg-sky-800"
                            >
                                I'm Still Here
                            </button>
                            <button
                                type="button"
                                onClick={handleResetKiosk}
                                className="min-h-14 rounded-2xl border-2 border-slate-400 bg-slate-100 px-4 text-sm font-extrabold text-slate-900 hover:bg-slate-200"
                            >
                                Clear Now
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};
