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
    cleanMode?: boolean;
    busy?: boolean;
}

const LOWER_WORDS = new Set(['of', 'the', 'and', 'for', 'in', 'on', 'at', 'to', 'a', 'an']);
const UPPER_ACRONYMS = new Set(['HR', 'CR', 'OSAD', 'SISC', 'IT', 'PE', 'AV', 'TV', 'ID', 'QR', 'STEM', 'ABM', 'HUMSS']);

function formatRouteText(value: string): string {
    const trimmed = value.trim();
    if (!trimmed) return '';
    const isAllCaps = trimmed === trimmed.toUpperCase() && /[A-Z]/.test(trimmed);
    if (!isAllCaps) return trimmed;
    return trimmed
        .split(/(\s+|\/|-|\(|\))/)
        .map((part, idx) => {
            if (!/[A-Za-z]/.test(part)) return part;
            const upper = part.toUpperCase();
            if (UPPER_ACRONYMS.has(upper)) return upper;
            const lower = part.toLowerCase();
            if (idx > 0 && LOWER_WORDS.has(lower)) return lower;
            return lower.charAt(0).toUpperCase() + lower.slice(1);
        })
        .join('');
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
    cleanMode = false,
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
        <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_410px] lg:gap-5">
            {/* MIDDLE COLUMN: Floor Tabs + Real FloorPlanViewer Inside White Rounded Card */}
            <div className="flex min-w-0 flex-col gap-3 lg:gap-4">
                {segments.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2 rounded-2xl border border-[#EDE9FE] bg-white p-2.5 shadow-[0_8px_24px_-6px_rgba(91,33,182,0.12)] lg:gap-2.5 lg:rounded-3xl lg:p-3">
                        {segments.map((seg, idx) => {
                            const isActive = idx === activeSegmentIndex;
                            return (
                                <button
                                    key={`${seg.canvas_key}-${idx}`}
                                    type="button"
                                    onClick={() => setManualSegmentIndex(idx)}
                                    className={`min-h-[44px] rounded-xl px-3.5 py-2 text-left text-sm font-extrabold transition active:scale-[0.98] lg:min-h-[56px] lg:rounded-2xl lg:px-5 lg:py-2.5 lg:text-base ${
                                        isActive
                                            ? 'bg-[#5B21B6] text-white shadow-md'
                                            : 'border border-[#EDE9FE] bg-[#F5F2FF] text-[#3B0764] hover:bg-[#EDE9FE]'
                                    }`}
                                >
                                    <span className="mr-1.5 opacity-80">{idx + 1}.</span>
                                    {seg.is_outdoor
                                        ? 'Campus Map'
                                        : `${formatRouteText(seg.building_name)} · ${formatRouteText(seg.floor_name)}`}
                                </button>
                            );
                        })}
                    </div>
                )}

                <div
                    className={`h-[55vh] min-h-[320px] rounded-3xl border border-[#EDE9FE] bg-white p-2 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:h-auto lg:p-3 ${
                        touchLarge ? 'lg:min-h-[540px]' : 'lg:min-h-[480px]'
                    }`}
                >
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
                        cleanMode={cleanMode}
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

            {/* RIGHT COLUMN: Destination Card, Real Info Chips, Numbered Steps, Gold Phone Button */}
            <div className="flex min-w-0 flex-col gap-3.5 lg:gap-4">
                {/* Destination Card + Info Chips */}
                <div className="order-2 space-y-3 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:order-1 lg:p-5">
                    <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                            <div className="text-xs font-bold uppercase tracking-wide text-[#5B21B6] lg:text-sm">
                                Destination
                            </div>
                            <h2 className="mt-0.5 break-words text-lg font-extrabold leading-snug text-[#3B0764] lg:text-2xl">
                                {route.destinations?.map((d) => formatRouteText(d.name)).join(' → ')}
                            </h2>
                            {route.origin?.label && (
                                <p className="mt-0.5 text-sm font-medium text-slate-600 lg:text-base">
                                    From {formatRouteText(route.origin.label)}
                                </p>
                            )}
                        </div>
                        {onEndSession && (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={onEndSession}
                                className="min-h-[40px] shrink-0 rounded-xl border-2 border-rose-200 bg-rose-50 px-3.5 text-sm font-bold text-rose-800 transition hover:bg-rose-100 lg:min-h-[48px] lg:rounded-2xl lg:px-4 lg:text-base"
                            >
                                End
                            </button>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <span
                            className={`rounded-full px-3 py-0.5 text-xs font-extrabold lg:px-3.5 lg:py-1 lg:text-sm ${
                                route.route_mode === 'accessible'
                                    ? 'bg-emerald-100 text-emerald-900'
                                    : 'bg-[#EDE9FE] text-[#5B21B6]'
                            }`}
                        >
                            {route.route_mode === 'accessible' ? 'Wheelchair' : 'Walking'}
                        </span>
                        {(route.display_total_distance ||
                            (route.total_estimated_meters !== undefined &&
                                route.total_estimated_meters !== null)) && (
                            <span className="rounded-full bg-[#F5F2FF] px-3 py-0.5 text-xs font-bold text-[#3B0764] lg:px-3.5 lg:py-1 lg:text-sm">
                                {route.display_total_distance ?? `~${Math.round(route.total_estimated_meters!)} m`}
                            </span>
                        )}
                        <span className="rounded-full bg-[#F5F2FF] px-3 py-0.5 text-xs font-bold text-[#3B0764] lg:px-3.5 lg:py-1 lg:text-sm">
                            {steps.length} {steps.length === 1 ? 'Step' : 'Steps'}
                        </span>
                    </div>
                </div>

                {/* Numbered Step-by-Step Directions */}
                <div className="order-1 flex flex-col gap-3 rounded-3xl border border-[#EDE9FE] bg-white p-4 shadow-[0_10px_30px_-8px_rgba(91,33,182,0.12)] lg:order-2 lg:gap-3.5 lg:p-5">
                    <div className="flex items-center justify-between border-b border-[#EDE9FE] pb-2.5 lg:pb-3">
                        <h3 className="text-base font-extrabold uppercase tracking-wide text-[#3B0764] lg:text-lg">
                            Directions
                        </h3>
                        <span className="rounded-full bg-[#EDE9FE] px-3 py-0.5 text-xs font-extrabold text-[#5B21B6] lg:px-3.5 lg:py-1 lg:text-base">
                            Step {safeStepIndex + 1} of {Math.max(1, steps.length)}
                        </span>
                    </div>

                    {/* Current Step Callout + Confirm Controls */}
                    {currentStep && (
                        <div className="space-y-3 rounded-2xl bg-[#5B21B6] p-3.5 text-white shadow-md lg:space-y-3.5 lg:rounded-3xl lg:p-4">
                            <div className="flex items-center justify-between gap-2 text-xs font-bold text-purple-100 lg:text-sm">
                                <span className="min-w-0 truncate">
                                    {currentStep.is_outdoor
                                        ? 'Outdoors'
                                        : `${formatRouteText(currentStep.building_name)} · ${formatRouteText(currentStep.floor_name)}`}
                                </span>
                                <span className="shrink-0 rounded-full bg-white/15 px-2.5 py-0.5 text-xs font-extrabold text-white lg:px-3 lg:text-sm">
                                    ~{Math.round(currentStep.distance)} m
                                </span>
                            </div>

                            <div className="flex items-start gap-2.5 lg:gap-3">
                                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[#FBBF24] text-base font-extrabold text-[#3B0764] shadow-sm lg:h-11 lg:w-11 lg:text-xl">
                                    {safeStepIndex + 1}
                                </span>
                                <p className={`font-extrabold leading-snug text-white ${touchLarge ? 'text-base lg:text-xl' : 'text-base lg:text-lg'}`}>
                                    {currentStep.instruction}
                                </p>
                            </div>

                            {currentStep.is_connector_transition && (
                                <div className="inline-block rounded-xl bg-[#FBBF24] px-3 py-0.5 text-xs font-extrabold text-[#3B0764] lg:py-1 lg:text-sm">
                                    Change Floor
                                </div>
                            )}

                            <div className="flex flex-wrap items-center gap-2 pt-1 lg:gap-2.5">
                                <button
                                    type="button"
                                    disabled={busy || safeStepIndex === 0}
                                    onClick={() => handleStepSelect(safeStepIndex - 1)}
                                    className={`rounded-xl bg-white/15 font-extrabold text-white transition hover:bg-white/25 active:scale-[0.98] disabled:opacity-40 lg:rounded-2xl ${
                                        touchLarge ? 'min-h-[44px] px-4 text-sm lg:min-h-[56px] lg:px-5 lg:text-lg' : 'min-h-[40px] px-3.5 text-sm lg:min-h-12 lg:px-4 lg:text-base'
                                    }`}
                                >
                                    ← Back
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => handleConfirm(safeStepIndex)}
                                    className={`flex-1 rounded-xl bg-emerald-400 font-extrabold text-slate-950 shadow-sm transition hover:bg-emerald-300 active:scale-[0.98] disabled:opacity-50 lg:rounded-2xl ${
                                        touchLarge ? 'min-h-[44px] px-4 text-sm lg:min-h-[56px] lg:px-5 lg:text-lg' : 'min-h-[40px] px-3.5 text-sm lg:min-h-12 lg:px-4 lg:text-base'
                                    }`}
                                >
                                    {safeStepIndex === steps.length - 1
                                        ? confirmedSet.has(safeStepIndex)
                                            ? 'Arrived ✓'
                                            : 'I Arrived ✓'
                                        : 'Next Step →'}
                                </button>
                            </div>
                            {onNeedHelp && (
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={onNeedHelp}
                                    className="min-h-[44px] w-full rounded-xl bg-[#FBBF24] px-4 text-sm font-extrabold text-[#3B0764] transition hover:bg-amber-300 active:scale-[0.98] lg:min-h-[56px] lg:rounded-2xl lg:text-lg"
                                >
                                    Lost? Pick Location
                                </button>
                            )}
                        </div>
                    )}

                    {allConfirmed && (
                        <div className="space-y-1.5 rounded-2xl border-2 border-emerald-500 bg-emerald-50 p-3.5 text-emerald-950 shadow-xs lg:p-4">
                            <div className="text-base font-extrabold lg:text-xl">
                                You arrived at {route.destinations?.map((d) => formatRouteText(d.name)).join(' · ')}
                            </div>
                        </div>
                    )}

                    <button
                        type="button"
                        onClick={() => setShowStepList((v) => !v)}
                        aria-expanded={showStepList}
                        className="flex min-h-[44px] w-full items-center justify-between rounded-xl border border-[#EDE9FE] bg-[#F5F2FF] px-4 text-sm font-extrabold text-[#3B0764] transition hover:bg-[#EDE9FE] lg:min-h-[56px] lg:rounded-2xl lg:text-lg"
                    >
                        <span>All Steps ({steps.length})</span>
                        <span>{showStepList ? 'Hide ▲' : 'Show ▼'}</span>
                    </button>

                    {/* Full Clickable Numbered Step Timeline */}
                    {showStepList && (
                    <div className="max-h-[300px] space-y-2 overflow-y-auto pr-1 lg:max-h-[360px] lg:space-y-2.5">
                        {steps.map((step) => {
                            const isCurrent = step.step_index === safeStepIndex;
                            const isDone = confirmedSet.has(step.step_index);

                            return (
                                <button
                                    key={step.step_index}
                                    type="button"
                                    onClick={() => handleStepSelect(step.step_index)}
                                    className={`flex w-full items-start gap-2.5 rounded-2xl border-2 p-3 text-left transition active:scale-[0.99] lg:gap-3 lg:p-3.5 ${
                                        isCurrent
                                            ? 'border-[#5B21B6] bg-[#5B21B6] text-white shadow-md'
                                            : isDone
                                              ? 'border-emerald-300 bg-emerald-50/70 text-[#3B0764]'
                                              : 'border-[#EDE9FE] bg-white text-[#3B0764] hover:border-[#7C3AED]'
                                    }`}
                                >
                                    <span
                                        className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-sm font-extrabold lg:h-10 lg:w-10 lg:text-base ${
                                            isCurrent
                                                ? 'bg-[#FBBF24] text-[#3B0764]'
                                                : isDone
                                                  ? 'bg-emerald-600 text-white'
                                                  : 'bg-[#EDE9FE] text-[#5B21B6]'
                                        }`}
                                    >
                                        {isDone ? '✓' : step.step_index + 1}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <div
                                            className={`text-base font-bold leading-snug lg:text-lg ${
                                                isCurrent ? 'text-white' : 'text-[#3B0764]'
                                            }`}
                                        >
                                            {step.instruction}
                                        </div>
                                        <div
                                            className={`mt-1 flex items-center justify-between gap-2 text-xs font-semibold lg:text-sm ${
                                                isCurrent ? 'text-purple-100' : 'text-[#5B21B6]/80'
                                            }`}
                                        >
                                            <span>{step.is_outdoor ? 'Outdoors' : formatRouteText(step.floor_name)}</span>
                                            <span>~{Math.round(step.distance)} m</span>
                                        </div>
                                    </div>
                                </button>
                            );
                        })}
                    </div>
                    )}
                </div>

                {/* Big Gold Phone Button */}
                {onOpenQr && (
                    <button
                        type="button"
                        disabled={busy}
                        onClick={onOpenQr}
                        className="order-3 inline-flex min-h-[48px] w-full items-center justify-center gap-2.5 rounded-2xl bg-[#FBBF24] px-5 py-3 text-base font-extrabold text-[#3B0764] shadow-[0_10px_24px_-6px_rgba(251,191,36,0.55)] transition hover:bg-amber-300 active:scale-[0.98] disabled:opacity-50 lg:min-h-[64px] lg:gap-3 lg:rounded-3xl lg:px-6 lg:py-4 lg:text-xl"
                    >
                        <svg className="h-5 w-5 shrink-0 lg:h-7 lg:w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                            <rect x="7" y="2" width="10" height="20" rx="2.5" />
                            <path strokeLinecap="round" strokeLinejoin="round" d="M11 18h2" />
                        </svg>
                        <span>Take directions on your phone</span>
                    </button>
                )}
            </div>
        </div>
    );
};
