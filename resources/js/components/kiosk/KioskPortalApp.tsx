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
    { label: 'Registrar', query: 'REGISTRAR', badge: 'Admin' },
    { label: 'Accounting / Finance', query: 'ACCOUNTING', badge: 'Finance' },
    { label: 'Library', query: 'LIBRARY', badge: 'Library' },
    { label: 'Clinic', query: 'CLINIC', badge: 'Health' },
    { label: 'Restroom', query: 'Restroom', badge: 'Facilities' },
    { label: 'Mini Theater', query: 'MINI THEATER', badge: 'Events' },
    { label: 'HR Office', query: 'HR OFFICE', badge: 'Admin' },
    { label: 'Monarchs Park', query: 'MONARCHS PARK', badge: 'Outdoor' },
];

const LOWERCASE_WORDS = new Set(['of', 'the', 'and', 'for', 'in', 'on', 'at', 'to', 'a', 'an']);
const ACRONYM_WORDS = new Set(['HR', 'CR', 'OSAD', 'SISC', 'IT', 'PE', 'AV', 'TV', 'ID', 'QR', 'STEM', 'ABM', 'HUMSS']);

function formatDisplayName(value: string): string {
    const trimmed = value.trim();
    if (!trimmed) return '';
    // Keep already mixed-case strings (other than all-caps) intact except clean spacing
    const isAllCaps = trimmed === trimmed.toUpperCase() && /[A-Z]/.test(trimmed);
    if (!isAllCaps) {
        return trimmed;
    }
    return trimmed
        .split(/(\s+|\/|-|\(|\))/)
        .map((part, idx) => {
            if (!/[A-Za-z]/.test(part)) return part;
            const upper = part.toUpperCase();
            if (ACRONYM_WORDS.has(upper)) return upper;
            const lower = part.toLowerCase();
            if (idx > 0 && LOWERCASE_WORDS.has(lower)) return lower;
            return lower.charAt(0).toUpperCase() + lower.slice(1);
        })
        .join('');
}

function formatFloorTabName(floorName: string, buildingName: string): string {
    const rawFloor = floorName.trim();
    const rawBuilding = buildingName.trim();
    if (!rawFloor) return '';
    const escapeRegex = (s: string) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const candidates = [rawBuilding];
    const shortBuilding = rawBuilding.replace(/\s+(building|bldg\.?)$/i, '').trim();
    if (shortBuilding && shortBuilding !== rawBuilding) {
        candidates.push(shortBuilding);
    }

    let stripped = rawFloor;
    for (const candidate of candidates) {
        if (!candidate) continue;
        const re = new RegExp(`^${escapeRegex(candidate)}(?:\\s*[-–—:·/|]\\s*|\\s+)`, 'i');
        if (re.test(stripped)) {
            const next = stripped.replace(re, '').trim();
            if (next) {
                stripped = next;
                break;
            }
        }
    }
    return formatDisplayName(stripped || rawFloor);
}

function KioskTileIcon({ badge }: { badge: string }) {
    const cls = 'h-5 w-5 shrink-0 text-[#5B21B6] lg:h-7 lg:w-7';
    switch (badge) {
        case 'Health':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M12 6v12m6-6H6" />
                    <rect x="3" y="3" width="18" height="18" rx="4" />
                </svg>
            );
        case 'Outdoor':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M12 3l6 8h-3l4 6H5l4-6H6l6-8zm0 14v4" />
                </svg>
            );
        case 'Library':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M4 5.5A2.5 2.5 0 016.5 3H12v18H6.5A2.5 2.5 0 014 18.5v-13zM20 5.5A2.5 2.5 0 0017.5 3H12v18h5.5a2.5 2.5 0 002.5-2.5v-13z" />
                </svg>
            );
        case 'Facilities':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M8 7a2 2 0 110-4 2 2 0 010 4zm8 0a2 2 0 110-4 2 2 0 010 4zM6 21v-5H4l2-6h4l2 6h-2v5m6 0v-4h2l-1.5-7h-3L14 17h2v4" />
                </svg>
            );
        case 'Events':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M3 21h18M5 21V9l7-5 7 5v12M9 21v-6h6v6" />
                </svg>
            );
        case 'Finance':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <rect x="3" y="5" width="18" height="14" rx="3" />
                    <path strokeLinecap="round" strokeLinejoin="round" d="M3 10h18M7 15h4" />
                </svg>
            );
        default:
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M4 21h16M6 21V5a2 2 0 012-2h8a2 2 0 012 2v16M9 7h2m4 0h-2m-4 4h2m4 0h-2m-4 4h2m4 0h-2" />
                </svg>
            );
    }
}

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
    const [roomsForQuery, setRoomsForQuery] = useState<string | null>(null);
    const [selectedDetailRoom, setSelectedDetailRoom] = useState<PublicRoomResult | null>(null);
    const [destinations, setDestinations] = useState<PublicRoomResult[]>([]);
    const [activeRoute, setActiveRoute] = useState<PublicRouteResult | null>(null);
    const [routeFailure, setRouteFailure] = useState<PublicApiFailure | null>(null);
    const [currentStepIndex, setCurrentStepIndex] = useState(0);
    const [confirmedSteps, setConfirmedSteps] = useState<number[]>([]);
    const [qrSession, setQrSession] = useState<QrSessionCreateResponse | null>(null);
    const [busyRoute, setBusyRoute] = useState(false);

    // Building popup UI state (Step 4)
    const [buildingModalOpen, setBuildingModalOpen] = useState(false);
    const [selectedModalFloorId, setSelectedModalFloorId] = useState<number | null>(null);
    const [popupSearch, setPopupSearch] = useState('');
    const routeSearchInputRef = useRef<HTMLInputElement | null>(null);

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

    const popularLocations = useMemo(() => {
        const map = new Map<string, string>();
        if (query.trim() !== '' || selectedBuilding !== '' || rooms.length === 0) {
            return map;
        }
        for (const tile of QUICK_TILES) {
            const q = tile.query.trim().toLowerCase();
            const matches = rooms.filter(
                (r) =>
                    r.name.toLowerCase().includes(q) ||
                    r.aliases_json.some((a) => a.toLowerCase().includes(q)),
            );
            if (matches.length === 0) continue;
            const buildingsSet = new Set(matches.map((m) => m.building_name));
            const floorsSet = new Set(matches.map((m) => m.floor_name));
            if (buildingsSet.size === 1 && floorsSet.size === 1) {
                const first = matches[0];
                map.set(
                    tile.label,
                    first.floor_id
                        ? `${formatDisplayName(first.building_name)} · ${formatDisplayName(first.floor_name)}`
                        : formatDisplayName(first.floor_name),
                );
            } else if (buildingsSet.size === 1) {
                map.set(tile.label, formatDisplayName(matches[0].building_name));
            }
        }
        return map;
    }, [query, selectedBuilding, rooms]);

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
                    if (active) {
                        setRooms(list);
                        setRoomsForQuery(query);
                    }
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
            <div className="mx-auto max-w-3xl px-6 py-16 text-center">
                <div className="space-y-5 rounded-3xl border border-brand-200 bg-white p-10 shadow-lg">
                    <img
                        src="/images/logo.jpg"
                        alt="School Logo"
                        className="mx-auto h-20 w-20 rounded-2xl object-cover shadow-sm"
                    />
                    <h1 className="text-3xl font-extrabold text-brand-900">Campus Map Offline</h1>
                    <p className="text-lg font-medium text-slate-700">
                        Please ask a staff member at the front desk for directions.
                    </p>
                </div>
            </div>
        );
    }

    // Station Launcher Screen (/kiosk) — only rendered when no specific station code is locked
    if (!activeKiosk) {
        return (
            <div className="mx-auto max-w-6xl space-y-6 px-6 py-8">
                <header className="flex flex-wrap items-center justify-between gap-4 rounded-3xl bg-gradient-to-r from-brand-800 via-brand-700 to-brand-600 px-7 py-6 text-white shadow-lg">
                    <div className="flex items-center gap-4">
                        <img
                            src="/images/logo.jpg"
                            alt="School Logo"
                            className="h-16 w-16 rounded-2xl border-2 border-white/30 object-cover shadow-md"
                        />
                        <div>
                            <h1 className="text-2xl font-extrabold tracking-tight sm:text-3xl">
                                Choose Kiosk Station
                            </h1>
                            <p className="text-lg font-medium text-brand-100">
                                Tap your location to start
                            </p>
                        </div>
                    </div>
                    <a
                        href={`/admin/preview/directory${previewQuerySuffix}`}
                        className="inline-flex min-h-14 items-center gap-2 rounded-2xl bg-white/15 px-6 py-3 text-lg font-bold text-white backdrop-blur-xs transition hover:bg-white/25 active:scale-[0.98]"
                    >
                        <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.4} aria-hidden="true">
                            <path strokeLinecap="round" strokeLinejoin="round" d="M15 19l-7-7 7-7" />
                        </svg>
                        <span>Directory</span>
                    </a>
                </header>

                {bootstrap.kiosks.length === 0 ? (
                    <div className="rounded-3xl border-2 border-dashed border-brand-200 bg-white p-12 text-center text-lg font-medium text-slate-600 shadow-sm">
                        No kiosk stations available yet.
                    </div>
                ) : (
                    <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        {bootstrap.kiosks.map((k) => (
                            <a
                                key={k.id}
                                href={`${bootstrap.is_staff_preview ? '/admin/preview/kiosks' : '/kiosk'}/${encodeURIComponent(k.code)}${previewQuerySuffix}`}
                                className="flex min-h-36 flex-col justify-between rounded-3xl border border-brand-200 bg-white p-6 shadow-md transition hover:-translate-y-0.5 hover:border-brand-500 hover:shadow-xl active:scale-[0.98]"
                            >
                                <div>
                                    <div className="flex items-center gap-2 text-brand-700">
                                        <svg className="h-6 w-6 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                            <path strokeLinecap="round" strokeLinejoin="round" d="M12 21s7-5.5 7-11a7 7 0 10-14 0c0 5.5 7 11 7 11z" />
                                            <circle cx="12" cy="10" r="2.5" />
                                        </svg>
                                        <h2 className="text-xl font-extrabold text-brand-900">{k.name}</h2>
                                    </div>
                                    <p className="mt-2 text-lg font-medium text-slate-600">
                                        {k.building_name} · {k.floor_name}
                                    </p>
                                </div>
                                <div className="mt-5 inline-flex items-center gap-2 text-lg font-bold text-brand-700">
                                    <span>Open Map</span>
                                    <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.5} aria-hidden="true">
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M9 5l7 7-7 7" />
                                    </svg>
                                </div>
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

    const isPopupOpen = buildingModalOpen && selectedBuilding !== '';
    const modalBuilding = isPopupOpen
        ? bootstrap.buildings.find((b) => b.code === selectedBuilding) ?? null
        : null;
    const modalFloors = modalBuilding
        ? allFloors
            .filter((f) => f.building_id === modalBuilding.id)
            .sort((a, b) => a.level_order - b.level_order)
        : [];
    const modalBuildingRooms = modalBuilding
        ? rooms.filter((r) => r.building_id === modalBuilding.id)
        : [];
    const effectiveModalFloorId =
        modalFloors.length > 0
            ? modalFloors.some((f) => f.id === selectedModalFloorId)
                ? selectedModalFloorId
                : modalFloors[0].id
            : null;
    const modalVisibleRooms = modalBuildingRooms.filter((r) => {
        if (modalFloors.length > 0 && r.floor_id !== effectiveModalFloorId) {
            return false;
        }
        const term = popupSearch.trim().toLowerCase();
        if (!term) return true;
        return (
            r.name.toLowerCase().includes(term) ||
            (r.room_number?.toLowerCase().includes(term) ?? false) ||
            r.aliases_json.some((a) => a.toLowerCase().includes(term))
        );
    });

    const isSearching = query.trim() !== '' && roomsForQuery !== query;
    const isRouteScreen = Boolean(destinations.length > 0 || busyRoute || activeRoute);
    const showHomeBody = !isRouteScreen;

    // Station-Locked High-Contrast Touch UI (/kiosk/{code}) — Zero admin controls
    return (
        <div className="mx-auto max-w-full space-y-4 overflow-x-hidden px-4 py-4 text-sm lg:max-w-[1600px] lg:space-y-5 lg:px-5 lg:py-5 lg:text-lg">
            {/* Welcome Header */}
            <header className="flex flex-col gap-3 rounded-3xl bg-gradient-to-r from-[#3B0764] via-[#5B21B6] to-[#7C3AED] px-4 py-3.5 text-white shadow-[0_12px_32px_-8px_rgba(91,33,182,0.35)] lg:flex-row lg:items-center lg:justify-between lg:gap-4 lg:px-6 lg:py-5">
                <div className="grid min-w-0 grid-cols-[40px_minmax(0,1fr)] items-center gap-x-3 gap-y-2 lg:flex lg:items-center lg:gap-4">
                    <div className="col-start-1 row-start-1 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white p-1 shadow-md lg:h-20 lg:w-20 lg:rounded-2xl lg:p-1.5">
                        <img
                            src="/images/logo.jpg"
                            alt="School Logo"
                            className="h-full w-full rounded-lg object-cover lg:rounded-xl"
                        />
                    </div>
                    <div className="contents lg:block lg:min-w-0 lg:space-y-1.5">
                        <div className="col-start-2 row-start-1 flex min-w-0 flex-wrap items-center gap-1.5 lg:gap-2">
                            <span className="inline-flex min-w-0 max-w-full items-center gap-1.5 rounded-full bg-[#FBBF24] px-3 py-1 text-xs font-extrabold uppercase tracking-wide text-[#3B0764] shadow-xs lg:px-4 lg:text-sm">
                                <svg className="h-3.5 w-3.5 shrink-0 lg:h-4 lg:w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                    <path d="M12 2a7 7 0 00-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 00-7-7zm0 9.5A2.5 2.5 0 1112 6a2.5 2.5 0 010 5.5z" />
                                </svg>
                                <span className="truncate">
                                    YOU ARE HERE · {formatDisplayName(activeKiosk.building_name)} · {formatFloorTabName(activeKiosk.floor_name, activeKiosk.building_name)}
                                </span>
                            </span>
                            {previewDraft && (
                                <span className="rounded-full bg-white/20 px-2.5 py-0.5 text-xs font-bold uppercase tracking-wide text-white lg:px-3 lg:py-1">
                                    Preview
                                </span>
                            )}
                        </div>
                        <h1 className="col-span-2 row-start-2 break-words text-2xl font-extrabold tracking-tight text-white lg:text-3xl">
                            {isRouteScreen && destinations.length > 0
                                ? `Going to ${destinations.map((d) => formatDisplayName(d.name)).join(' → ')}`
                                : 'Where do you want to go?'}
                        </h1>
                    </div>
                </div>

                <div className="grid w-full grid-cols-2 gap-2.5 lg:flex lg:w-auto lg:flex-wrap lg:items-center lg:gap-3">
                    <button
                        type="button"
                        onClick={() => {
                            const nextMode = routeMode === 'accessible' ? 'standard' : 'accessible';
                            setRouteMode(nextMode);
                            if (destinations.length > 0) {
                                void calculateFromKiosk(destinations, nextMode);
                            }
                        }}
                        className={`inline-flex h-10 min-h-[40px] items-center justify-center gap-2 rounded-xl px-3 text-sm font-extrabold transition active:scale-[0.98] lg:h-auto lg:min-h-[60px] lg:gap-2.5 lg:rounded-2xl lg:px-6 lg:py-3 lg:text-lg ${routeMode === 'accessible'
                            ? 'bg-emerald-400 text-slate-950 shadow-md'
                            : 'border-2 border-white/30 bg-white/15 text-white hover:bg-white/25'
                            }`}
                    >
                        <svg className="h-5 w-5 shrink-0 lg:h-6 lg:w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                            <circle cx="12" cy="4.5" r="1.5" />
                            <path strokeLinecap="round" strokeLinejoin="round" d="M10 8h4l1 5h4v2h-5l-1-3m-3 0a4 4 0 104 4" />
                        </svg>
                        <span className="truncate">{routeMode === 'accessible' ? 'Wheelchair: On' : 'Wheelchair'}</span>
                    </button>

                    <button
                        type="button"
                        onClick={handleResetKiosk}
                        className="inline-flex h-10 min-h-[40px] items-center justify-center gap-2 rounded-xl bg-[#FBBF24] px-3 text-sm font-extrabold text-[#3B0764] shadow-md transition hover:bg-amber-300 active:scale-[0.98] lg:h-auto lg:min-h-[60px] lg:gap-2.5 lg:rounded-2xl lg:px-6 lg:py-3 lg:text-lg"
                    >
                        <svg className="h-5 w-5 shrink-0 lg:h-6 lg:w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.4} aria-hidden="true">
                            <path strokeLinecap="round" strokeLinejoin="round" d="M4 4v6h6M20 20v-6h-6M5.5 14A7.5 7.5 0 0019 16.5M18.5 10A7.5 7.5 0 005 7.5" />
                        </svg>
                        <span>Start Over</span>
                    </button>
                </div>
            </header>

            {/* Giant Primary Search Bar (hidden on Route screen, which has its own left-column search box) */}
            {!isRouteScreen && (
                <section className="rounded-3xl border border-[#EDE9FE] bg-white p-2.5 shadow-[0_8px_28px_-6px_rgba(91,33,182,0.14)] lg:p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                        }}
                        className="flex flex-nowrap items-center gap-2 lg:gap-3"
                    >
                        <div className="relative flex min-w-0 flex-1 items-center">
                            <svg
                                className="pointer-events-none absolute left-3.5 h-5 w-5 text-[#5B21B6] lg:left-5 lg:h-7 lg:w-7"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                strokeWidth={2.4}
                                aria-hidden="true"
                            >
                                <circle cx="11" cy="11" r="7" />
                                <path strokeLinecap="round" strokeLinejoin="round" d="M20 20l-3.5-3.5" />
                            </svg>
                            <input
                                type="search"
                                placeholder="Search room, office, or restroom..."
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                className="h-12 min-h-[48px] w-full min-w-0 rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 py-2 pl-10 pr-11 text-base font-semibold text-[#3B0764] placeholder:text-brand-400 focus:border-[#5B21B6] focus:bg-white focus:outline-none lg:h-auto lg:min-h-[64px] lg:py-3 lg:pl-14 lg:pr-16 lg:text-xl [&::-webkit-search-cancel-button]:hidden"
                            />
                            {query !== '' && (
                                <button
                                    type="button"
                                    aria-label="Clear search"
                                    onClick={() => setQuery('')}
                                    className="absolute right-2 flex h-9 min-h-[36px] w-9 min-w-[36px] items-center justify-center rounded-xl bg-[#EDE9FE] text-base font-extrabold text-[#5B21B6] transition hover:bg-[#5B21B6] hover:text-white active:scale-[0.96] lg:right-2.5 lg:min-h-[48px] lg:min-w-[48px] lg:text-xl"
                                >
                                    ✕
                                </button>
                            )}
                        </div>
                        <button
                            type="submit"
                            aria-label="Search"
                            onClick={() => setQuery(query.trim())}
                            className="inline-flex h-12 min-h-[48px] shrink-0 items-center justify-center gap-2 rounded-2xl bg-[#5B21B6] px-4 text-base font-extrabold text-white shadow-md transition hover:bg-[#4C1D95] active:scale-[0.98] lg:h-auto lg:min-h-[64px] lg:px-7 lg:text-xl"
                        >
                            <svg className="h-5 w-5 shrink-0 lg:h-6 lg:w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.4} aria-hidden="true">
                                <circle cx="11" cy="11" r="7" />
                                <path strokeLinecap="round" strokeLinejoin="round" d="M20 20l-3.5-3.5" />
                            </svg>
                            <span className="hidden sm:inline">Search</span>
                        </button>
                    </form>
                </section>
            )}

            {!isRouteScreen && routeFailure && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-3xl border-2 border-rose-200 bg-rose-50 px-4 py-3 text-sm font-bold text-rose-900 shadow-xs lg:px-5 lg:py-3.5 lg:text-base">
                    <span>{routeFailure.message}</span>
                    <button
                        type="button"
                        onClick={() => setRouteFailure(null)}
                        className="min-h-[40px] rounded-xl border border-rose-300 bg-white px-4 text-sm font-bold text-rose-900 hover:bg-rose-100"
                    >
                        Close
                    </button>
                </div>
            )}

            {showHomeBody ? (
                <div key="kiosk-home-screen" className="animate-kiosk-fade grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-6">
                    {/* Left Panel: Popular Places (when empty) or Inline Search Results (when typing) */}
                    <section className="min-w-0 space-y-3 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:space-y-4 lg:p-6">
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-lg font-extrabold text-[#3B0764] lg:text-2xl">
                                {query.trim() === ''
                                    ? '⭐ Popular Places'
                                    : `Results for "${query.trim()}"`}
                            </h2>
                            {isSearching && (
                                <span className="rounded-full bg-[#F5F2FF] px-3 py-1 text-xs font-bold text-[#5B21B6] lg:text-sm">
                                    Searching…
                                </span>
                            )}
                        </div>
                        {query.trim() === '' ? (
                            <div className="grid grid-cols-2 gap-2.5 lg:gap-3.5">
                                {QUICK_TILES.map((tile) => {
                                    const realLoc = popularLocations.get(tile.label);
                                    return (
                                        <button
                                            key={tile.label}
                                            type="button"
                                            onClick={() => setQuery(tile.query)}
                                            className="flex min-h-[60px] min-w-0 items-center gap-2.5 rounded-2xl border border-[#EDE9FE] bg-white px-3 py-2.5 text-left shadow-xs transition hover:-translate-y-0.5 hover:border-[#7C3AED] hover:bg-[#F5F2FF] active:scale-[0.98] lg:min-h-[76px] lg:gap-3.5 lg:rounded-3xl lg:px-4 lg:py-3.5"
                                        >
                                            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#F5F2FF] lg:h-12 lg:w-12 lg:rounded-2xl">
                                                <KioskTileIcon badge={tile.badge} />
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <div className="truncate text-sm font-bold leading-tight text-[#3B0764] lg:text-lg lg:font-extrabold">
                                                    {tile.label}
                                                </div>
                                                {realLoc && (
                                                    <div className="mt-0.5 truncate text-xs font-medium text-[#5B21B6]/80 lg:text-sm">
                                                        {realLoc}
                                                    </div>
                                                )}
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        ) : isSearching ? (
                            <div className="space-y-2.5 lg:space-y-3" aria-busy="true" aria-label="Searching places">
                                {[0, 1, 2].map((skeletonIdx) => (
                                    <div
                                        key={skeletonIdx}
                                        className="flex animate-pulse items-center justify-between gap-3 rounded-2xl border border-[#EDE9FE] bg-[#F5F2FF]/40 p-3 lg:rounded-3xl lg:p-4"
                                    >
                                        <div className="flex min-w-0 flex-1 items-center gap-3">
                                            <div className="h-9 w-9 shrink-0 rounded-xl bg-[#EDE9FE] lg:h-12 lg:w-12 lg:rounded-2xl" />
                                            <div className="min-w-0 flex-1 space-y-2">
                                                <div className="h-4 w-3/5 rounded-full bg-[#EDE9FE]" />
                                                <div className="h-3 w-2/5 rounded-full bg-[#EDE9FE]/70" />
                                            </div>
                                        </div>
                                        <div className="flex shrink-0 gap-2">
                                            <div className="h-10 w-10 rounded-xl bg-[#EDE9FE] lg:h-[56px] lg:w-[56px] lg:rounded-2xl" />
                                            <div className="h-10 w-16 rounded-xl bg-[#DDD6FE] lg:h-[56px] lg:w-20 lg:rounded-2xl" />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        ) : rooms.length === 0 ? (
                            <div className="flex min-h-[200px] items-center justify-center rounded-3xl border-2 border-dashed border-[#EDE9FE] bg-[#F5F2FF]/60 p-6 text-center lg:min-h-[340px] lg:p-8">
                                <p className="text-base font-bold text-[#5B21B6] lg:text-xl">
                                    No places found. Try another word.
                                </p>
                            </div>
                        ) : (
                            <div className="max-h-[420px] space-y-2.5 overflow-y-auto pr-1 lg:space-y-3">
                                {rooms.map((room) => (
                                    <div
                                        key={room.id}
                                        className="flex items-center justify-between gap-2.5 rounded-2xl border border-[#EDE9FE] bg-white p-3 shadow-xs transition hover:border-[#7C3AED] hover:bg-[#F5F2FF]/40 lg:gap-3 lg:rounded-3xl lg:p-4"
                                    >
                                        <div className="flex min-w-0 flex-1 items-center gap-2.5 lg:gap-3.5">
                                            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#F5F2FF] text-[#5B21B6] lg:h-12 lg:w-12 lg:rounded-2xl">
                                                <svg className="h-5 w-5 lg:h-6 lg:w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                    <path strokeLinecap="round" strokeLinejoin="round" d="M12 21s7-5.5 7-11a7 7 0 10-14 0c0 5.5 7 11 7 11z" />
                                                    <circle cx="12" cy="10" r="2.5" />
                                                </svg>
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <div className="break-words text-base font-bold leading-tight text-[#3B0764] lg:text-lg lg:font-extrabold">
                                                    {formatDisplayName(room.name)}
                                                </div>
                                                <div className="mt-0.5 text-xs font-medium text-[#5B21B6]/80 lg:text-sm">
                                                    {formatDisplayName(room.building_name)} · {formatDisplayName(room.floor_name)}
                                                </div>
                                                {!room.can_route && (
                                                    <div className="mt-0.5 text-xs font-bold text-amber-700">
                                                        Map view only
                                                    </div>
                                                )}
                                            </div>
                                        </div>

                                        <div className="flex shrink-0 items-center gap-1.5 lg:gap-2">
                                            <button
                                                type="button"
                                                aria-label={`Details for ${room.name}`}
                                                onClick={() => setSelectedDetailRoom(room)}
                                                className="flex h-10 min-h-[40px] w-10 min-w-[40px] items-center justify-center rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] text-base font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.96] lg:h-auto lg:min-h-[56px] lg:w-auto lg:min-w-[56px] lg:rounded-2xl lg:text-xl"
                                            >
                                                ⓘ
                                            </button>
                                            {room.can_route && (
                                                <button
                                                    type="button"
                                                    disabled={busyRoute}
                                                    onClick={() => {
                                                        const next = [room];
                                                        setDestinations(next);
                                                        void calculateFromKiosk(next, routeMode);
                                                    }}
                                                    className="inline-flex h-10 min-h-[40px] items-center justify-center rounded-xl bg-[#5B21B6] px-3.5 text-sm font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95] active:scale-[0.96] lg:h-auto lg:min-h-[56px] lg:rounded-2xl lg:px-5 lg:text-lg"
                                                >
                                                    <span className="hidden sm:inline">Go&nbsp;</span>
                                                    <span>→</span>
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </section>

                    {/* Right Panel: Buildings (3x2 Grid of Purple Gradient Cards) */}
                    <section className="min-w-0 space-y-3 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:space-y-4 lg:p-6">
                        <div className="flex flex-wrap items-center justify-between gap-2.5 lg:gap-3">
                            <h2 className="text-lg font-extrabold text-[#3B0764] lg:text-2xl">
                                Buildings
                            </h2>
                            {(false as boolean) && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (activeKiosk.building_id) {
                                            setBrowseBuildingId(activeKiosk.building_id);
                                        }
                                        setBrowseFloorId(activeKiosk.floor_id ?? allFloors[0]?.id ?? null);
                                        setBrowseScope('floor');
                                        setBrowseHighlightRoomId(null);
                                    }}
                                    className="inline-flex h-10 min-h-[40px] items-center gap-1.5 rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-3.5 text-sm font-bold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.98] lg:h-auto lg:min-h-[56px] lg:gap-2 lg:rounded-2xl lg:px-4 lg:text-base"
                                >
                                    <svg className="h-4 w-4 shrink-0 lg:h-5 lg:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M9 20l-5-2V6l5 2m0 12l6-2m-6 2V8m6 8l5 2V6l-5-2m0 12V4M9 8l6-4" />
                                    </svg>
                                    <span>Campus Map</span>
                                </button>
                            )}
                        </div>

                        <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:gap-3.5">
                            {bootstrap.buildings.map((b) => {
                                const bFloors = allFloors
                                    .filter((f) => f.building_id === b.id)
                                    .sort((a, x) => a.level_order - x.level_order);
                                const floorCount = bFloors.length;
                                return (
                                    <button
                                        key={b.code}
                                        type="button"
                                        onClick={() => {
                                            setSelectedBuilding(b.code);
                                            setSelectedModalFloorId(bFloors[0]?.id ?? null);
                                            setPopupSearch('');
                                            setBuildingModalOpen(true);
                                        }}
                                        className="flex min-h-[96px] min-w-0 flex-col justify-between rounded-2xl bg-gradient-to-br from-[#3B0764] via-[#5B21B6] to-[#7C3AED] p-3.5 text-left text-white shadow-[0_8px_24px_-6px_rgba(91,33,182,0.35)] transition hover:-translate-y-0.5 hover:shadow-xl active:scale-[0.98] lg:min-h-[124px] lg:rounded-3xl lg:p-5"
                                    >
                                        <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-white/15 lg:h-11 lg:w-11 lg:rounded-2xl">
                                            <svg className="h-5 w-5 text-white lg:h-6 lg:w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M4 21h16M6 21V5a2 2 0 012-2h8a2 2 0 012 2v16M9 7h2m4 0h-2m-4 4h2m4 0h-2m-4 4h2m4 0h-2" />
                                            </svg>
                                        </div>
                                        <div className="mt-2.5 lg:mt-3">
                                            <div className="break-words text-base font-bold leading-snug text-white lg:text-lg lg:font-extrabold">
                                                {formatDisplayName(b.name)}
                                            </div>
                                            <div className="mt-0.5 text-xs font-medium text-purple-100 lg:text-sm">
                                                {floorCount > 0
                                                    ? `${floorCount} ${floorCount === 1 ? 'floor' : 'floors'}`
                                                    : 'Outdoor'}
                                            </div>
                                        </div>
                                    </button>
                                );
                            })}
                        </div>
                    </section>
                </div>
            ) : (
                <div key="kiosk-route-screen" className="animate-kiosk-fade flex flex-col gap-4 lg:grid lg:grid-cols-[360px_minmax(0,1fr)] lg:gap-5">
                    {/* Left Dock: Compact Search, Your Stops, & Results (appears below Map & Steps on mobile route view) */}
                    <aside className="order-2 min-w-0 space-y-4 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:order-1 lg:p-5">
                        {/* Small Search Box on Route Screen */}
                        {isRouteScreen && (
                            <div className="space-y-2">
                                <div className="relative flex items-center">
                                    <svg
                                        className="pointer-events-none absolute left-4 h-5 w-5 text-[#5B21B6]"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        strokeWidth={2.4}
                                        aria-hidden="true"
                                    >
                                        <circle cx="11" cy="11" r="7" />
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M20 20l-3.5-3.5" />
                                    </svg>
                                    <input
                                        ref={routeSearchInputRef}
                                        type="search"
                                        placeholder="Search another place..."
                                        value={query}
                                        onChange={(e) => setQuery(e.target.value)}
                                        className="min-h-[56px] w-full rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 py-2 pl-11 pr-4 text-base font-semibold text-[#3B0764] placeholder:text-brand-400 focus:border-[#5B21B6] focus:bg-white focus:outline-none"
                                    />
                                </div>
                                {query !== '' && (
                                    <button
                                        type="button"
                                        onClick={() => setQuery('')}
                                        className="min-h-[44px] w-full rounded-xl border border-[#EDE9FE] bg-[#F5F2FF] text-sm font-bold text-[#5B21B6] hover:bg-[#EDE9FE]"
                                    >
                                        Clear Search
                                    </button>
                                )}
                            </div>
                        )}

                        {/* Legacy dock shortcuts/chips preserved in code, never rendered in 3-screen kiosk */}
                        {(false as boolean) && query.trim() === '' && selectedBuilding === '' && !activeRoute && (
                            <div className="space-y-3">
                                <div className="text-base font-extrabold uppercase tracking-wide text-[#5B21B6]">
                                    Popular Places
                                </div>
                                <div className="grid grid-cols-2 gap-3">
                                    {QUICK_TILES.map((tile) => (
                                        <button
                                            key={tile.label}
                                            type="button"
                                            onClick={() => setQuery(tile.query)}
                                            className="flex min-h-16 items-center gap-3 rounded-2xl border border-[#EDE9FE] bg-[#F5F2FF]/70 px-4 py-3 text-left shadow-xs transition hover:-translate-y-0.5 hover:border-[#7C3AED] hover:bg-[#EDE9FE] active:scale-[0.98]"
                                        >
                                            <KioskTileIcon badge={tile.badge} />
                                            <div className="text-lg font-bold leading-tight text-[#3B0764]">
                                                {tile.label}
                                            </div>
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {/* Legacy dock building filter chips preserved in code, never rendered in 3-screen kiosk */}
                        {(false as boolean) && !activeRoute && (
                            <div className="space-y-2.5">
                                <div className="text-base font-extrabold uppercase tracking-wide text-[#5B21B6]">
                                    Buildings
                                </div>
                                <div className="flex flex-wrap gap-2.5">
                                    <button
                                        type="button"
                                        onClick={() => setSelectedBuilding('')}
                                        className={`inline-flex min-h-14 items-center gap-2 rounded-2xl px-5 py-2.5 text-lg font-bold transition active:scale-[0.98] ${selectedBuilding === ''
                                            ? 'bg-[#5B21B6] text-white shadow-md'
                                            : 'border border-[#EDE9FE] bg-[#F5F2FF] text-[#3B0764] hover:bg-[#EDE9FE]'
                                            }`}
                                    >
                                        <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                            <path strokeLinecap="round" strokeLinejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                                        </svg>
                                        <span>All Buildings</span>
                                    </button>
                                    {bootstrap.buildings.map((b) => (
                                        <button
                                            key={b.code}
                                            type="button"
                                            onClick={() => setSelectedBuilding(b.code)}
                                            className={`inline-flex min-h-14 items-center gap-2 rounded-2xl px-5 py-2.5 text-lg font-bold transition active:scale-[0.98] ${selectedBuilding === b.code
                                                ? 'bg-[#5B21B6] text-white shadow-md'
                                                : 'border border-[#EDE9FE] bg-[#F5F2FF] text-[#3B0764] hover:bg-[#EDE9FE]'
                                                }`}
                                        >
                                            <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M4 21h16M6 21V5a2 2 0 012-2h8a2 2 0 012 2v16" />
                                            </svg>
                                            <span>{formatDisplayName(b.name)}</span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {/* Your Stops Basket */}
                        {destinations.length > 0 && (
                            <div className="space-y-3 rounded-3xl border-2 border-[#EDE9FE] bg-[#F5F2FF] p-4">
                                <div className="flex items-center justify-between text-base font-extrabold text-[#3B0764] lg:text-lg">
                                    <span>Your Stops ({destinations.length})</span>
                                    <span
                                        className={`rounded-full px-3 py-0.5 text-xs font-extrabold lg:text-sm ${routeMode === 'accessible'
                                            ? 'bg-emerald-100 text-emerald-900'
                                            : 'bg-[#EDE9FE] text-[#5B21B6]'
                                            }`}
                                    >
                                        {routeMode === 'accessible' ? 'Wheelchair' : 'Walking'}
                                    </span>
                                </div>

                                {destinations.map((dest, idx) => (
                                    <div
                                        key={dest.id}
                                        className="flex items-center justify-between gap-2 rounded-2xl border border-[#EDE9FE] bg-white p-2.5 shadow-xs lg:gap-2.5 lg:p-3"
                                    >
                                        <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[#5B21B6] text-xs font-extrabold text-white lg:h-8 lg:w-8 lg:text-sm">
                                            {idx + 1}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <div className="break-words text-sm font-bold text-[#3B0764] lg:truncate lg:text-base lg:font-extrabold">
                                                {formatDisplayName(dest.name)}
                                            </div>
                                            <div className="truncate text-xs font-medium text-[#5B21B6]/80 lg:text-sm">
                                                {formatDisplayName(dest.building_name)} · {formatDisplayName(dest.floor_name)}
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
                                                        className="min-h-11 min-w-10 rounded-xl border border-[#EDE9FE] bg-[#F5F2FF] px-2 text-base font-extrabold text-[#3B0764] transition hover:bg-[#EDE9FE] disabled:opacity-35"
                                                    >
                                                        ↑
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={busyRoute || idx === destinations.length - 1}
                                                        onClick={() => handleMoveStop(idx, 1)}
                                                        aria-label={`Move ${dest.name} down`}
                                                        className="min-h-11 min-w-10 rounded-xl border border-[#EDE9FE] bg-[#F5F2FF] px-2 text-base font-extrabold text-[#3B0764] transition hover:bg-[#EDE9FE] disabled:opacity-35"
                                                    >
                                                        ↓
                                                    </button>
                                                </>
                                            )}
                                            <button
                                                type="button"
                                                disabled={busyRoute}
                                                aria-label={`Remove ${dest.name}`}
                                                onClick={() => {
                                                    const next = destinations.filter((d) => d.id !== dest.id);
                                                    setDestinations(next);
                                                    void calculateFromKiosk(next, routeMode);
                                                }}
                                                className="flex min-h-11 min-w-11 items-center justify-center rounded-xl bg-rose-100 text-lg font-extrabold text-rose-700 transition hover:bg-rose-200 active:scale-[0.96]"
                                            >
                                                ×
                                            </button>
                                        </div>
                                    </div>
                                ))}

                                {activeRoute && (
                                    <button
                                        type="button"
                                        onClick={() => routeSearchInputRef.current?.focus()}
                                        className="min-h-[52px] w-full rounded-2xl border-2 border-dashed border-[#7C3AED] bg-white px-4 text-base font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE]/50 active:scale-[0.98]"
                                    >
                                        + Add another stop
                                    </button>
                                )}

                                {activeRoute?.multi_destination?.nearest_first_recommendation.differs_from_user_order && (
                                    <div className="space-y-3 rounded-2xl border border-[#EDE9FE] bg-white p-4 text-base text-[#3B0764] shadow-xs">
                                        <div className="text-lg font-extrabold">
                                            Shorter Order Available
                                        </div>
                                        <div className="font-semibold text-slate-700">
                                            {activeRoute.multi_destination.nearest_first_recommendation.room_names
                                                .map((n) => formatDisplayName(n))
                                                .join(' → ')}
                                        </div>
                                        <button
                                            type="button"
                                            disabled={busyRoute}
                                            onClick={handleApplyNearestFirst}
                                            className="min-h-14 w-full rounded-2xl bg-[#5B21B6] px-4 text-lg font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95] active:scale-[0.98]"
                                        >
                                            Use Shorter Order
                                        </button>
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Search Results, Duplicate Prompt, & No-Result Suggestions */}
                        <div className="max-h-[460px] space-y-3 overflow-y-auto pr-1">
                            {isSearching ? (
                                <div className="space-y-2.5" aria-busy="true">
                                    <div className="text-sm font-bold text-[#5B21B6]">Searching…</div>
                                    {[0, 1, 2].map((idx) => (
                                        <div
                                            key={idx}
                                            className="animate-pulse space-y-2 rounded-2xl border border-[#EDE9FE] bg-[#F5F2FF]/50 p-3.5"
                                        >
                                            <div className="h-4 w-3/4 rounded-full bg-[#EDE9FE]" />
                                            <div className="h-3 w-1/2 rounded-full bg-[#EDE9FE]/70" />
                                        </div>
                                    ))}
                                </div>
                            ) : rooms.length === 0 ? (
                                <div className="space-y-4 rounded-2xl border-2 border-dashed border-brand-200 bg-brand-50/50 p-6 text-center">
                                    <div className="text-xl font-extrabold text-brand-900">
                                        No places found
                                    </div>
                                    <p className="text-lg font-medium text-slate-600">
                                        Try another word or pick a place below
                                    </p>
                                    <div className="flex flex-wrap justify-center gap-2.5">
                                        {selectedBuilding !== '' && (
                                            <button
                                                type="button"
                                                onClick={() => setSelectedBuilding('')}
                                                className="min-h-14 rounded-2xl bg-[#5B21B6] px-5 text-lg font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95]"
                                            >
                                                All Buildings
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
                                                className="min-h-14 rounded-2xl border border-brand-200 bg-white px-5 text-lg font-bold text-brand-900 shadow-xs transition hover:bg-brand-100"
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
                                            className={`space-y-3 rounded-2xl border-2 p-4 transition ${selectedDetailRoom?.id === room.id
                                                ? 'border-[#5B21B6] bg-[#F5F2FF] shadow-sm'
                                                : 'border-[#EDE9FE] bg-white hover:border-brand-300'
                                                }`}
                                        >
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="text-xl font-extrabold text-[#3B0764]">
                                                        {formatDisplayName(room.name)}
                                                    </span>
                                                    {isDuplicate && (
                                                        <span className="rounded-full bg-amber-100 px-3 py-0.5 text-sm font-bold text-amber-900">
                                                            {dupCount} locations
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="mt-1 text-lg font-semibold text-[#5B21B6]">
                                                    {formatDisplayName(room.building_name)} · {formatDisplayName(room.floor_name)}
                                                </div>
                                                {!room.can_route && (
                                                    <div className="mt-1 text-base font-bold text-amber-700">
                                                        Map view only
                                                    </div>
                                                )}
                                            </div>

                                            <div className="flex flex-wrap gap-2.5">
                                                <button
                                                    type="button"
                                                    onClick={() => setSelectedDetailRoom(room)}
                                                    className="inline-flex min-h-14 flex-1 items-center justify-center gap-2 rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-4 text-lg font-bold text-[#3B0764] transition hover:bg-[#EDE9FE] active:scale-[0.98]"
                                                >
                                                    <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                        <circle cx="12" cy="12" r="9" />
                                                        <path strokeLinecap="round" strokeLinejoin="round" d="M12 11v5m0-8h.01" />
                                                    </svg>
                                                    <span>Info</span>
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
                                                            className="inline-flex min-h-14 flex-1 items-center justify-center gap-2 rounded-2xl bg-[#5B21B6] px-5 text-lg font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95] active:scale-[0.98]"
                                                        >
                                                            <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.5} aria-hidden="true">
                                                                <path strokeLinecap="round" strokeLinejoin="round" d="M5 12h14m-6-6l6 6-6 6" />
                                                            </svg>
                                                            <span>Go</span>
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
                                                                className="inline-flex min-h-14 items-center justify-center gap-1.5 rounded-2xl border-2 border-[#5B21B6] bg-white px-4 text-lg font-extrabold text-[#5B21B6] transition hover:bg-[#F5F2FF] active:scale-[0.98]"
                                                            >
                                                                <span>+ Stop</span>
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

                    {/* Right Stage: Route Loading Skeleton / Route Error / Route Navigator (legacy browse hidden via false guard) */}
                    <main className="order-1 min-w-0 space-y-4 lg:order-2 lg:space-y-5">
                        {routeFailure ? (
                            <div className="space-y-4 rounded-3xl border-2 border-rose-300 bg-white p-5 shadow-md lg:p-7">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <span className="inline-flex items-center gap-2 rounded-full bg-rose-700 px-4 py-1.5 text-sm font-extrabold text-white lg:text-base">
                                        Route Unavailable
                                    </span>
                                </div>
                                <p className="text-base font-bold text-rose-950 lg:text-lg">{routeFailure.message}</p>

                                <div className="flex flex-wrap gap-3 pt-1">
                                    <button
                                        type="button"
                                        disabled={busyRoute}
                                        onClick={() => void calculateFromKiosk(destinations, routeMode)}
                                        className="min-h-[48px] rounded-2xl bg-[#5B21B6] px-5 text-base font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95] active:scale-[0.98] lg:min-h-14 lg:px-6 lg:text-lg"
                                    >
                                        Try again
                                    </button>
                                    <button
                                        type="button"
                                        onClick={handleResetKiosk}
                                        className="min-h-[48px] rounded-2xl bg-[#FBBF24] px-5 text-base font-extrabold text-[#3B0764] shadow-sm transition hover:bg-amber-300 active:scale-[0.98] lg:min-h-14 lg:px-6 lg:text-lg"
                                    >
                                        Start over
                                    </button>
                                    {routeFailure.accessible_alternative_hint && routeMode === 'accessible' && (
                                        <button
                                            type="button"
                                            disabled={busyRoute}
                                            onClick={() => {
                                                setRouteMode('standard');
                                                void calculateFromKiosk(destinations, 'standard');
                                            }}
                                            className="min-h-[48px] rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-5 text-base font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.98] lg:min-h-14 lg:px-6 lg:text-lg"
                                        >
                                            Use Standard Route
                                        </button>
                                    )}
                                </div>
                            </div>
                        ) : activeRoute && !busyRoute ? (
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
                                cleanMode={true}
                                busy={busyRoute}
                            />
                        ) : (
                            /* Immediate 3-Column Route Loading Skeleton (while busyRoute or awaiting activeRoute) */
                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_410px] lg:gap-5" aria-busy="true">
                                <div className="flex min-w-0 flex-col gap-3 lg:gap-4">
                                    <div className="flex items-center gap-2 rounded-2xl border border-[#EDE9FE] bg-white p-2.5 shadow-xs lg:rounded-3xl lg:p-3">
                                        <div className="h-11 w-40 animate-pulse rounded-xl bg-[#EDE9FE] lg:h-14 lg:rounded-2xl" />
                                    </div>
                                    <div className="flex h-[55vh] min-h-[320px] flex-col items-center justify-center gap-3 rounded-3xl border border-[#EDE9FE] bg-[#FAF7FF] p-6 text-center shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:h-auto lg:min-h-[540px]">
                                        <div className="h-12 w-12 animate-spin rounded-full border-4 border-[#EDE9FE] border-t-[#5B21B6]" aria-hidden="true" />
                                        <p className="text-lg font-extrabold text-[#5B21B6] lg:text-xl">
                                            Finding the best route…
                                        </p>
                                    </div>
                                </div>

                                <div className="flex min-w-0 flex-col gap-3.5 lg:gap-4">
                                    <div className="space-y-3 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-xs lg:p-5">
                                        <div className="text-xs font-bold uppercase tracking-wide text-[#5B21B6] lg:text-sm">
                                            Destination
                                        </div>
                                        <h2 className="break-words text-lg font-extrabold leading-snug text-[#3B0764] lg:text-2xl">
                                            {destinations.map((d) => formatDisplayName(d.name)).join(' → ') || 'Loading…'}
                                        </h2>
                                        <div className="flex gap-2">
                                            <div className="h-6 w-20 animate-pulse rounded-full bg-[#EDE9FE]" />
                                            <div className="h-6 w-24 animate-pulse rounded-full bg-[#F5F2FF]" />
                                        </div>
                                    </div>
                                    <div className="space-y-3 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-xs lg:p-5">
                                        <div className="text-base font-extrabold uppercase tracking-wide text-[#3B0764] lg:text-lg">
                                            Directions
                                        </div>
                                        {[0, 1, 2].map((idx) => (
                                            <div
                                                key={idx}
                                                className="flex animate-pulse items-center gap-3 rounded-2xl border border-[#EDE9FE] bg-[#F5F2FF]/50 p-3.5"
                                            >
                                                <div className="h-8 w-8 shrink-0 rounded-full bg-[#EDE9FE] lg:h-10 lg:w-10" />
                                                <div className="min-w-0 flex-1 space-y-2">
                                                    <div className="h-4 w-4/5 rounded-full bg-[#EDE9FE]" />
                                                    <div className="h-3 w-1/3 rounded-full bg-[#EDE9FE]/70" />
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Legacy detail card & browse floor map preserved in code, never rendered in 3-screen kiosk */}
                        {(false as boolean) && (selectedDetailRoom ? (
                            <div className="space-y-6 rounded-3xl border border-brand-200 bg-white p-7 shadow-md">
                                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-brand-100 pb-4">
                                    <span className="rounded-full bg-brand-100 px-4 py-1.5 text-base font-extrabold text-brand-800">
                                        {selectedDetailRoom.category}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setSelectedDetailRoom(null)}
                                        className="inline-flex min-h-14 items-center gap-2 rounded-2xl border-2 border-brand-200 bg-brand-50 px-5 text-lg font-bold text-brand-900 transition hover:bg-brand-100 active:scale-[0.98]"
                                    >
                                        <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.4} aria-hidden="true">
                                            <path strokeLinecap="round" strokeLinejoin="round" d="M15 19l-7-7 7-7" />
                                        </svg>
                                        <span>Back</span>
                                    </button>
                                </div>

                                <div className="space-y-2">
                                    <h2 className="text-3xl font-extrabold text-[#3B0764]">
                                        {formatDisplayName(selectedDetailRoom.name)}
                                    </h2>
                                    <p className="text-xl font-bold text-[#5B21B6]">
                                        {formatDisplayName(selectedDetailRoom.building_name)} · {formatDisplayName(selectedDetailRoom.floor_name)}
                                    </p>
                                </div>

                                {/* Route Mode Choice */}
                                <div className="space-y-3">
                                    <div className="text-base font-extrabold uppercase tracking-wide text-brand-800">
                                        Route Type
                                    </div>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <button
                                            type="button"
                                            onClick={() => setRouteMode('standard')}
                                            className={`flex min-h-20 items-center gap-4 rounded-2xl border-2 p-5 text-left transition active:scale-[0.98] ${routeMode === 'standard'
                                                ? 'border-brand-700 bg-brand-50 text-brand-900 shadow-sm'
                                                : 'border-brand-200 bg-white text-slate-800 hover:bg-brand-50/40'
                                                }`}
                                        >
                                            <svg className="h-8 w-8 shrink-0 text-brand-700" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                <circle cx="13" cy="4.5" r="1.5" />
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M12 8l-2 5-3 6m5-11l3 4 3 1m-4 0l2 6" />
                                            </svg>
                                            <div>
                                                <div className="text-xl font-extrabold">Walking</div>
                                                <div className="text-base font-medium text-slate-600">
                                                    Fastest path
                                                </div>
                                            </div>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setRouteMode('accessible')}
                                            className={`flex min-h-20 items-center gap-4 rounded-2xl border-2 p-5 text-left transition active:scale-[0.98] ${routeMode === 'accessible'
                                                ? 'border-emerald-600 bg-emerald-50 text-emerald-950 shadow-sm'
                                                : 'border-brand-200 bg-white text-slate-800 hover:bg-brand-50/40'
                                                }`}
                                        >
                                            <svg className="h-8 w-8 shrink-0 text-emerald-700" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                <circle cx="12" cy="4.5" r="1.5" />
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M10 8h4l1 5h4v2h-5l-1-3m-3 0a4 4 0 104 4" />
                                            </svg>
                                            <div>
                                                <div className="text-xl font-extrabold">Wheelchair</div>
                                                <div className="text-base font-medium text-slate-600">
                                                    No stairs
                                                </div>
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
                                                className="inline-flex min-h-16 flex-1 items-center justify-center gap-2.5 rounded-2xl bg-brand-700 px-6 text-xl font-extrabold text-white shadow-md transition hover:bg-brand-800 active:scale-[0.98]"
                                            >
                                                <svg className="h-6 w-6 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.5} aria-hidden="true">
                                                    <path strokeLinecap="round" strokeLinejoin="round" d="M5 12h14m-6-6l6 6-6 6" />
                                                </svg>
                                                <span>Get Directions</span>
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
                                                className="inline-flex min-h-16 items-center justify-center gap-2 rounded-2xl border-2 border-brand-600 bg-brand-50 px-6 text-lg font-extrabold text-brand-900 transition hover:bg-brand-100 active:scale-[0.98]"
                                            >
                                                <span>+ Add Stop</span>
                                            </button>
                                        </>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => handlePreviewRoomOnPlan(selectedDetailRoom)}
                                        className="inline-flex min-h-16 items-center justify-center gap-2 rounded-2xl border-2 border-brand-200 bg-white px-6 text-lg font-extrabold text-brand-900 transition hover:bg-brand-50 active:scale-[0.98]"
                                    >
                                        <span>Show on Map</span>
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
                                cleanMode={true}
                                busy={busyRoute}
                            />
                        ) : (
                            /* Interactive Campus & Floor Map */
                            <div className="space-y-4 rounded-3xl border border-brand-200 bg-white p-5 shadow-md">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="flex flex-wrap items-center gap-2.5">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setBrowseScope('overview');
                                                setBrowseFloorId(null);
                                                setBrowseHighlightRoomId(null);
                                            }}
                                            className={`inline-flex min-h-14 items-center gap-2 rounded-2xl px-5 text-lg font-extrabold transition active:scale-[0.98] ${browseScope === 'overview'
                                                ? 'bg-brand-700 text-white shadow-md'
                                                : 'border-2 border-brand-200 bg-brand-50 text-brand-900 hover:bg-brand-100'
                                                }`}
                                        >
                                            <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                <path strokeLinecap="round" strokeLinejoin="round" d="M9 20l-5-2V6l5 2m0 12l6-2m-6 2V8m6 8l5 2V6l-5-2m0 12V4M9 8l6-4" />
                                            </svg>
                                            <span>Campus Map</span>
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
                                                className={`inline-flex min-h-14 items-center gap-2 rounded-2xl px-5 text-lg font-extrabold transition active:scale-[0.98] ${browseScope === 'floor' && browseFloorId === activeKiosk.floor_id
                                                    ? 'bg-accent-500 text-white shadow-md'
                                                    : 'border-2 border-accent-400 bg-amber-50 text-brand-900 hover:bg-amber-100'
                                                    }`}
                                            >
                                                <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                                    <path d="M12 2a7 7 0 00-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 00-7-7zm0 9.5A2.5 2.5 0 1112 6a2.5 2.5 0 010 5.5z" />
                                                </svg>
                                                <span>My Floor</span>
                                            </button>
                                        )}
                                    </div>

                                    <div className="text-lg font-semibold text-brand-700">
                                        {loadingCanvas ? 'Loading map...' : 'Tap any room on the map'}
                                    </div>
                                </div>

                                {/* Building & Floor Selector */}
                                <div className="flex flex-wrap items-center gap-2.5 rounded-2xl border border-brand-100 bg-brand-50/70 p-3">
                                    <span className="px-1 text-base font-extrabold uppercase tracking-wide text-brand-800">
                                        Buildings:
                                    </span>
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
                                                className={`min-h-14 rounded-2xl px-4 text-lg font-bold transition active:scale-[0.98] ${active
                                                    ? 'bg-brand-700 text-white shadow-sm'
                                                    : 'border border-brand-200 bg-white text-brand-900 hover:bg-brand-100'
                                                    }`}
                                            >
                                                {b.name}
                                            </button>
                                        );
                                    })}
                                </div>

                                {browseScope === 'floor' && selectedBuildingFloors.length > 0 && (
                                    <div className="flex flex-wrap items-center gap-2.5">
                                        <span className="px-1 text-base font-extrabold uppercase tracking-wide text-brand-800">
                                            Floor:
                                        </span>
                                        {selectedBuildingFloors.map((fl) => (
                                            <button
                                                key={fl.id}
                                                type="button"
                                                onClick={() => {
                                                    setBrowseFloorId(fl.id);
                                                    setBrowseHighlightRoomId(null);
                                                }}
                                                className={`min-h-14 rounded-2xl px-5 text-lg font-bold transition active:scale-[0.98] ${browseFloorId === fl.id
                                                    ? 'bg-brand-600 text-white shadow-sm'
                                                    : 'border border-brand-200 bg-white text-brand-900 hover:bg-brand-50'
                                                    }`}
                                            >
                                                {fl.display_name}
                                            </button>
                                        ))}
                                    </div>
                                )}

                                <div className="overflow-hidden rounded-2xl border border-brand-100" style={{ minHeight: '520px' }}>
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
                                        cleanMode={true}
                                        initialLayers={{
                                            rooms: true,
                                            nodes: true,
                                            edges: true,
                                            kiosks: false,
                                            labels: true,
                                            unverifiedHighlight: false,
                                        }}
                                        onSelectEntity={() => { }}
                                        onRoomClick={handleMapRoomTap}
                                        onCanvasClick={() => { }}
                                        onNodeClick={() => { }}
                                        onNodeMove={() => { }}
                                    />
                                </div>
                            </div>
                        ))}
                    </main>
                </div>
            )}

            {/* Kiosk Footer */}
            <footer className="flex flex-wrap items-center justify-between gap-2 px-2 pt-1 text-sm font-medium text-[#5B21B6]/75">
                <span>Tap anything to begin</span>
                <span>FindMonarchs · Southville International School and Colleges</span>
            </footer>

            {/* Building Floor & Room Popup (Step 4) */}
            {isPopupOpen && modalBuilding && (
                <div
                    className="fixed inset-0 z-50 flex items-end justify-center bg-[#2E1065]/60 p-0 backdrop-blur-sm lg:items-center lg:p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="building-popup-title"
                >
                    <div className="flex h-[100dvh] w-full flex-col overflow-hidden rounded-t-3xl border border-[#EDE9FE] bg-white shadow-2xl lg:h-auto lg:max-h-[88vh] lg:w-[92vw] lg:max-w-[1600px] lg:rounded-3xl">
                        {/* Purple Gradient Header */}
                        <div className="flex shrink-0 items-center justify-between gap-3 bg-gradient-to-r from-[#3B0764] via-[#5B21B6] to-[#7C3AED] px-4 py-3.5 text-white lg:gap-4 lg:px-6 lg:py-5">
                            <div className="flex min-w-0 items-center gap-3 lg:gap-4">
                                <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/[0.16] lg:h-14 lg:w-14 lg:rounded-2xl">
                                    <svg className="h-5 w-5 text-white lg:h-7 lg:w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M4 21h16M6 21V5a2 2 0 012-2h8a2 2 0 012 2v16M9 7h2m4 0h-2m-4 4h2m4 0h-2m-4 4h2m4 0h-2" />
                                    </svg>
                                </div>
                                <div className="min-w-0">
                                    <h2 id="building-popup-title" className="truncate text-xl font-extrabold tracking-tight lg:text-3xl">
                                        {formatDisplayName(modalBuilding.name)}
                                    </h2>
                                    <p className="mt-0.5 text-xs font-medium text-purple-100 lg:text-base">
                                        {modalFloors.length > 0
                                            ? `${modalFloors.length} ${modalFloors.length === 1 ? 'floor' : 'floors'}`
                                            : 'Outdoor'}
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                aria-label="Close building popup"
                                onClick={() => {
                                    setBuildingModalOpen(false);
                                    setSelectedBuilding('');
                                    setPopupSearch('');
                                }}
                                className="flex h-11 min-h-[44px] w-11 min-w-[44px] shrink-0 items-center justify-center rounded-xl bg-white text-xl font-extrabold text-[#3B0764] shadow-md transition hover:bg-purple-50 active:scale-[0.96] lg:h-auto lg:min-h-[56px] lg:w-auto lg:min-w-[56px] lg:rounded-2xl lg:text-2xl"
                            >
                                ✕
                            </button>
                        </div>

                        {/* Popup Body: Horizontal Tabs (Mobile) / Fixed Left Floor Tabs (lg:) + Search & Scrollable Room Grid */}
                        <div className="flex min-h-0 flex-1 flex-col overflow-hidden lg:grid lg:grid-cols-[260px_minmax(0,1fr)]">
                            {/* Floor Tabs */}
                            <div className="flex shrink-0 flex-row gap-2 overflow-x-auto border-b border-[#EDE9FE] bg-[#F5F2FF]/75 p-3 lg:flex-col lg:gap-0 lg:space-y-2.5 lg:overflow-x-visible lg:overflow-y-auto lg:border-b-0 lg:border-r lg:p-4">
                                {modalFloors.length > 0 ? (
                                    modalFloors.map((fl) => {
                                        const roomCount = modalBuildingRooms.filter((r) => r.floor_id === fl.id).length;
                                        const isActive = effectiveModalFloorId === fl.id;
                                        return (
                                            <button
                                                key={fl.id}
                                                type="button"
                                                onClick={() => setSelectedModalFloorId(fl.id)}
                                                className={`flex min-h-[44px] shrink-0 flex-col justify-center rounded-xl px-3.5 py-2 text-left transition active:scale-[0.98] lg:min-h-[60px] lg:w-full lg:rounded-2xl lg:px-4 lg:py-3 ${isActive
                                                    ? 'bg-[#5B21B6] text-white shadow-md'
                                                    : 'border border-[#EDE9FE] bg-white text-[#3B0764] hover:bg-[#EDE9FE]'
                                                    }`}
                                            >
                                                <div className="whitespace-nowrap text-sm font-extrabold leading-snug lg:whitespace-normal lg:text-base">
                                                    {formatFloorTabName(fl.display_name, modalBuilding.name)}
                                                </div>
                                                <div
                                                    className={`text-xs font-medium lg:text-sm ${isActive ? 'text-purple-100' : 'text-[#5B21B6]/80'
                                                        }`}
                                                >
                                                    {roomCount} {roomCount === 1 ? 'room' : 'rooms'}
                                                </div>
                                            </button>
                                        );
                                    })
                                ) : (
                                    <div className="flex min-h-[44px] shrink-0 flex-col justify-center rounded-xl bg-[#5B21B6] px-4 py-2 text-white shadow-md lg:min-h-[60px] lg:rounded-2xl lg:py-3">
                                        <div className="text-sm font-extrabold lg:text-base">Outdoors</div>
                                        <div className="text-xs font-medium text-purple-100 lg:text-sm">
                                            {modalBuildingRooms.length} {modalBuildingRooms.length === 1 ? 'place' : 'places'}
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* Right Room Search (Fixed) & Scrollable Room Grid */}
                            <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-hidden p-3.5 lg:gap-4 lg:p-5">
                                <div className="relative flex shrink-0 items-center">
                                    <svg
                                        className="pointer-events-none absolute left-3.5 h-5 w-5 text-[#5B21B6] lg:left-4 lg:h-6 lg:w-6"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        strokeWidth={2.4}
                                        aria-hidden="true"
                                    >
                                        <circle cx="11" cy="11" r="7" />
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M20 20l-3.5-3.5" />
                                    </svg>
                                    <input
                                        type="search"
                                        placeholder={`Search in ${formatDisplayName(modalBuilding.name)}...`}
                                        value={popupSearch}
                                        onChange={(e) => setPopupSearch(e.target.value)}
                                        className="h-11 min-h-[44px] w-full rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 py-2 pl-10 pr-4 text-base font-semibold text-[#3B0764] placeholder:text-brand-400 focus:border-[#5B21B6] focus:bg-white focus:outline-none lg:h-auto lg:min-h-[56px] lg:py-2.5 lg:pl-12 lg:text-lg"
                                    />
                                </div>

                                <div className="min-h-0 flex-1 overflow-y-auto pr-1">
                                    {modalVisibleRooms.length === 0 ? (
                                        <div className="rounded-3xl border-2 border-dashed border-[#EDE9FE] bg-[#F5F2FF]/50 p-8 text-center text-base font-bold text-[#5B21B6] lg:p-10 lg:text-lg">
                                            No rooms found on this floor
                                        </div>
                                    ) : (
                                        <div className="grid grid-cols-1 gap-2.5 lg:grid-cols-2 lg:gap-3.5">
                                            {modalVisibleRooms.map((room) => (
                                                <div
                                                    key={room.id}
                                                    className="flex h-auto min-h-[68px] items-center justify-between gap-2.5 rounded-2xl border border-[#EDE9FE] bg-white p-3 shadow-xs transition hover:border-[#7C3AED] hover:shadow-md lg:min-h-[96px] lg:gap-3 lg:rounded-3xl lg:p-4"
                                                >
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setSelectedDetailRoom(room);
                                                            setBuildingModalOpen(false);
                                                            setSelectedBuilding('');
                                                            setPopupSearch('');
                                                        }}
                                                        className="flex min-w-0 flex-1 items-center gap-2.5 text-left transition hover:opacity-85 active:scale-[0.99] lg:gap-3.5"
                                                    >
                                                        <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#F5F2FF] text-[#5B21B6] lg:h-12 lg:w-12 lg:rounded-2xl">
                                                            <svg className="h-5 w-5 lg:h-6 lg:w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                                                <path strokeLinecap="round" strokeLinejoin="round" d="M12 21s7-5.5 7-11a7 7 0 10-14 0c0 5.5 7 11 7 11z" />
                                                                <circle cx="12" cy="10" r="2.5" />
                                                            </svg>
                                                        </div>
                                                        <div className="min-w-0 flex-1">
                                                            <div className="break-words text-base font-bold leading-tight text-[#3B0764] lg:text-xl">
                                                                {formatDisplayName(room.name)}
                                                            </div>
                                                            {!room.can_route && (
                                                                <div className="mt-0.5 text-xs font-bold text-amber-700 lg:mt-1 lg:text-sm">
                                                                    Map only
                                                                </div>
                                                            )}
                                                        </div>
                                                    </button>

                                                    <div className="flex shrink-0 items-center gap-1.5 lg:gap-2">
                                                        <button
                                                            type="button"
                                                            aria-label={`Details for ${room.name}`}
                                                            onClick={() => {
                                                                setSelectedDetailRoom(room);
                                                                setBuildingModalOpen(false);
                                                                setSelectedBuilding('');
                                                                setPopupSearch('');
                                                            }}
                                                            className="flex h-10 min-h-[40px] w-10 min-w-[40px] shrink-0 items-center justify-center rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] text-base font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.96] lg:h-[56px] lg:min-h-[56px] lg:w-[56px] lg:rounded-2xl lg:text-xl"
                                                        >
                                                            ⓘ
                                                        </button>
                                                        {room.can_route && (
                                                            <button
                                                                type="button"
                                                                disabled={busyRoute}
                                                                onClick={() => {
                                                                    const next = [room];
                                                                    setDestinations(next);
                                                                    void calculateFromKiosk(next, routeMode);
                                                                    setBuildingModalOpen(false);
                                                                    setSelectedBuilding('');
                                                                    setPopupSearch('');
                                                                }}
                                                                className="inline-flex h-10 min-h-[40px] shrink-0 items-center justify-center rounded-xl bg-[#5B21B6] px-3.5 text-sm font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95] active:scale-[0.96] lg:min-h-[56px] lg:rounded-2xl lg:px-5 lg:text-lg"
                                                            >
                                                                <span className="hidden sm:inline">Go&nbsp;</span>
                                                                <span>→</span>
                                                            </button>
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* Room Info Modal Overlay (keeps current screen intact when tapping room name or ⓘ) */}
            {selectedDetailRoom && (
                <div
                    className="fixed inset-0 z-50 flex items-end justify-center bg-[#2E1065]/60 p-0 backdrop-blur-sm lg:items-center lg:p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="room-info-modal-title"
                >
                    <div className="animate-kiosk-fade w-full max-w-2xl space-y-5 rounded-t-3xl border border-[#EDE9FE] bg-white p-5 shadow-2xl lg:rounded-3xl lg:p-7">
                        <div className="flex items-center justify-between gap-3 border-b border-[#EDE9FE] pb-3.5">
                            <span className="rounded-full bg-[#EDE9FE] px-3.5 py-1 text-xs font-extrabold uppercase tracking-wide text-[#5B21B6] lg:text-sm">
                                {selectedDetailRoom.category}
                            </span>
                            <button
                                type="button"
                                aria-label="Close place details"
                                onClick={() => setSelectedDetailRoom(null)}
                                className="flex h-11 min-h-[44px] w-11 min-w-[44px] items-center justify-center rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] text-lg font-extrabold text-[#3B0764] transition hover:bg-[#EDE9FE] active:scale-[0.96] lg:min-h-[52px] lg:min-w-[52px] lg:rounded-2xl"
                            >
                                ✕
                            </button>
                        </div>

                        <div className="space-y-1.5">
                            <h2 id="room-info-modal-title" className="break-words text-2xl font-extrabold text-[#3B0764] lg:text-3xl">
                                {formatDisplayName(selectedDetailRoom.name)}
                            </h2>
                            <p className="text-base font-bold text-[#5B21B6] lg:text-xl">
                                {formatDisplayName(selectedDetailRoom.building_name)} · {formatDisplayName(selectedDetailRoom.floor_name)}
                            </p>
                        </div>

                        {/* Route Mode Choice */}
                        <div className="space-y-2.5">
                            <div className="text-xs font-extrabold uppercase tracking-wide text-[#5B21B6] lg:text-sm">
                                Route Type
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <button
                                    type="button"
                                    onClick={() => setRouteMode('standard')}
                                    className={`flex min-h-[64px] items-center gap-3 rounded-2xl border-2 p-3.5 text-left transition active:scale-[0.98] lg:min-h-20 lg:gap-4 lg:p-5 ${routeMode === 'standard'
                                        ? 'border-[#5B21B6] bg-[#F5F2FF] text-[#3B0764] shadow-sm'
                                        : 'border-[#EDE9FE] bg-white text-slate-800 hover:bg-[#F5F2FF]/40'
                                        }`}
                                >
                                    <svg className="h-6 w-6 shrink-0 text-[#5B21B6] lg:h-8 lg:w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                        <circle cx="13" cy="4.5" r="1.5" />
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M12 8l-2 5-3 6m5-11l3 4 3 1m-4 0l2 6" />
                                    </svg>
                                    <div>
                                        <div className="text-base font-extrabold lg:text-xl">Walking</div>
                                        <div className="text-xs font-medium text-slate-600 lg:text-base">Fastest path</div>
                                    </div>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setRouteMode('accessible')}
                                    className={`flex min-h-[64px] items-center gap-3 rounded-2xl border-2 p-3.5 text-left transition active:scale-[0.98] lg:min-h-20 lg:gap-4 lg:p-5 ${routeMode === 'accessible'
                                        ? 'border-emerald-600 bg-emerald-50 text-emerald-950 shadow-sm'
                                        : 'border-[#EDE9FE] bg-white text-slate-800 hover:bg-[#F5F2FF]/40'
                                        }`}
                                >
                                    <svg className="h-6 w-6 shrink-0 text-emerald-700 lg:h-8 lg:w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                        <circle cx="12" cy="4.5" r="1.5" />
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M10 8h4l1 5h4v2h-5l-1-3m-3 0a4 4 0 104 4" />
                                    </svg>
                                    <div>
                                        <div className="text-base font-extrabold lg:text-xl">Wheelchair</div>
                                        <div className="text-xs font-medium text-slate-600 lg:text-base">No stairs</div>
                                    </div>
                                </button>
                            </div>
                        </div>

                        <div className="flex flex-wrap gap-2.5 pt-1 lg:gap-3">
                            {selectedDetailRoom.can_route ? (
                                <>
                                    <button
                                        type="button"
                                        disabled={busyRoute}
                                        onClick={() => {
                                            const next = [selectedDetailRoom];
                                            setSelectedDetailRoom(null);
                                            setDestinations(next);
                                            void calculateFromKiosk(next, routeMode);
                                        }}
                                        className="inline-flex h-12 min-h-[48px] flex-1 items-center justify-center gap-2 rounded-2xl bg-[#5B21B6] px-5 text-base font-extrabold text-white shadow-md transition hover:bg-[#4C1D95] active:scale-[0.98] lg:min-h-16 lg:px-6 lg:text-xl"
                                    >
                                        <svg className="h-5 w-5 shrink-0 lg:h-6 lg:w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.5} aria-hidden="true">
                                            <path strokeLinecap="round" strokeLinejoin="round" d="M5 12h14m-6-6l6 6-6 6" />
                                        </svg>
                                        <span>Go →</span>
                                    </button>
                                    {destinations.length > 0 && (
                                        <button
                                            type="button"
                                            disabled={busyRoute}
                                            onClick={() => {
                                                const exists = destinations.some((d) => d.id === selectedDetailRoom.id);
                                                const next = exists
                                                    ? destinations
                                                    : [...destinations, selectedDetailRoom];
                                                setSelectedDetailRoom(null);
                                                setDestinations(next);
                                                void calculateFromKiosk(next, routeMode);
                                            }}
                                            className="inline-flex h-12 min-h-[48px] items-center justify-center gap-2 rounded-2xl border-2 border-[#5B21B6] bg-[#F5F2FF] px-5 text-base font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] active:scale-[0.98] lg:min-h-16 lg:px-6 lg:text-lg"
                                        >
                                            <span>+ Add Stop</span>
                                        </button>
                                    )}
                                </>
                            ) : (
                                <div className="w-full rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-center text-sm font-bold text-amber-800 lg:text-base">
                                    Map view only — not connected to a walkable path.
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {qrSession && <QrHandoffModal session={qrSession} onClose={() => setQrSession(null)} />}

            {/* Inactivity Countdown Prompt */}
            {countdownSeconds !== null && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-brand-900/75 p-6 backdrop-blur-xs"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="idle-countdown-title"
                >
                    <div className="w-full max-w-lg space-y-6 rounded-3xl border-4 border-accent-400 bg-white p-8 text-center shadow-2xl">
                        <h2 id="idle-countdown-title" className="text-3xl font-extrabold text-brand-900">
                            Still there?
                        </h2>
                        <p className="text-xl font-bold text-slate-700">
                            Starting over in{' '}
                            <span className="rounded-xl bg-amber-100 px-3 py-1 text-brand-900">
                                {countdownSeconds}s
                            </span>
                        </p>
                        <div className="grid grid-cols-2 gap-4 pt-2">
                            <button
                                type="button"
                                onClick={() => armIdleTimer()}
                                className="min-h-16 rounded-2xl bg-brand-700 px-5 text-xl font-extrabold text-white shadow-md transition hover:bg-brand-800 active:scale-[0.98]"
                            >
                                Keep Map
                            </button>
                            <button
                                type="button"
                                onClick={handleResetKiosk}
                                className="min-h-16 rounded-2xl border-2 border-brand-200 bg-brand-50 px-5 text-xl font-extrabold text-brand-900 transition hover:bg-brand-100 active:scale-[0.98]"
                            >
                                Start Over
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};
