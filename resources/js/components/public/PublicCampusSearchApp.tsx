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

const PUBLIC_LOWER_WORDS = new Set(['of', 'the', 'and', 'for', 'in', 'on', 'at', 'to', 'a', 'an']);
const PUBLIC_ACRONYMS = new Set(['HR', 'CR', 'OSAD', 'SISC', 'IT', 'PE', 'AV', 'TV', 'ID', 'QR', 'STEM', 'ABM', 'HUMSS']);

function formatPublicDisplayName(value: string): string {
    const trimmed = value.trim();
    if (!trimmed) return '';
    const isAllCaps = trimmed === trimmed.toUpperCase() && /[A-Z]/.test(trimmed);
    if (!isAllCaps) return trimmed;
    return trimmed
        .split(/(\s+|\/|-|\(|\))/)
        .map((part, idx) => {
            if (!/[A-Za-z]/.test(part)) return part;
            const upper = part.toUpperCase();
            if (PUBLIC_ACRONYMS.has(upper)) return upper;
            const lower = part.toLowerCase();
            if (idx > 0 && PUBLIC_LOWER_WORDS.has(lower)) return lower;
            return lower.charAt(0).toUpperCase() + lower.slice(1);
        })
        .join('');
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
            .catch(() => { });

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
            <div className="mx-auto max-w-3xl px-6 py-16">
                <div className="space-y-5 rounded-3xl border border-[#EDE9FE] bg-white p-10 text-center shadow-[0_12px_32px_-8px_rgba(91,33,182,0.18)]">
                    <div className="mx-auto flex h-24 w-24 items-center justify-center rounded-2xl border border-[#EDE9FE] bg-white p-2 shadow-sm">
                        <img
                            src="/images/logo.jpg"
                            alt="School Logo"
                            className="h-full w-full rounded-xl object-cover"
                        />
                    </div>
                    <h1 className="text-3xl font-extrabold text-[#3B0764]">Campus Directory</h1>
                    <p className="text-lg font-medium text-slate-600">
                        The campus map is not published yet.
                    </p>
                </div>
            </div>
        );
    }

    return (
        <div className="mx-auto max-w-full space-y-4 overflow-x-hidden px-4 py-4 text-sm lg:max-w-[1600px] lg:space-y-5 lg:px-5 lg:py-5 lg:text-lg">
            {/* Public Header */}
            <header className="flex flex-col gap-3 rounded-3xl bg-gradient-to-r from-[#3B0764] via-[#5B21B6] to-[#7C3AED] px-4 py-3.5 text-white shadow-[0_12px_32px_-8px_rgba(91,33,182,0.35)] lg:flex-row lg:items-center lg:justify-between lg:gap-4 lg:px-6 lg:py-5">
                <div className="flex min-w-0 items-center gap-3 lg:gap-4">
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white p-1 shadow-md lg:h-18 lg:w-18 lg:rounded-2xl lg:p-1.5">
                        <img
                            src="/images/logo.jpg"
                            alt="School Logo"
                            className="h-full w-full rounded-lg object-cover lg:rounded-xl"
                        />
                    </div>
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-xl font-extrabold tracking-tight text-white lg:text-3xl">
                                Campus Directory
                            </h1>
                            {previewDraft && (
                                <span className="rounded-full bg-[#FBBF24] px-3 py-0.5 text-xs font-extrabold text-[#3B0764] lg:px-3.5 lg:text-sm">
                                    Preview
                                </span>
                            )}
                        </div>
                        <p className="text-xs font-medium text-purple-100 lg:text-lg">
                            Find rooms, offices, and campus spots
                        </p>
                    </div>
                </div>
            </header>

            {errorMessage && (
                <div className="rounded-3xl border-2 border-rose-300 bg-rose-50 px-4 py-3 text-sm font-bold text-rose-900 shadow-xs lg:px-5 lg:py-3.5 lg:text-lg">
                    {errorMessage}
                </div>
            )}

            <div className={`flex flex-col gap-4 lg:grid lg:gap-5 ${activeRoute ? 'lg:grid-cols-[380px_minmax(0,1fr)]' : 'lg:grid-cols-[440px_minmax(0,1fr)]'}`}>
                {/* Left Search & Origin Controls (placed below Map & Steps on mobile route view) */}
                <aside className={`min-w-0 space-y-4 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:p-5 ${activeRoute ? 'order-2 lg:order-1' : 'order-1'}`}>
                    {/* Origin Picker */}
                    <div className="space-y-1.5">
                        <label
                            htmlFor="public-origin-select"
                            className="block text-base font-extrabold uppercase tracking-wide text-[#5B21B6]"
                        >
                            Starting Point
                        </label>
                        <select
                            id="public-origin-select"
                            value={selectedOriginNodeId ?? ''}
                            onChange={(e) => setSelectedOriginNodeId(Number(e.target.value) || null)}
                            className="min-h-[56px] w-full rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 px-4 py-2.5 text-base font-semibold text-[#3B0764] focus:border-[#5B21B6] focus:bg-white focus:outline-none"
                        >
                            {origins.map((orig) => (
                                <option key={`${orig.kind}-${orig.node_id}`} value={orig.node_id}>
                                    {formatPublicDisplayName(orig.label)} ({formatPublicDisplayName(orig.building_name)} — {formatPublicDisplayName(orig.floor_name)})
                                </option>
                            ))}
                        </select>
                    </div>

                    {/* Wheelchair Mode Toggle */}
                    <div className="grid grid-cols-2 gap-2 rounded-2xl bg-[#F5F2FF] p-1.5 text-base font-bold">
                        <button
                            type="button"
                            onClick={() => handleToggleMode('standard')}
                            className={`flex min-h-[56px] items-center justify-center gap-2 rounded-xl px-3 transition active:scale-[0.98] ${routeMode === 'standard'
                                ? 'bg-[#5B21B6] text-white shadow-sm'
                                : 'text-[#3B0764] hover:bg-[#EDE9FE]'
                                }`}
                        >
                            <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                <circle cx="13" cy="4.5" r="1.5" />
                                <path strokeLinecap="round" strokeLinejoin="round" d="M12 8l-2 5-3 6m5-11l3 4 3 1m-4 0l2 6" />
                            </svg>
                            <span>Walking</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => handleToggleMode('accessible')}
                            className={`flex min-h-[56px] items-center justify-center gap-2 rounded-xl px-3 transition active:scale-[0.98] ${routeMode === 'accessible'
                                ? 'bg-emerald-600 text-white shadow-sm'
                                : 'text-[#3B0764] hover:bg-[#EDE9FE]'
                                }`}
                        >
                            <svg className="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                <circle cx="12" cy="4.5" r="1.5" />
                                <path strokeLinecap="round" strokeLinejoin="round" d="M10 8h4l1 5h4v2h-5l-1-3m-3 0a4 4 0 104 4" />
                            </svg>
                            <span>Wheelchair</span>
                        </button>
                    </div>

                    {/* Search Input */}
                    <div className="space-y-3">
                        <div className="relative flex items-center">
                            <svg
                                className="pointer-events-none absolute left-4 h-6 w-6 text-[#5B21B6]"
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
                                aria-label="Search campus rooms and facilities"
                                placeholder="Search room, office, or restroom..."
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                className="h-12 min-h-[48px] w-full min-w-0 rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 py-2 pl-12 pr-4 text-base font-semibold text-[#3B0764] placeholder:text-brand-400 focus:border-[#5B21B6] focus:bg-white focus:outline-none lg:min-h-[58px] lg:py-2.5 lg:text-lg"
                            />
                        </div>

                        {/* Building Filter Pills */}
                        <div className="flex flex-wrap gap-1.5 lg:gap-2">
                            <button
                                type="button"
                                onClick={() => setSelectedBuilding('')}
                                className={`min-h-[40px] rounded-xl px-3.5 text-sm font-bold transition active:scale-[0.98] lg:min-h-[48px] lg:rounded-2xl lg:px-4 lg:text-base ${selectedBuilding === ''
                                    ? 'bg-[#5B21B6] text-white shadow-sm'
                                    : 'border border-[#EDE9FE] bg-[#F5F2FF] text-[#3B0764] hover:bg-[#EDE9FE]'
                                    }`}
                            >
                                All ({bootstrap.buildings.length})
                            </button>
                            {bootstrap.buildings.map((b) => (
                                <button
                                    key={b.code}
                                    type="button"
                                    onClick={() => setSelectedBuilding(b.code)}
                                    className={`min-h-[40px] rounded-xl px-3.5 text-sm font-bold transition active:scale-[0.98] lg:min-h-[48px] lg:rounded-2xl lg:px-4 lg:text-base ${selectedBuilding === b.code
                                        ? 'bg-[#5B21B6] text-white shadow-sm'
                                        : 'border border-[#EDE9FE] bg-[#F5F2FF] text-[#3B0764] hover:bg-[#EDE9FE]'
                                        }`}
                                >
                                    {formatPublicDisplayName(b.name)}
                                </button>
                            ))}
                        </div>
                    </div>

                    {/* Selected Multi-Stop Queue */}
                    {destinations.length > 0 && (
                        <div className="space-y-2.5 rounded-3xl border-2 border-[#EDE9FE] bg-[#F5F2FF] p-4">
                            <div className="flex items-center justify-between text-base font-extrabold text-[#3B0764]">
                                <span>Your Stops ({destinations.length})</span>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setDestinations([]);
                                        setActiveRoute(null);
                                    }}
                                    className="min-h-10 rounded-xl px-3 text-base font-bold text-rose-700 hover:bg-rose-100"
                                >
                                    Clear
                                </button>
                            </div>
                            <div className="space-y-2">
                                {destinations.map((dest, idx) => (
                                    <div
                                        key={dest.id}
                                        className="flex items-center justify-between gap-2 rounded-2xl border border-[#EDE9FE] bg-white px-3.5 py-2.5 text-base shadow-2xs"
                                    >
                                        <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[#5B21B6] text-xs font-extrabold text-white">
                                            {idx + 1}
                                        </span>
                                        <span className="min-w-0 flex-1 truncate font-bold text-[#3B0764]">
                                            {formatPublicDisplayName(dest.name)}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => handleRemoveStop(dest.id)}
                                            className="min-h-10 min-w-10 rounded-xl bg-rose-100 px-3 text-base font-extrabold text-rose-700 hover:bg-rose-200"
                                        >
                                            ×
                                        </button>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Search Results List */}
                    <div className="space-y-2.5">
                        <div className="flex items-center justify-between text-base font-extrabold uppercase tracking-wide text-[#5B21B6]">
                            <span>Results ({rooms.length})</span>
                            {loadingRooms && <span className="text-sm font-bold text-[#7C3AED]">Searching...</span>}
                        </div>

                        <div className="max-h-[440px] space-y-2.5 overflow-y-auto pr-1">
                            {rooms.length === 0 && !loadingRooms && (
                                <div className="rounded-3xl border-2 border-dashed border-[#EDE9FE] bg-[#F5F2FF]/40 p-6 text-center text-lg font-medium text-slate-600">
                                    No matching places found.
                                </div>
                            )}

                            {rooms.map((room) => (
                                <div
                                    key={room.id}
                                    className="flex items-center justify-between gap-2.5 rounded-2xl border border-[#EDE9FE] bg-white p-3 shadow-2xs transition hover:border-[#7C3AED] lg:gap-3 lg:rounded-3xl lg:p-4"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-1.5 lg:gap-2">
                                            <span className="break-words text-base font-bold text-[#3B0764] lg:text-lg lg:font-extrabold">
                                                {formatPublicDisplayName(room.name)}
                                            </span>
                                            <span className="rounded-full bg-[#F5F2FF] px-2 py-0.5 text-xs font-bold uppercase text-[#5B21B6] lg:px-2.5">
                                                {room.category}
                                            </span>
                                        </div>
                                        <div className="mt-0.5 text-xs font-semibold text-[#5B21B6] lg:text-base">
                                            {formatPublicDisplayName(room.building_name)} · {formatPublicDisplayName(room.floor_name)}
                                        </div>
                                        {!room.can_route && (
                                            <div className="mt-0.5 text-xs font-bold text-amber-700 lg:text-sm">
                                                Map only
                                            </div>
                                        )}
                                    </div>

                                    {room.can_route && (
                                        <div className="flex shrink-0 flex-col gap-1.5">
                                            <button
                                                type="button"
                                                disabled={busyRoute}
                                                onClick={() => handleSelectSingleDestination(room)}
                                                className="min-h-[40px] rounded-xl bg-[#5B21B6] px-4 text-sm font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95] active:scale-[0.98] lg:min-h-[56px] lg:rounded-2xl lg:px-5 lg:text-base"
                                            >
                                                Route
                                            </button>
                                            {destinations.length > 0 && (
                                                <button
                                                    type="button"
                                                    disabled={busyRoute}
                                                    onClick={() => handleAddStop(room)}
                                                    className="min-h-[40px] rounded-xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-3.5 text-xs font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] lg:min-h-[48px] lg:rounded-2xl lg:px-4 lg:text-sm"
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
                <main className={`min-w-0 ${activeRoute ? 'order-1 lg:order-2' : 'order-2'}`}>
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
                            touchLarge={true}
                            busy={busyRoute}
                        />
                    ) : (
                        <div className="flex min-h-[540px] flex-col items-center justify-center rounded-3xl border-2 border-dashed border-[#EDE9FE] bg-white p-10 text-center shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)]">
                            <div className="mb-4 flex h-16 w-16 items-center justify-center rounded-2xl bg-[#F5F2FF] text-[#5B21B6]">
                                <svg className="h-9 w-9" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                    <path strokeLinecap="round" strokeLinejoin="round" d="M9 20l-5-2V6l5 2m0 12l6-2m-6 2V8m6 8l5 2V6l-5-2m0 12V4M9 8l6-4" />
                                </svg>
                            </div>
                            <h2 className="text-2xl font-extrabold text-[#3B0764]">
                                Pick a Destination
                            </h2>
                            <p className="mt-2 max-w-md text-lg font-medium text-slate-600">
                                Choose a starting point and tap <strong className="text-[#5B21B6]">Route</strong> beside any room or landmark to see step-by-step directions.
                            </p>
                        </div>
                    )}
                </main>
            </div>

            {qrSession && <QrHandoffModal session={qrSession} onClose={() => setQrSession(null)} />}
        </div>
    );
};
