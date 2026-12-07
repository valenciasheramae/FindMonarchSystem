import React, { useEffect, useMemo, useState } from 'react';
import type { PublicRouteResult, PublicRouteSegment, PublicRouteStep } from '../../lib/publicApi';
import { FloorPlanViewer } from '../FloorPlanViewer';

interface RouteNavigatorProps {
    route: PublicRouteResult;
    currentStepIndex: number;
    confirmedSteps: number[];
    onSelectStep: (stepIndex: number) => void;
    onConfirmStep: (stepIndex: number) => void;
    onOpenQr?: () => void;
    onNeedHelp?: () => void;
    onEndSession?: () => void;
    showStepListDefault?: boolean;
    touchLarge?: boolean;
    busy?: boolean;
}

export const RouteNavigator: React.FC<RouteNavigatorProps> = ({
    route,
    currentStepIndex,
    confirmedSteps,
    onSelectStep,
    onConfirmStep,
    onOpenQr,
    onNeedHelp,
    onEndSession,
    showStepListDefault = true,
    touchLarge = false,
    busy = false,
}) => {
    const steps: PublicRouteStep[] = route.steps ?? [];
    const segments: PublicRouteSegment[] = route.segments ?? [];
    const safeStepIndex = Math.max(0, Math.min(steps.length - 1, currentStepIndex));
    const currentStep = steps[safeStepIndex] ?? null;

    const [manualSegmentIndex, setManualSegmentIndex] = useState<number | null>(null);
    const [showStepList, setShowStepList] = useState<boolean>(showStepListDefault);

    useEffect(() => {
        setManualSegmentIndex(null);
    }, [currentStepIndex, steps.length]);

    const activeSegmentIndex = useMemo(() => {
        if (manualSegmentIndex !== null && segments[manualSegmentIndex]) {
            return manualSegmentIndex;
        }
        if (!currentStep) {
            return 0;
        }
        const matchedIdx = segments.findIndex((seg) => seg.step_indices.includes(currentStep.step_index));
        return matchedIdx >= 0 ? matchedIdx : 0;
    }, [manualSegmentIndex, segments, currentStep]);

    const activeSegment = segments[activeSegmentIndex] ?? null;
    const confirmedSet = useMemo(() => new Set(confirmedSteps), [confirmedSteps]);

    const activeEdgeHighlight = useMemo(() => {
        if (!activeSegment) return [];
        if (currentStep && activeSegment.step_indices.includes(currentStep.step_index) && currentStep.edge_id !== null) {
            // Keep whole segment highlighted on that floor and emphasize current step node
            return activeSegment.highlighted_edge_ids;
        }
        return activeSegment.highlighted_edge_ids;
    }, [activeSegment, currentStep]);

    const currentStepNodeId =
        currentStep && activeSegment && activeSegment.step_indices.includes(currentStep.step_index)
            ? currentStep.to_node_id
            : null;

    const allConfirmed = steps.length > 0 && confirmedSet.has(steps.length - 1);

    const handleStepSelect = (idx: number) => {
        setManualSegmentIndex(null);
        onSelectStep(idx);
    };

    const handleConfirm = (idx: number) => {
        setManualSegmentIndex(null);
        onConfirmStep(idx);
    };

    return (
        <div className="flex flex-col gap-3">
            {/* Summary Banner */}
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
                <div className="space-y-0.5">
                    <div className="flex flex-wrap items-center gap-2 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <span
                            className={`rounded-full px-2 py-0.5 text-[11px] font-bold ${
                                route.route_mode === 'accessible'
                                    ? 'bg-emerald-100 text-emerald-800'
                                    : 'bg-sky-100 text-sky-800'
                            }`}
                        >
                            {route.route_mode === 'accessible' ? 'Wheelchair Accessible' : 'Standard Walking'}
                        </span>
                        <span
                            className={`rounded-full px-2 py-0.5 text-[11px] font-bold ${
                                route.distance_status === 'VERIFIED'
                                    ? 'bg-emerald-100 text-emerald-900'
                                    : 'bg-amber-100 text-amber-900'
                            }`}
                        >
                            {route.display_total_distance ?? `ESTIMATED ~${route.total_estimated_meters?.toFixed(1) ?? '0.0'} m`} · SCHEMATIC
                        </span>
                        <span>
                            {steps.length} Step{steps.length === 1 ? '' : 's'}
                        </span>
                    </div>
                    <div className="text-sm font-bold text-slate-900">
                        {route.origin?.label} →{' '}
                        {route.destinations?.map((d) => d.name).join(' → ')}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {onOpenQr && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={onOpenQr}
                            className={`rounded-lg bg-slate-900 font-bold text-white shadow-sm hover:bg-slate-800 disabled:opacity-50 ${
                                touchLarge ? 'min-h-12 px-5 py-2.5 text-sm' : 'px-3.5 py-2 text-xs'
                            }`}
                        >
                            Continue on Phone (QR)
                        </button>
                    )}
                    {onEndSession && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={onEndSession}
                            className="rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-800 hover:bg-rose-100"
                        >
                            End Session
                        </button>
                    )}
                </div>
            </div>

            {/* Map Viewer + Step Timeline Split */}
            <div className="grid gap-3 lg:grid-cols-[minmax(0,1fr)_360px]">
                {/* Map Column */}
                <div className="flex flex-col gap-2">
                    {/* Sequential Floor / Campus Overview Switcher Tabs */}
                    {segments.length > 0 && (
                        <div className="flex flex-wrap items-center gap-1.5 rounded-xl border border-slate-200 bg-white p-2 shadow-sm">
                            {segments.map((seg, idx) => {
                                const isActive = idx === activeSegmentIndex;
                                return (
                                    <button
                                        key={`${seg.canvas_key}-${idx}`}
                                        type="button"
                                        onClick={() => setManualSegmentIndex(idx)}
                                        className={`rounded-lg border px-3 py-1.5 text-left text-xs transition ${
                                            isActive
                                                ? 'border-emerald-600 bg-emerald-600 font-bold text-white shadow-sm'
                                                : 'border-slate-200 bg-slate-50 font-medium text-slate-700 hover:bg-slate-100'
                                        }`}
                                    >
                                        <span className="mr-1 opacity-75">{idx + 1}.</span>
                                        {seg.is_outdoor ? 'Campus Overview' : `${seg.building_name}: ${seg.floor_name}`}
                                    </button>
                                );
                            })}
                        </div>
                    )}

                    <div style={{ minHeight: touchLarge ? '520px' : '460px' }}>
                        <FloorPlanViewer
                            floor={activeSegment?.floor_record ?? null}
                            imageUrl={activeSegment?.image_url ?? null}
                            rooms={activeSegment?.rooms ?? []}
                            nodes={activeSegment?.nodes ?? []}
                            edges={activeSegment?.edges ?? []}
                            kiosks={[]}
                            toolMode="select"
                            selectedEntity={null}
                            draftPolygon={[]}
                            pendingEdgeFromNodeId={null}
                            calibPointA={null}
                            calibPointB={null}
                            highlightedEdgeIds={activeEdgeHighlight}
                            highlightedNodeIds={activeSegment?.highlighted_node_ids ?? []}
                            highlightedRoomIds={activeSegment?.highlighted_room_ids ?? []}
                            currentStepNodeId={currentStepNodeId}
                            youAreHereNodeId={route.origin?.id ?? null}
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
                            onCanvasClick={() => {}}
                            onNodeClick={() => {}}
                            onNodeMove={() => {}}
                        />
                    </div>
                </div>

                {/* Step-by-Step Instructions & Confirmation Column */}
                <div className="flex flex-col gap-2.5 rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
                    <div className="flex items-center justify-between border-b border-slate-200 pb-2">
                        <h3 className="text-xs font-bold uppercase tracking-wider text-slate-600">
                            Step-by-Step Directions
                        </h3>
                        <span className="text-xs font-semibold text-slate-700">
                            Step {safeStepIndex + 1} / {Math.max(1, steps.length)}
                        </span>
                    </div>

                    {/* Current Step Callout + Confirm Controls */}
                    {currentStep && (
                        <div className="space-y-2.5 rounded-lg border-2 border-sky-500 bg-sky-50/70 p-3">
                            <div className="flex items-center justify-between gap-2 text-[11px] font-bold text-sky-900">
                                <span>
                                    {currentStep.is_outdoor
                                        ? 'Campus Outdoors'
                                        : `${currentStep.building_name} — ${currentStep.floor_name}`}
                                </span>
                                <span className="rounded bg-white px-2 py-0.5 font-mono text-slate-800">
                                    {currentStep.display_distance ?? `~${currentStep.distance.toFixed(1)}m EST`}
                                </span>
                            </div>
                            <div className="flex flex-wrap items-center gap-1.5">
                                {currentStep.step_type && (
                                    <span className="rounded bg-sky-200 px-1.5 py-0.5 text-[10px] font-extrabold uppercase text-sky-950">
                                        {currentStep.step_type.replace('_', ' ')}
                                    </span>
                                )}
                                <p className="text-sm font-bold text-slate-900">{currentStep.instruction}</p>
                            </div>
                            {currentStep.is_connector_transition && (
                                <div className="rounded bg-amber-100 px-2 py-1 text-[11px] font-semibold text-amber-900">
                                    Level / Building Transition ({currentStep.edge_type.toUpperCase()})
                                </div>
                            )}

                            <div className="flex flex-wrap items-center gap-2 pt-1">
                                <button
                                    type="button"
                                    disabled={busy || safeStepIndex === 0}
                                    onClick={() => handleStepSelect(safeStepIndex - 1)}
                                    className={`rounded-xl border-2 border-slate-300 bg-white font-bold text-slate-900 hover:bg-slate-50 disabled:opacity-40 ${
                                        touchLarge ? 'min-h-13 px-4 text-sm' : 'px-3 py-1.5 text-xs'
                                    }`}
                                >
                                    ← Back
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => handleConfirm(safeStepIndex)}
                                    className={`flex-1 rounded-xl bg-emerald-600 font-extrabold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-50 ${
                                        touchLarge ? 'min-h-13 px-4 text-sm' : 'px-3 py-1.5 text-xs'
                                    }`}
                                >
                                    {safeStepIndex === steps.length - 1
                                        ? confirmedSet.has(safeStepIndex)
                                            ? 'Arrived at Destination ✓'
                                            : "Yes, I'm here — Arrived ✓"
                                        : "Yes, I'm here →"}
                                </button>
                            </div>
                            {onNeedHelp && (
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={onNeedHelp}
                                    className="min-h-11 w-full rounded-xl border-2 border-amber-400 bg-amber-50 px-3 text-xs font-extrabold text-amber-950 hover:bg-amber-100"
                                >
                                    Need help? Pick current location to reroute
                                </button>
                            )}
                        </div>
                    )}

                    {allConfirmed && (
                        <div className="space-y-1.5 rounded-xl border-2 border-emerald-500 bg-emerald-50 p-3.5 text-emerald-950 shadow-xs">
                            <div className="text-sm font-extrabold">
                                Arrival Confirmed: {route.destinations?.map((d) => d.name).join(' · ')}
                            </div>
                            <p className="text-xs font-medium text-emerald-900">
                                You confirmed arrival at your destination. You can review steps below, add another
                                campus destination, or end this session when finished.
                            </p>
                        </div>
                    )}

                    <button
                        type="button"
                        onClick={() => setShowStepList((v) => !v)}
                        aria-expanded={showStepList}
                        className="flex min-h-11 w-full items-center justify-between rounded-xl border border-slate-300 bg-slate-50 px-3 text-xs font-extrabold text-slate-800 hover:bg-slate-100"
                    >
                        <span>All Steps ({steps.length})</span>
                        <span>{showStepList ? 'Hide ▲' : 'Show ▼'}</span>
                    </button>

                    {/* Full Clickable Step Timeline */}
                    {showStepList && (
                    <div className="max-h-[340px] space-y-1.5 overflow-y-auto pr-0.5">
                        {steps.map((step) => {
                            const isCurrent = step.step_index === safeStepIndex;
                            const isDone = confirmedSet.has(step.step_index);

                            return (
                                <button
                                    key={step.step_index}
                                    type="button"
                                    onClick={() => handleStepSelect(step.step_index)}
                                    className={`w-full rounded-lg border px-2.5 py-2 text-left transition ${
                                        isCurrent
                                            ? 'border-sky-500 bg-sky-50 text-sky-950'
                                            : isDone
                                              ? 'border-emerald-200 bg-emerald-50/50 text-slate-800'
                                              : 'border-slate-200 bg-white text-slate-800 hover:bg-slate-50'
                                    }`}
                                >
                                    <div className="flex items-center justify-between gap-1 text-[10px] font-bold uppercase tracking-wide text-slate-500">
                                        <span>
                                            Step {step.step_index + 1} · {step.step_type ? `${step.step_type.replace('_', ' ')} · ` : ''}
                                            {step.is_outdoor ? 'Overview' : step.floor_name}
                                        </span>
                                        <span className="flex items-center gap-1">
                                            {isDone && <span className="text-emerald-700">✓ Confirmed</span>}
                                            <span className="font-mono">
                                                {step.display_distance ?? `~${step.distance.toFixed(1)}m`}
                                            </span>
                                        </span>
                                    </div>
                                    <div className="mt-0.5 text-xs font-medium text-slate-900">{step.instruction}</div>
                                </button>
                            );
                        })}
                    </div>
                    )}
                </div>
            </div>
        </div>
    );
};
