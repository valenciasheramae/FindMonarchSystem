import React, { useEffect, useMemo, useState } from 'react';
import {
    extractPublicApiError,
    publicApi,
    type MobileNavBootstrap,
    type PublicRoomResult,
    type RelocateLocationOption,
} from '../../lib/publicApi';
import { RouteNavigator } from '../public/RouteNavigator';

interface MobileSessionAppProps {
    bootstrap: MobileNavBootstrap;
}

const MOBILE_LOWER_WORDS = new Set(['of', 'the', 'and', 'for', 'in', 'on', 'at', 'to', 'a', 'an']);
const MOBILE_ACRONYMS = new Set(['HR', 'CR', 'OSAD', 'SISC', 'IT', 'PE', 'AV', 'TV', 'ID', 'QR', 'STEM', 'ABM', 'HUMSS']);

function formatMobileDisplayName(value: string): string {
    const trimmed = value.trim();
    if (!trimmed) return '';
    const isAllCaps = trimmed === trimmed.toUpperCase() && /[A-Z]/.test(trimmed);
    if (!isAllCaps) return trimmed;
    return trimmed
        .split(/(\s+|\/|-|\(|\))/)
        .map((part, idx) => {
            if (!/[A-Za-z]/.test(part)) return part;
            const upper = part.toUpperCase();
            if (MOBILE_ACRONYMS.has(upper)) return upper;
            const lower = part.toLowerCase();
            if (idx > 0 && MOBILE_LOWER_WORDS.has(lower)) return lower;
            return lower.charAt(0).toUpperCase() + lower.slice(1);
        })
        .join('');
}

export const MobileSessionApp: React.FC<MobileSessionAppProps> = ({ bootstrap }) => {
    const [sessionState, setSessionState] = useState<MobileNavBootstrap>(bootstrap);
    const [busy, setBusy] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    const [showAddStop, setShowAddStop] = useState(false);
    const [followUpQuery, setFollowUpQuery] = useState('');
    const [followUpRooms, setFollowUpRooms] = useState<PublicRoomResult[]>([]);

    const [showNeedHelpModal, setShowNeedHelpModal] = useState(false);
    const [relocateQuery, setRelocateQuery] = useState('');
    const [locations, setLocations] = useState<RelocateLocationOption[]>([]);
    const [loadingLocations, setLoadingLocations] = useState(false);

    const [showEndConfirm, setShowEndConfirm] = useState(false);

    // Re-sync server session state cleanly whenever mobile browser wakes up or returns to foreground
    useEffect(() => {
        if (sessionState.state !== 'active' || !sessionState.token) return;
        const token = sessionState.token;

        const syncFromServer = () => {
            if (document.visibilityState === 'hidden') return;
            void publicApi
                .getSessionState(token)
                .then((fresh) => {
                    setSessionState(fresh);
                })
                .catch((err) => {
                    const status = (err as { response?: { status?: number; data?: MobileNavBootstrap } })?.response?.status;
                    const data = (err as { response?: { data?: MobileNavBootstrap } })?.response?.data;
                    if (status === 410) {
                        setSessionState({
                            state: 'expired',
                            end_reason: data?.end_reason ?? 'expired',
                            message:
                                data?.message ??
                                'This navigation session has ended or passed its strict 8-hour limit.',
                        });
                    }
                });
        };

        window.addEventListener('focus', syncFromServer);
        document.addEventListener('visibilitychange', syncFromServer);
        return () => {
            window.removeEventListener('focus', syncFromServer);
            document.removeEventListener('visibilitychange', syncFromServer);
        };
    }, [sessionState.state, sessionState.token]);

    useEffect(() => {
        if (!showAddStop || sessionState.state !== 'active' || !sessionState.token) return;
        let active = true;
        const handle = setTimeout(() => {
            void publicApi
                .searchRooms({
                    q: followUpQuery,
                    session: sessionState.token,
                    log: followUpQuery.trim().length >= 2,
                })
                .then((list) => {
                    if (active) setFollowUpRooms(list.filter((r) => r.can_route));
                })
                .catch((err) => {
                    if (active) setErrorMessage(extractPublicApiError(err));
                });
        }, 180);

        return () => {
            active = false;
            clearTimeout(handle);
        };
    }, [showAddStop, followUpQuery, sessionState.state, sessionState.token]);

    const filteredLocations = useMemo(() => {
        const q = relocateQuery.trim().toLowerCase();
        if (!q) return locations;
        return locations.filter((loc) =>
            `${loc.label} ${loc.building_name} ${loc.building_code} ${loc.floor_name}`.toLowerCase().includes(q),
        );
    }, [locations, relocateQuery]);

    if (sessionState.state !== 'active' || !sessionState.route || !sessionState.token) {
        return (
            <div className="mx-auto max-w-lg px-5 py-14">
                <div className="space-y-5 rounded-3xl border border-[#EDE9FE] bg-white p-8 text-center shadow-[0_12px_32px_-8px_rgba(91,33,182,0.18)]">
                    <div className="mx-auto flex h-20 w-20 items-center justify-center rounded-2xl border border-[#EDE9FE] bg-white p-1.5 shadow-sm">
                        <img
                            src="/images/logo.jpg"
                            alt="School Logo"
                            className="h-full w-full rounded-xl object-cover"
                        />
                    </div>
                    <span className="inline-block rounded-full bg-[#FBBF24] px-4 py-1 text-sm font-extrabold text-[#3B0764]">
                        {sessionState.state === 'expired' ? 'Directions Ended' : 'Link Unavailable'}
                    </span>
                    <h1 className="text-2xl font-extrabold text-[#3B0764]">
                        Route Unavailable
                    </h1>
                    <p className="text-lg font-medium text-slate-600">
                        {sessionState.message ?? 'This route link has ended.'}
                    </p>
                    <a
                        href="/"
                        className="inline-flex min-h-[56px] w-full items-center justify-center rounded-2xl bg-[#5B21B6] px-6 text-lg font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95]"
                    >
                        Start New Search
                    </a>
                </div>
            </div>
        );
    }

    const token = sessionState.token;
    const expiresText = sessionState.expires_at
        ? new Date(sessionState.expires_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
        : '';

    const handleSessionApiError = (err: unknown) => {
        const status = (err as { response?: { status?: number; data?: MobileNavBootstrap } })?.response?.status;
        const data = (err as { response?: { data?: MobileNavBootstrap } })?.response?.data;
        if (status === 410) {
            setSessionState({
                state: 'expired',
                end_reason: data?.end_reason ?? 'expired',
                message: data?.message ?? 'This navigation link has ended or expired after 8 hours.',
            });
            return;
        }
        setErrorMessage(extractPublicApiError(err));
    };

    const handleSelectStep = async (stepIndex: number) => {
        setBusy(true);
        setErrorMessage(null);
        try {
            const next = await publicApi.updateSessionProgress(token, {
                action: 'set_step',
                step_index: stepIndex,
            });
            setSessionState(next);
        } catch (err) {
            handleSessionApiError(err);
        } finally {
            setBusy(false);
        }
    };

    const handleConfirmStep = async (stepIndex: number) => {
        setBusy(true);
        setErrorMessage(null);
        try {
            const next = await publicApi.updateSessionProgress(token, {
                action: 'confirm_step',
                step_index: stepIndex,
            });
            setSessionState(next);
        } catch (err) {
            handleSessionApiError(err);
        } finally {
            setBusy(false);
        }
    };

    const handleAddDestination = async (roomId: number) => {
        setBusy(true);
        setErrorMessage(null);
        try {
            const next = await publicApi.updateSessionProgress(token, {
                action: 'add_destination',
                destination_room_id: roomId,
                route_mode: sessionState.route_mode ?? 'standard',
            });
            setSessionState(next);
            setShowAddStop(false);
            setFollowUpQuery('');
        } catch (err) {
            handleSessionApiError(err);
        } finally {
            setBusy(false);
        }
    };

    const handleOpenNeedHelp = async () => {
        setShowNeedHelpModal(true);
        setErrorMessage(null);
        if (locations.length > 0) return;

        setLoadingLocations(true);
        try {
            const list = await publicApi.getRelocateLocations(token);
            setLocations(list);
        } catch (err) {
            handleSessionApiError(err);
            setShowNeedHelpModal(false);
        } finally {
            setLoadingLocations(false);
        }
    };

    const handleRelocateFromNode = async (nodeId: number) => {
        setBusy(true);
        setErrorMessage(null);
        try {
            const next = await publicApi.updateSessionProgress(token, {
                action: 'relocate',
                current_node_id: nodeId,
                route_mode: sessionState.route_mode ?? 'standard',
            });
            setSessionState(next);
            setShowNeedHelpModal(false);
            setRelocateQuery('');
        } catch (err) {
            handleSessionApiError(err);
        } finally {
            setBusy(false);
        }
    };

    const confirmEndSessionNow = async () => {
        setBusy(true);
        try {
            await publicApi.updateSessionProgress(token, { action: 'end_session' });
            setShowEndConfirm(false);
            setSessionState({
                state: 'expired',
                end_reason: 'user_ended',
                message: 'Your guided navigation session has been ended.',
            });
        } catch (err) {
            handleSessionApiError(err);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="mx-auto max-w-full space-y-4 overflow-x-hidden px-4 py-4 text-sm lg:max-w-5xl lg:space-y-5 lg:text-lg">
            {/* Persistent Always-Reachable Mobile Header */}
            <header className="sticky top-2 z-20 flex flex-col gap-2.5 rounded-3xl bg-gradient-to-r from-[#3B0764] via-[#5B21B6] to-[#7C3AED] px-4 py-3 text-white shadow-[0_12px_32px_-8px_rgba(91,33,182,0.35)] lg:flex-row lg:items-center lg:justify-between lg:gap-3 lg:px-5 lg:py-4">
                <div className="flex min-w-0 items-center gap-3 lg:gap-3.5">
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white p-1 shadow-md lg:h-14 lg:w-14 lg:rounded-2xl">
                        <img
                            src="/images/logo.jpg"
                            alt="School Logo"
                            className="h-full w-full rounded-lg object-cover lg:rounded-xl"
                        />
                    </div>
                    <div className="min-w-0">
                        <h1 className="text-lg font-extrabold tracking-tight text-white lg:text-2xl">
                            Your Directions
                        </h1>
                        <p className="truncate text-xs font-medium text-purple-100 lg:text-base">
                            Active until {expiresText}
                        </p>
                    </div>
                </div>

                <div className="grid w-full grid-cols-2 gap-2 lg:flex lg:w-auto lg:flex-wrap lg:items-center lg:gap-2.5">
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => setShowAddStop((v) => !v)}
                        className="h-10 min-h-[40px] rounded-xl border-2 border-white/30 bg-white/15 px-3 text-sm font-extrabold text-white transition hover:bg-white/25 active:scale-[0.98] lg:h-auto lg:min-h-[56px] lg:rounded-2xl lg:px-5 lg:text-lg"
                    >
                        {showAddStop ? 'Close' : '+ Add Stop'}
                    </button>
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => setShowEndConfirm(true)}
                        className="h-10 min-h-[40px] rounded-xl bg-[#FBBF24] px-3 text-sm font-extrabold text-[#3B0764] shadow-sm transition hover:bg-amber-300 active:scale-[0.98] lg:h-auto lg:min-h-[56px] lg:rounded-2xl lg:px-5 lg:text-lg"
                    >
                        End
                    </button>
                </div>
            </header>

            {errorMessage && (
                <div className="rounded-3xl border-2 border-rose-300 bg-rose-50 px-4 py-3 text-sm font-bold text-rose-900 lg:px-5 lg:py-3.5 lg:text-lg">
                    {errorMessage}
                </div>
            )}

            {showAddStop && (
                <section className="space-y-3 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:p-5">
                    <div className="text-lg font-extrabold text-[#3B0764] lg:text-xl">
                        Add Another Stop
                    </div>
                    <input
                        type="search"
                        placeholder="Search room, office, or restroom..."
                        value={followUpQuery}
                        onChange={(e) => setFollowUpQuery(e.target.value)}
                        className="h-12 min-h-[48px] w-full rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 px-4 text-base font-semibold text-[#3B0764] placeholder:text-brand-400 focus:border-[#5B21B6] focus:bg-white focus:outline-none lg:min-h-[56px] lg:text-lg"
                    />
                    <div className="max-h-60 space-y-2.5 overflow-y-auto pr-1">
                        {followUpRooms.map((r) => (
                            <button
                                key={r.id}
                                type="button"
                                disabled={busy}
                                onClick={() => void handleAddDestination(r.id)}
                                className="flex min-h-[52px] w-full items-center justify-between gap-2.5 rounded-2xl border border-[#EDE9FE] bg-[#F5F2FF]/60 px-3.5 py-2.5 text-left transition hover:border-[#7C3AED] hover:bg-[#EDE9FE] active:scale-[0.98] lg:min-h-[60px] lg:gap-3 lg:px-4 lg:py-3"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="break-words text-base font-bold text-[#3B0764] lg:text-lg lg:font-extrabold">
                                        {formatMobileDisplayName(r.name)}
                                    </div>
                                    <div className="text-xs font-semibold text-[#5B21B6] lg:text-base">
                                        {formatMobileDisplayName(r.building_name)} · {formatMobileDisplayName(r.floor_name)}
                                    </div>
                                </div>
                                <span className="shrink-0 rounded-xl bg-[#5B21B6] px-3 py-1.5 text-xs font-extrabold text-white lg:rounded-2xl lg:px-4 lg:py-2 lg:text-base">
                                    + Add
                                </span>
                            </button>
                        ))}
                    </div>
                </section>
            )}

            <RouteNavigator
                route={sessionState.route}
                currentStepIndex={sessionState.current_step_index ?? 0}
                confirmedSteps={sessionState.confirmed_steps ?? []}
                onSelectStep={(idx) => void handleSelectStep(idx)}
                onConfirmStep={(idx) => void handleConfirmStep(idx)}
                onNeedHelp={() => void handleOpenNeedHelp()}
                onEndSession={() => setShowEndConfirm(true)}
                showStepListDefault={false}
                touchLarge={true}
                busy={busy}
            />

            {/* "Need help?" Location Picker Modal */}
            {showNeedHelpModal && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-[#2E1065]/60 p-4 backdrop-blur-sm"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="need-help-title"
                >
                    <div className="flex max-h-[85vh] w-full max-w-lg flex-col gap-4 rounded-3xl border border-[#EDE9FE] bg-white p-6 shadow-2xl">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h2 id="need-help-title" className="text-2xl font-extrabold text-[#3B0764]">
                                    Where are you now?
                                </h2>
                                <p className="mt-1 text-base font-medium text-[#5B21B6]/80">
                                    Tap a nearby room or landmark
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowNeedHelpModal(false)}
                                className="min-h-[56px] min-w-[56px] rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-4 text-lg font-extrabold text-[#3B0764]"
                            >
                                ✕
                            </button>
                        </div>

                        <input
                            type="search"
                            placeholder="Search building, floor, or room..."
                            value={relocateQuery}
                            onChange={(e) => setRelocateQuery(e.target.value)}
                            className="min-h-[56px] w-full rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF]/60 px-4 text-lg font-semibold text-[#3B0764] focus:border-[#5B21B6] focus:bg-white focus:outline-none"
                        />

                        <div className="flex-1 space-y-2.5 overflow-y-auto pr-1">
                            {loadingLocations ? (
                                <div className="py-10 text-center text-lg font-bold text-[#5B21B6]">
                                    Loading places...
                                </div>
                            ) : filteredLocations.length === 0 ? (
                                <div className="py-10 text-center text-lg font-bold text-slate-500">
                                    No places found
                                </div>
                            ) : (
                                filteredLocations.map((loc) => (
                                    <button
                                        key={loc.id}
                                        type="button"
                                        disabled={busy}
                                        onClick={() => void handleRelocateFromNode(loc.id)}
                                        className="flex min-h-[64px] w-full items-center justify-between gap-3 rounded-2xl border border-[#EDE9FE] bg-[#F5F2FF]/60 px-4 py-3 text-left transition hover:border-[#7C3AED] hover:bg-[#EDE9FE] active:scale-[0.98]"
                                    >
                                        <div>
                                            <div className="text-lg font-extrabold text-[#3B0764]">
                                                {formatMobileDisplayName(loc.label)}
                                            </div>
                                            <div className="text-base font-semibold text-[#5B21B6]">
                                                {loc.is_outdoor
                                                    ? 'Outdoors'
                                                    : `${formatMobileDisplayName(loc.building_name)} · ${formatMobileDisplayName(loc.floor_name)}`}
                                            </div>
                                        </div>
                                        <span className="shrink-0 rounded-2xl bg-[#5B21B6] px-4 py-2 text-base font-extrabold text-white">
                                            Go Here
                                        </span>
                                    </button>
                                ))
                            )}
                        </div>
                    </div>
                </div>
            )}

            {/* End Session Confirmation Modal */}
            {showEndConfirm && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-[#2E1065]/60 p-5 backdrop-blur-sm"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="end-session-title"
                >
                    <div className="w-full max-w-md space-y-5 rounded-3xl border border-[#EDE9FE] bg-white p-7 text-center shadow-2xl">
                        <h2 id="end-session-title" className="text-2xl font-extrabold text-[#3B0764]">
                            End directions?
                        </h2>
                        <p className="text-lg font-medium text-slate-600">
                            This route link will close.
                        </p>
                        <div className="grid grid-cols-2 gap-3 pt-1">
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => setShowEndConfirm(false)}
                                className="min-h-[56px] rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF] text-lg font-extrabold text-[#3B0764] transition hover:bg-[#EDE9FE]"
                            >
                                Keep Going
                            </button>
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => void confirmEndSessionNow()}
                                className="min-h-[56px] rounded-2xl bg-rose-600 text-lg font-extrabold text-white transition hover:bg-rose-700"
                            >
                                Yes, End
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};
