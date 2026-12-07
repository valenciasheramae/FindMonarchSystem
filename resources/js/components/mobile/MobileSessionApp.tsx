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
            <div className="mx-auto max-w-lg px-4 py-12">
                <div className="space-y-4 rounded-2xl border-2 border-slate-200 bg-white p-6 text-center shadow-sm">
                    <span className="inline-block rounded-full bg-amber-100 px-3 py-1 text-xs font-extrabold text-amber-950">
                        {sessionState.state === 'expired' ? 'Navigation Link Closed' : 'Invalid Link'}
                    </span>
                    <h1 className="text-xl font-extrabold text-slate-950">
                        FindMonarchs Guided Walk Unavailable
                    </h1>
                    <p className="text-sm font-medium text-slate-700">
                        {sessionState.message ??
                            'This navigation session has ended or passed the strict 8-hour limit.'}
                    </p>
                    <a
                        href="/"
                        className="inline-flex min-h-12 items-center justify-center rounded-xl bg-slate-950 px-5 text-sm font-extrabold text-white"
                    >
                        Start New Campus Search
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
        <div className="mx-auto max-w-5xl space-y-3 px-3 py-3">
            {/* Persistent Always-Reachable Mobile Header */}
            <header className="sticky top-0 z-20 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-slate-950 px-4 py-3 text-white shadow-md">
                <div>
                    <div className="flex items-center gap-2 text-[11px] font-extrabold uppercase tracking-wider text-sky-300">
                        <span>Mobile Guided Walk</span>
                        <span>·</span>
                        <span>Pinned Map v{sessionState.route.version_number}</span>
                    </div>
                    <h1 className="text-base font-extrabold">FindMonarchs Step-by-Step Guide</h1>
                    <p className="text-[11px] font-medium text-slate-300">
                        No GPS used · Expires cleanly at {expiresText}
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => setShowAddStop((v) => !v)}
                        className="min-h-11 rounded-xl bg-sky-600 px-3.5 text-xs font-extrabold text-white hover:bg-sky-500"
                    >
                        {showAddStop ? 'Close Stop Search' : '+ Add Stop'}
                    </button>
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => setShowEndConfirm(true)}
                        className="min-h-11 rounded-xl border-2 border-rose-400 bg-rose-600 px-3.5 text-xs font-extrabold text-white hover:bg-rose-500"
                    >
                        End Session
                    </button>
                </div>
            </header>

            {errorMessage && (
                <div className="rounded-xl border-2 border-rose-400 bg-rose-50 px-3 py-2 text-xs font-bold text-rose-900">
                    {errorMessage}
                </div>
            )}

            {showAddStop && (
                <section className="space-y-2 rounded-2xl border-2 border-sky-400 bg-sky-50 p-3 shadow-sm">
                    <div className="text-xs font-extrabold text-sky-950">
                        Add Next Campus Destination (stays pinned to Map v{sessionState.route.version_number})
                    </div>
                    <input
                        type="search"
                        placeholder="Search room #, office, restroom, Clinic..."
                        value={followUpQuery}
                        onChange={(e) => setFollowUpQuery(e.target.value)}
                        className="min-h-12 w-full rounded-xl border-2 border-slate-300 bg-white px-3 text-sm font-semibold text-slate-900"
                    />
                    <div className="max-h-52 space-y-1.5 overflow-y-auto">
                        {followUpRooms.map((r) => (
                            <button
                                key={r.id}
                                type="button"
                                disabled={busy}
                                onClick={() => void handleAddDestination(r.id)}
                                className="flex min-h-12 w-full items-center justify-between rounded-xl border border-slate-200 bg-white px-3 py-2 text-left text-xs hover:border-sky-600"
                            >
                                <div>
                                    <div className="font-extrabold text-slate-950">{r.name}</div>
                                    <div className="text-[11px] font-bold text-sky-900">
                                        {r.building_name} · {r.floor_name}
                                    </div>
                                </div>
                                <span className="font-extrabold text-sky-700">+ Append</span>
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

            {/* "Need help?" GPS-Free Location Picker Modal */}
            {showNeedHelpModal && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/75 p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="need-help-title"
                >
                    <div className="flex max-h-[85vh] w-full max-w-lg flex-col gap-3 rounded-2xl border-2 border-amber-400 bg-white p-5 shadow-2xl">
                        <div className="flex items-start justify-between gap-2">
                            <div>
                                <h2 id="need-help-title" className="text-lg font-extrabold text-slate-950">
                                    Need Help? Pick Where You Are Now
                                </h2>
                                <p className="text-xs font-medium text-slate-600">
                                    Select the nearest room sign, lobby, elevator, or campus landmark to recalculate your
                                    route (no GPS used).
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowNeedHelpModal(false)}
                                className="min-h-10 rounded-lg border border-slate-300 px-3 text-xs font-bold text-slate-800"
                            >
                                Close
                            </button>
                        </div>

                        <input
                            type="search"
                            placeholder="Filter by building, floor, elevator, entrance..."
                            value={relocateQuery}
                            onChange={(e) => setRelocateQuery(e.target.value)}
                            className="min-h-12 w-full rounded-xl border-2 border-slate-300 px-3 text-sm font-semibold text-slate-950"
                        />

                        <div className="flex-1 space-y-1.5 overflow-y-auto pr-1">
                            {loadingLocations ? (
                                <div className="py-8 text-center text-xs font-bold text-slate-500">
                                    Loading verified campus landmarks...
                                </div>
                            ) : filteredLocations.length === 0 ? (
                                <div className="py-8 text-center text-xs font-bold text-slate-500">
                                    No matching verified location found.
                                </div>
                            ) : (
                                filteredLocations.map((loc) => (
                                    <button
                                        key={loc.id}
                                        type="button"
                                        disabled={busy}
                                        onClick={() => void handleRelocateFromNode(loc.id)}
                                        className="flex min-h-12 w-full items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-left hover:border-sky-600 hover:bg-sky-50"
                                    >
                                        <div>
                                            <div className="text-xs font-extrabold text-slate-950">{loc.label}</div>
                                            <div className="text-[11px] font-bold text-sky-900">
                                                {loc.is_outdoor ? 'Campus Outdoors' : `${loc.building_name} · ${loc.floor_name}`}
                                            </div>
                                        </div>
                                        <span className="shrink-0 rounded bg-sky-700 px-2.5 py-1 text-[11px] font-extrabold text-white">
                                            Reroute Here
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
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/75 p-4"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="end-session-title"
                >
                    <div className="w-full max-w-md space-y-4 rounded-2xl border-2 border-rose-400 bg-white p-6 text-center shadow-2xl">
                        <h2 id="end-session-title" className="text-xl font-extrabold text-slate-950">
                            End Guided Navigation?
                        </h2>
                        <p className="text-sm font-medium text-slate-700">
                            This navigation link will stop working immediately and cannot be reopened.
                        </p>
                        <div className="grid grid-cols-2 gap-3 pt-1">
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => setShowEndConfirm(false)}
                                className="min-h-12 rounded-xl border-2 border-slate-300 bg-white text-sm font-extrabold text-slate-900"
                            >
                                Keep Walking
                            </button>
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => void confirmEndSessionNow()}
                                className="min-h-12 rounded-xl bg-rose-600 text-sm font-extrabold text-white hover:bg-rose-700"
                            >
                                Yes, End Walk
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};
