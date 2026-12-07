import React, { useEffect, useState } from 'react';
import {
    extractPublicApiError,
    publicApi,
    type PublicOriginOption,
    type PublicPortalBootstrap,
    type PublicRoomResult,
    type PublicRouteResult,
    type QrSessionCreateResponse,
} from '../../lib/publicApi';
import { QrHandoffModal } from './QrHandoffModal';
import { RouteNavigator } from './RouteNavigator';

interface PublicCampusSearchAppProps {
    bootstrap: PublicPortalBootstrap;
}

export const PublicCampusSearchApp: React.FC<PublicCampusSearchAppProps> = ({ bootstrap }) => {
    const previewDraft = bootstrap.is_preview;
    const draftVersionId = bootstrap.is_preview ? bootstrap.map_version?.id ?? null : null;

    const [query, setQuery] = useState('');
    const [selectedBuilding, setSelectedBuilding] = useState('');
    const [routeMode, setRouteMode] = useState<'standard' | 'accessible'>('standard');
    const [origins, setOrigins] = useState<PublicOriginOption[]>([]);
    const [selectedOriginNodeId, setSelectedOriginNodeId] = useState<number | null>(null);
    const [rooms, setRooms] = useState<PublicRoomResult[]>([]);
    const [destinations, setDestinations] = useState<PublicRoomResult[]>([]);

    const [activeRoute, setActiveRoute] = useState<PublicRouteResult | null>(null);
    const [currentStepIndex, setCurrentStepIndex] = useState(0);
    const [confirmedSteps, setConfirmedSteps] = useState<number[]>([]);
    const [qrSession, setQrSession] = useState<QrSessionCreateResponse | null>(null);

    const [loadingRooms, setLoadingRooms] = useState(false);
    const [busyRoute, setBusyRoute] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    const previewQuerySuffix =
        previewDraft && draftVersionId
            ? `?preview_draft=1&draft_version_id=${draftVersionId}`
            : '';

    useEffect(() => {
        if (!bootstrap.map_version) return;
        let active = true;

        void publicApi
            .getOrigins({ preview_draft: previewDraft, draft_version_id: draftVersionId })
            .then((list) => {
                if (!active) return;
                setOrigins(list);
                if (list.length > 0 && selectedOriginNodeId === null) {
                    const preferred =
                        list.find((o) => o.kind === 'entrance') ??
                        list[0];
                    setSelectedOriginNodeId(preferred.node_id);
                }
            })
            .catch(() => {});

        return () => {
            active = false;
        };
    }, [bootstrap.map_version?.id, previewDraft, draftVersionId]);

    useEffect(() => {
        if (!bootstrap.map_version) return;
        let active = true;
        setLoadingRooms(true);

        const handle = setTimeout(() => {
            void publicApi
                .searchRooms({
                    q: query,
                    building: selectedBuilding || undefined,
                    preview_draft: previewDraft,
                    draft_version_id: draftVersionId,
                    log: query.trim().length >= 2,
                })
                .then((list) => {
                    if (active) {
                        setRooms(list);
                    }
                })
                .catch((err) => {
                    if (active) setErrorMessage(extractPublicApiError(err));
                })
                .finally(() => {
                    if (active) setLoadingRooms(false);
                });
        }, 180);

        return () => {
            active = false;
            clearTimeout(handle);
        };
    }, [query, selectedBuilding, bootstrap.map_version?.id, previewDraft, draftVersionId]);

    const runRoute = async (nextDestinations: PublicRoomResult[], nextMode: 'standard' | 'accessible') => {
        if (!selectedOriginNodeId || nextDestinations.length === 0) {
            setActiveRoute(null);
            return;
        }
        setBusyRoute(true);
        setErrorMessage(null);
        try {
            const originObj = origins.find((o) => o.node_id === selectedOriginNodeId);
            const result = await publicApi.calculateRoute({
                origin_node_id: selectedOriginNodeId,
                destination_room_ids: nextDestinations.map((d) => d.id),
                route_mode: nextMode,
                kiosk_id: originObj?.kiosk_id ?? null,
                preview_draft: previewDraft,
                draft_version_id: draftVersionId,
            });
            setActiveRoute(result);
            setCurrentStepIndex(0);
            setConfirmedSteps([]);
        } catch (err) {
            setErrorMessage(extractPublicApiError(err));
            setActiveRoute(null);
        } finally {
            setBusyRoute(false);
        }
    };

    const handleSelectSingleDestination = (room: PublicRoomResult) => {
        if (!room.can_route) {
            setErrorMessage(`"${room.name}" does not have a mapped doorway on the floor plan.`);
            return;
        }
        const nextList = [room];
        setDestinations(nextList);
        void runRoute(nextList, routeMode);
    };

    const handleAddStop = (room: PublicRoomResult) => {
        if (!room.can_route) {
            setErrorMessage(`"${room.name}" does not have a mapped doorway on the floor plan.`);
            return;
        }
        if (destinations.some((d) => d.id === room.id)) {
            return;
        }
        const nextList = [...destinations, room];
        setDestinations(nextList);
        void runRoute(nextList, routeMode);
    };

    const handleRemoveStop = (roomId: number) => {
        const nextList = destinations.filter((d) => d.id !== roomId);
        setDestinations(nextList);
        void runRoute(nextList, routeMode);
    };

    const handleToggleMode = (mode: 'standard' | 'accessible') => {
        setRouteMode(mode);
        if (destinations.length > 0) {
            void runRoute(destinations, mode);
        }
    };

    const handleOpenQr = async () => {
        if (!selectedOriginNodeId || destinations.length === 0) return;
        setBusyRoute(true);
        setErrorMessage(null);
        try {
            const originObj = origins.find((o) => o.node_id === selectedOriginNodeId);
            const created = await publicApi.createQrSession({
                origin_node_id: selectedOriginNodeId,
                destination_room_ids: destinations.map((d) => d.id),
                route_mode: routeMode,
                kiosk_id: originObj?.kiosk_id ?? null,
                preview_draft: previewDraft,
                draft_version_id: draftVersionId,
            });
            setQrSession(created);
        } catch (err) {
            setErrorMessage(extractPublicApiError(err));
        } finally {
            setBusyRoute(false);
        }
    };

    if (!bootstrap.map_version) {
        return (
            <div className="mx-auto max-w-3xl px-4 py-12">
                <div className="space-y-4 rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm">
                    <h1 className="text-2xl font-bold text-slate-900">FindMonarchs Campus Directory</h1>
                    <p className="text-sm text-slate-600">
                        The campus map is currently under administration verification and has not been published live
                        yet.
                    </p>
                    <div className="flex flex-wrap justify-center gap-3 pt-2">
                        <a
                            href="/login"
                            className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                        >
                            Administrator Sign In
                        </a>
                        <a
                            href="/kiosk"
                            className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            Kiosk Directory
                        </a>
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div className="mx-auto max-w-[1520px] space-y-4 px-4 py-4">
            {/* Public Header */}
            <header className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-5 py-3 shadow-sm">
                <div>
                    <div className="flex items-center gap-2">
                        <h1 className="text-lg font-extrabold tracking-tight text-slate-900">
                            FindMonarchs Campus Directory
                        </h1>
                        <span
                            className={`rounded-full px-2.5 py-0.5 text-[11px] font-bold ${
                                previewDraft
                                    ? 'bg-amber-100 text-amber-900'
                                    : 'bg-emerald-100 text-emerald-800'
                            }`}
                        >
                            {previewDraft
                                ? `ADMIN DRAFT PREVIEW (v${bootstrap.map_version.version_number})`
                                : `Published v${bootstrap.map_version.version_number}`}
                        </span>
                    </div>
                    <p className="text-xs text-slate-600">
                        Search Southville International School and Colleges rooms, offices, clinics, and buildings.
                    </p>
                </div>

                <nav className="flex flex-wrap items-center gap-2 text-xs font-semibold">
                    <a
                        href={`/kiosk${previewQuerySuffix}`}
                        className="rounded-lg border border-slate-300 bg-slate-50 px-3 py-1.5 text-slate-800 hover:bg-slate-100"
                    >
                        Open Kiosk Mode
                    </a>
                    <a
                        href="/login"
                        className="rounded-lg border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-100"
                    >
                        Staff / Admin Login
                    </a>
                </nav>
            </header>

            {errorMessage && (
                <div className="rounded-xl border border-rose-300 bg-rose-50 px-4 py-2.5 text-xs font-medium text-rose-800">
                    {errorMessage}
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-[410px_minmax(0,1fr)]">
                {/* Left Search & Origin Controls */}
                <aside className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    {/* Origin Picker */}
                    <div className="space-y-1">
                        <label
                            htmlFor="public-origin-select"
                            className="block text-xs font-bold uppercase tracking-wider text-slate-600"
                        >
                            Starting Location
                        </label>
                        <select
                            id="public-origin-select"
                            value={selectedOriginNodeId ?? ''}
                            onChange={(e) => setSelectedOriginNodeId(Number(e.target.value) || null)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-900"
                        >
                            {origins.map((orig) => (
                                <option key={`${orig.kind}-${orig.node_id}`} value={orig.node_id}>
                                    {orig.label} ({orig.building_name} — {orig.floor_name})
                                </option>
                            ))}
                        </select>
                    </div>

                    {/* Wheelchair Mode Toggle */}
                    <div className="grid grid-cols-2 gap-1.5 rounded-lg bg-slate-100 p-1 text-xs font-semibold">
                        <button
                            type="button"
                            onClick={() => handleToggleMode('standard')}
                            className={`rounded-md py-1.5 transition ${
                                routeMode === 'standard'
                                    ? 'bg-white text-slate-900 shadow-sm'
                                    : 'text-slate-600 hover:text-slate-900'
                            }`}
                        >
                            Standard Walking
                        </button>
                        <button
                            type="button"
                            onClick={() => handleToggleMode('accessible')}
                            className={`rounded-md py-1.5 transition ${
                                routeMode === 'accessible'
                                    ? 'bg-emerald-600 text-white shadow-sm'
                                    : 'text-slate-600 hover:text-slate-900'
                            }`}
                        >
                            Wheelchair Accessible
                        </button>
                    </div>

                    {/* Search Input */}
                    <div className="space-y-2">
                        <input
                            type="search"
                            aria-label="Search campus rooms and facilities"
                            placeholder="Search room #, office, lab, restroom, Clinic..."
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-sky-500 focus:outline-none"
                        />

                        {/* Building Filter Pills */}
                        <div className="flex flex-wrap gap-1">
                            <button
                                type="button"
                                onClick={() => setSelectedBuilding('')}
                                className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                                    selectedBuilding === ''
                                        ? 'bg-slate-900 text-white'
                                        : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                                }`}
                            >
                                All ({bootstrap.buildings.length})
                            </button>
                            {bootstrap.buildings.map((b) => (
                                <button
                                    key={b.code}
                                    type="button"
                                    onClick={() => setSelectedBuilding(b.code)}
                                    className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                                        selectedBuilding === b.code
                                            ? 'bg-sky-600 text-white'
                                            : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                                    }`}
                                >
                                    {b.name}
                                </button>
                            ))}
                        </div>
                    </div>

                    {/* Selected Multi-Stop Queue */}
                    {destinations.length > 0 && (
                        <div className="space-y-1.5 rounded-xl border border-emerald-200 bg-emerald-50/70 p-2.5">
                            <div className="flex items-center justify-between text-[11px] font-bold uppercase text-emerald-900">
                                <span>Selected Route Stop(s) ({destinations.length})</span>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setDestinations([]);
                                        setActiveRoute(null);
                                    }}
                                    className="text-rose-700 hover:underline"
                                >
                                    Clear
                                </button>
                            </div>
                            <div className="space-y-1">
                                {destinations.map((dest, idx) => (
                                    <div
                                        key={dest.id}
                                        className="flex items-center justify-between gap-2 rounded bg-white px-2.5 py-1 text-xs shadow-xs"
                                    >
                                        <span className="truncate font-semibold text-slate-900">
                                            {idx + 1}. {dest.name} ({dest.building_code})
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => handleRemoveStop(dest.id)}
                                            className="text-xs font-bold text-rose-600 hover:text-rose-800"
                                        >
                                            ×
                                        </button>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Search Results List */}
                    <div className="space-y-1.5">
                        <div className="flex items-center justify-between text-[11px] font-bold uppercase tracking-wider text-slate-500">
                            <span>Directory Results ({rooms.length})</span>
                            {loadingRooms && <span className="text-sky-600">Searching...</span>}
                        </div>

                        <div className="max-h-[430px] space-y-1.5 overflow-y-auto pr-1">
                            {rooms.length === 0 && !loadingRooms && (
                                <div className="rounded-lg border border-dashed border-slate-200 p-4 text-center text-xs text-slate-500">
                                    No public rooms matched your search.
                                </div>
                            )}

                            {rooms.map((room) => (
                                <div
                                    key={room.id}
                                    className="flex items-start justify-between gap-2 rounded-xl border border-slate-200 bg-white p-2.5 hover:border-sky-300"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="text-xs font-bold text-slate-900">{room.name}</span>
                                            <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium uppercase text-slate-600">
                                                {room.category}
                                            </span>
                                        </div>
                                        <div className="mt-0.5 text-[11px] font-medium text-sky-800">
                                            {room.building_name} · {room.floor_name}
                                        </div>
                                        {room.aliases_json.length > 0 && (
                                            <div className="truncate text-[10px] text-slate-500">
                                                Also: {room.aliases_json.join(', ')}
                                            </div>
                                        )}
                                        {!room.can_route && (
                                            <div className="mt-0.5 text-[10px] font-semibold text-amber-700">
                                                No doorway recorded on plan
                                            </div>
                                        )}
                                    </div>

                                    {room.can_route && (
                                        <div className="flex shrink-0 flex-col gap-1">
                                            <button
                                                type="button"
                                                disabled={busyRoute}
                                                onClick={() => handleSelectSingleDestination(room)}
                                                className="rounded-md bg-sky-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-sky-700"
                                            >
                                                Route
                                            </button>
                                            {destinations.length > 0 && (
                                                <button
                                                    type="button"
                                                    disabled={busyRoute}
                                                    onClick={() => handleAddStop(room)}
                                                    className="rounded-md border border-slate-300 px-2 py-0.5 text-[10px] font-semibold text-slate-700 hover:bg-slate-50"
                                                >
                                                    + Stop
                                                </button>
                                            )}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                </aside>

                {/* Right Map Navigator Area */}
                <main className="min-w-0">
                    {activeRoute ? (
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
                            onOpenQr={handleOpenQr}
                            busy={busyRoute}
                        />
                    ) : (
                        <div className="flex min-h-[520px] flex-col items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center shadow-sm">
                            <h2 className="text-base font-bold text-slate-800">
                                Select a Destination Room or Landmark
                            </h2>
                            <p className="mt-1 max-w-md text-xs text-slate-600">
                                Pick your starting campus point and click <strong>Route</strong> beside any room,
                                restroom, Clinic, or Monarchs Park on the left to view highlighted step-by-step floor
                                plans or generate a mobile QR code.
                            </p>
                        </div>
                    )}
                </main>
            </div>

            {qrSession && <QrHandoffModal session={qrSession} onClose={() => setQrSession(null)} />}
        </div>
    );
};
