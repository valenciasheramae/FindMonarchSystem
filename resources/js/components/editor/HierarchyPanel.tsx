import React, { useState } from 'react';
import {
    toNumber,
    type BuildingRecord,
    type FloorRecord,
    type MapVersionRecord,
    type ReadinessSummary,
    type ValidationReport,
} from '../../types/campusMap';

interface HierarchyPanelProps {
    versions: MapVersionRecord[];
    activeVersion: MapVersionRecord | null;
    buildings: BuildingRecord[];
    floors: FloorRecord[];
    readiness: ReadinessSummary | null;
    validation?: ValidationReport | null;
    selectedBuildingId: number | null;
    selectedFloorId: number | null;
    overviewMode: boolean;
    userRole: string;
    canPublish?: boolean;
    busy: boolean;
    onSelectVersion: (versionId: number) => void;
    onCreateVersion: (label: string, notes: string) => Promise<void>;
    onCloneVersion: () => Promise<void>;
    onCreateSampleData: () => Promise<void>;
    onDeleteSampleData: (versionId: number) => Promise<void>;
    onConfirmScope: (scope: 'floor' | 'overview', floorId?: number) => Promise<void>;
    onPublishVersion: () => Promise<void>;
    onViewHistory?: () => void;
    onOpenVerification?: () => void;
    onOpenValidation?: () => void;
    onSelectOverview: () => void;
    onSelectBuilding: (buildingId: number) => void;
    onSelectFloor: (floorId: number) => void;
    onCreateBuilding: (payload: { code: string; name: string; source_reference: string }) => Promise<void>;
    onDeleteBuilding: (buildingId: number) => Promise<void>;
    onCreateFloor: (
        buildingId: number,
        payload: { display_name: string; level_order: number; is_not_to_scale: boolean; source_reference: string },
    ) => Promise<void>;
    onDeleteFloor: (floorId: number) => Promise<void>;
    onUploadFloorImage: (floorId: number, file: File) => Promise<void>;
    onToggleVerify: (
        type: 'building' | 'floor',
        id: number,
        nextVerified: boolean,
        sourceReference?: string,
    ) => Promise<void>;
}

function formatRelativeUpdatedTime(iso?: string | null): string | null {
    if (!iso) return null;
    const ms = new Date(iso).getTime();
    if (!Number.isFinite(ms)) return null;
    const diffSec = Math.max(0, Math.floor((Date.now() - ms) / 1000));
    if (diffSec < 60) return 'just now';
    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) return `${diffMin}m ago`;
    const diffHours = Math.floor(diffMin / 60);
    if (diffHours < 24) return `${diffHours}h ago`;
    const diffDays = Math.floor(diffHours / 24);
    if (diffDays < 30) return `${diffDays}d ago`;
    return new Date(ms).toLocaleDateString();
}

export const HierarchyPanel: React.FC<HierarchyPanelProps> = ({
    versions,
    activeVersion,
    buildings,
    floors,
    readiness,
    validation = null,
    selectedBuildingId,
    selectedFloorId,
    overviewMode,
    userRole,
    canPublish = userRole === 'admin',
    busy,
    onSelectVersion,
    onCreateVersion,
    onCloneVersion,
    onCreateSampleData,
    onDeleteSampleData,
    onConfirmScope,
    onPublishVersion,
    onViewHistory,
    onOpenVerification,
    onOpenValidation,
    onSelectOverview,
    onSelectBuilding,
    onSelectFloor,
    onCreateBuilding,
    onDeleteBuilding,
    onCreateFloor,
    onDeleteFloor,
    onUploadFloorImage,
    onToggleVerify,
}) => {
    const [showNewVersion, setShowNewVersion] = useState(false);
    const [showVersionMenu, setShowVersionMenu] = useState(false);
    const [showSwitchDrafts, setShowSwitchDrafts] = useState(false);
    const [newVersionLabel, setNewVersionLabel] = useState('');
    const [newVersionNotes, setNewVersionNotes] = useState('');

    const [showNewBuilding, setShowNewBuilding] = useState(false);
    const [bldgCode, setBldgCode] = useState('');
    const [bldgName, setBldgName] = useState('');
    const [bldgSource, setBldgSource] = useState('[ADMIN ENTRY]');

    const [showNewFloor, setShowNewFloor] = useState(false);
    const [floorName, setFloorName] = useState('');
    const [floorOrder, setFloorOrder] = useState('1');
    const [floorNotToScale, setFloorNotToScale] = useState(true);
    const [floorSource, setFloorSource] = useState('[ADMIN ENTRY]');

    const isSampleVersion = activeVersion?.label.startsWith('[SAMPLE DATA]') ?? false;
    const isDraftEditable = activeVersion?.status === 'draft';
    const buildingFloors = floors.filter((f) => f.building_id === selectedBuildingId);
    const selectedFloor = floors.find((f) => f.id === selectedFloorId) ?? null;

    const handleCreateVersionSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!newVersionLabel.trim()) {
            return;
        }
        await onCreateVersion(newVersionLabel.trim(), newVersionNotes.trim());
        setNewVersionLabel('');
        setNewVersionNotes('');
        setShowNewVersion(false);
    };

    const handleCreateBuildingSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!bldgCode.trim() || !bldgName.trim() || !bldgSource.trim()) {
            return;
        }
        await onCreateBuilding({
            code: bldgCode.trim(),
            name: bldgName.trim(),
            source_reference: bldgSource.trim(),
        });
        setBldgCode('');
        setBldgName('');
        setShowNewBuilding(false);
    };

    const handleCreateFloorSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedBuildingId || !floorName.trim() || !floorSource.trim()) {
            return;
        }
        await onCreateFloor(selectedBuildingId, {
            display_name: floorName.trim(),
            level_order: Number(floorOrder) || 1,
            is_not_to_scale: floorNotToScale,
            source_reference: floorSource.trim(),
        });
        setFloorName('');
        setShowNewFloor(false);
    };

    return (
        <aside className="flex h-full flex-col gap-3.5 overflow-y-auto rounded-2xl border border-slate-200 bg-white p-3.5 shadow-sm">
            {/* Simplified Map Status & Version Controls */}
            <section className="space-y-3 border-b border-slate-100 pb-3.5">
                <div className="flex items-center justify-between gap-2">
                    <h2 className="text-xs font-bold uppercase tracking-wider text-brand-800">
                        Map Status
                    </h2>

                    <div className="relative">
                        <button
                            type="button"
                            disabled={busy}
                            aria-label="Version options"
                            onClick={() => setShowVersionMenu((v) => !v)}
                            className="flex h-7 w-8 cursor-pointer items-center justify-center rounded-lg border border-[#EDE9FE] bg-[#F5F2FF] text-sm font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE] disabled:opacity-50"
                        >
                            ⋯
                        </button>

                        {showVersionMenu && (
                            <div className="absolute right-0 z-30 mt-1.5 w-60 rounded-xl border border-[#EDE9FE] bg-white p-1.5 text-xs shadow-xl">
                                {activeVersion?.status === 'draft' && (
                                    <a
                                        href={`/admin/preview/directory?preview_draft=1&draft_version_id=${activeVersion.id}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        onClick={() => setShowVersionMenu(false)}
                                        className="flex w-full items-center justify-between rounded-lg px-2.5 py-1.5 font-semibold text-brand-800 hover:bg-[#F5F2FF]"
                                    >
                                        <span>Draft Search Preview</span>
                                        <span>↗</span>
                                    </a>
                                )}
                                {onViewHistory && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => {
                                            setShowVersionMenu(false);
                                            onViewHistory();
                                        }}
                                        className="flex w-full cursor-pointer items-center justify-between rounded-lg px-2.5 py-1.5 text-left font-semibold text-slate-700 hover:bg-[#F5F2FF]"
                                    >
                                        <span>Version history</span>
                                        <span className="rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600">
                                            {versions.length}
                                        </span>
                                    </button>
                                )}
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => {
                                        setShowVersionMenu(false);
                                        setShowNewVersion((v) => !v);
                                    }}
                                    className="flex w-full cursor-pointer items-center justify-between rounded-lg px-2.5 py-1.5 text-left font-semibold text-slate-700 hover:bg-[#F5F2FF]"
                                >
                                    <span>New blank draft (+ Draft)</span>
                                </button>
                                {activeVersion && !isSampleVersion && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => {
                                            setShowVersionMenu(false);
                                            if (
                                                window.confirm(
                                                    `Duplicate "${activeVersion.label}" into a new editable draft?`,
                                                )
                                            ) {
                                                void onCloneVersion();
                                            }
                                        }}
                                        className="flex w-full cursor-pointer items-center justify-between rounded-lg px-2.5 py-1.5 text-left font-semibold text-slate-700 hover:bg-[#F5F2FF]"
                                    >
                                        <span>Duplicate this draft (Clone)</span>
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() => setShowSwitchDrafts((v) => !v)}
                                    className="flex w-full cursor-pointer items-center justify-between rounded-lg px-2.5 py-1.5 text-left font-semibold text-slate-700 hover:bg-[#F5F2FF]"
                                >
                                    <span>Switch to another draft</span>
                                    <span className="text-[10px] text-slate-400">{showSwitchDrafts ? '▴' : '▾'}</span>
                                </button>

                                {showSwitchDrafts && (
                                    <div className="mt-1 border-t border-slate-100 p-1.5">
                                        <select
                                            aria-label="Select Map Version"
                                            value={activeVersion?.id ?? ''}
                                            onChange={(e) => {
                                                if (e.target.value) {
                                                    onSelectVersion(Number(e.target.value));
                                                    setShowVersionMenu(false);
                                                }
                                            }}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-[11px] font-medium text-slate-900 focus:border-brand-700 focus:outline-none"
                                        >
                                            {versions.length === 0 && <option value="">No map versions yet</option>}
                                            {versions.map((v) => (
                                                <option key={v.id} value={v.id}>
                                                    v{v.version_number} [{v.status.toUpperCase()}] — {v.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>

                {/* Simple Status Card (No v-numbers or long version labels) */}
                {activeVersion ? (
                    <div
                        className={`space-y-2 rounded-xl border p-3 ${
                            activeVersion.status === 'published'
                                ? 'border-emerald-200 bg-emerald-50/50'
                                : activeVersion.status === 'draft'
                                  ? 'border-amber-200 bg-amber-50/50'
                                  : 'border-slate-200 bg-slate-50'
                        }`}
                    >
                        {activeVersion.status === 'published' ? (
                            <>
                                <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-100 px-2.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-emerald-900">
                                    ● LIVE MAP
                                </span>
                                <p className="text-[11px] font-medium text-slate-700">
                                    This is what students see. Read-only.
                                </p>
                                {!isSampleVersion && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => void onCloneVersion()}
                                        className="w-full cursor-pointer rounded-xl bg-[#5B21B6] py-2 text-xs font-bold text-white shadow-xs transition hover:bg-[#4C1D95] disabled:opacity-50"
                                    >
                                        Start editing
                                    </button>
                                )}
                            </>
                        ) : activeVersion.status === 'draft' ? (
                            <>
                                <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-100 px-2.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-amber-950">
                                    ● DRAFT
                                </span>
                                <p className="text-[11px] font-medium text-slate-700">
                                    Changes are not visible to students until you publish.
                                </p>
                                {formatRelativeUpdatedTime(activeVersion.updated_at) && (
                                    <p className="text-[10px] font-medium text-slate-500">
                                        Last updated {formatRelativeUpdatedTime(activeVersion.updated_at)}
                                    </p>
                                )}
                            </>
                        ) : (
                            <>
                                <span className="inline-flex items-center gap-1.5 rounded-full bg-slate-200 px-2.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-slate-800">
                                    ● ARCHIVED
                                </span>
                                <p className="text-[11px] font-medium text-slate-600">
                                    Historical snapshot. Read-only.
                                </p>
                                {!isSampleVersion && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => void onCloneVersion()}
                                        className="w-full cursor-pointer rounded-xl border border-[#EDE9FE] bg-white py-1.5 text-xs font-bold text-[#5B21B6] transition hover:bg-[#F5F2FF] disabled:opacity-50"
                                    >
                                        Duplicate to edit
                                    </button>
                                )}
                            </>
                        )}
                    </div>
                ) : (
                    <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50 p-3 text-xs text-slate-500">
                        No map version selected.
                    </div>
                )}

                {/* dev tool: + Create [SAMPLE DATA] Floor hidden from UI
                <button
                    type="button"
                    disabled={busy}
                    onClick={onCreateSampleData}
                    className="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-[11px] font-semibold text-amber-800 transition hover:bg-amber-100 disabled:opacity-50"
                >
                    + Create [SAMPLE DATA] Floor
                </button>
                */}

                {isSampleVersion && isDraftEditable && activeVersion && (
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => onDeleteSampleData(activeVersion.id)}
                        className="w-full rounded-lg border border-rose-300 bg-rose-50 px-2.5 py-1 text-[11px] font-semibold text-rose-700 transition hover:bg-rose-100 disabled:opacity-50"
                    >
                        Delete [SAMPLE DATA]
                    </button>
                )}

                {/* Plain-Language Readiness Line */}
                {activeVersion && readiness && (() => {
                    const criticalCount = validation?.critical_count ?? 0;
                    const unverifiedCount = readiness.unverified_count;
                    const isReady = readiness.can_publish && criticalCount === 0;

                    return (
                        <div className="space-y-2">
                            {isReady ? (
                                <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-800">
                                    ✓ Ready to publish
                                </div>
                            ) : criticalCount > 0 ? (
                                <div className="flex items-center justify-between gap-2 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-[11px] text-rose-900">
                                    <span className="font-semibold">
                                        {criticalCount.toLocaleString()} {criticalCount === 1 ? 'problem' : 'problems'} must be fixed
                                    </span>
                                    {onOpenValidation && (
                                        <button
                                            type="button"
                                            onClick={onOpenValidation}
                                            className="shrink-0 cursor-pointer font-bold text-rose-700 underline hover:text-rose-900"
                                        >
                                            Review
                                        </button>
                                    )}
                                </div>
                            ) : (
                                <div className="flex items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-950">
                                    <span className="font-semibold">
                                        {unverifiedCount.toLocaleString()} {unverifiedCount === 1 ? 'item needs' : 'items need'} verification
                                    </span>
                                    {onOpenVerification && (
                                        <button
                                            type="button"
                                            onClick={onOpenVerification}
                                            className="shrink-0 cursor-pointer font-bold text-[#5B21B6] underline hover:text-[#3B0764]"
                                        >
                                            Review
                                        </button>
                                    )}
                                </div>
                            )}

                            {/* Draft Action Buttons */}
                            {isDraftEditable && (
                                <div className="space-y-1.5">
                                    {canPublish && (
                                        <button
                                            type="button"
                                            disabled={busy || !isReady}
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        'Publish this fully verified and validated MapVersion live for public kiosks and QR mobile users?',
                                                    )
                                                ) {
                                                    void onPublishVersion();
                                                }
                                            }}
                                            title={
                                                isReady
                                                    ? 'Publish live for public kiosks and students'
                                                    : 'Resolve validation problems and verify all items before publishing'
                                            }
                                            className="w-full cursor-pointer rounded-xl bg-[#5B21B6] py-2 text-xs font-bold text-white shadow-xs transition hover:bg-[#4C1D95] disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                                        >
                                            Publish to kiosks
                                        </button>
                                    )}

                                    <a
                                        href={`/admin/preview/kiosks?preview_draft=1&draft_version_id=${activeVersion.id}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="block w-full rounded-xl border border-[#EDE9FE] bg-[#F5F2FF] py-1.5 text-center text-[11px] font-semibold text-[#5B21B6] transition hover:bg-[#EDE9FE]"
                                    >
                                        Preview on kiosk ↗
                                    </a>

                                    {!canPublish && (
                                        <div className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-[11px] text-slate-700">
                                            <strong className="text-slate-900">Administrator-only action:</strong> Map Editors can
                                            save, edit, validate, and verify drafts, but only an Administrator can publish.
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    );
                })()}

                {showNewVersion && (
                    <form onSubmit={handleCreateVersionSubmit} className="space-y-2 rounded-xl border border-brand-100 bg-brand-50/50 p-2.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-bold text-brand-900">New Blank Draft</span>
                            <button
                                type="button"
                                onClick={() => setShowNewVersion(false)}
                                className="cursor-pointer text-[11px] font-semibold text-slate-500 hover:text-slate-800"
                            >
                                Cancel
                            </button>
                        </div>
                        <input
                            type="text"
                            required
                            placeholder="Draft label (e.g. Second Semester Update)"
                            value={newVersionLabel}
                            onChange={(e) => setNewVersionLabel(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs focus:border-brand-700 focus:outline-none"
                        />
                        <input
                            type="text"
                            placeholder="Optional notes"
                            value={newVersionNotes}
                            onChange={(e) => setNewVersionNotes(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs focus:border-brand-700 focus:outline-none"
                        />
                        <button
                            type="submit"
                            disabled={busy}
                            className="w-full rounded-lg bg-brand-700 py-1.5 text-xs font-semibold text-white transition hover:bg-brand-800"
                        >
                            Create Draft
                        </button>
                    </form>
                )}
            </section>

            {/* Campus Overview Switcher */}
            {activeVersion && (
                <div className="space-y-1.5">
                    <button
                        type="button"
                        onClick={onSelectOverview}
                        className={`w-full rounded-xl border px-3 py-2 text-left text-xs transition ${
                            overviewMode
                                ? 'border-brand-600 bg-brand-50 text-brand-900 shadow-2xs'
                                : 'border-slate-200 bg-slate-50 text-slate-800 hover:border-brand-200 hover:bg-brand-50/40'
                        }`}
                    >
                        <div className="font-bold">Campus Overview (Outdoor)</div>
                        <div className="text-[10px] text-slate-600">
                            View map visualization, outdoor landmarks &amp; walkways
                        </div>
                    </button>
                    {overviewMode && isDraftEditable && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => {
                                if (window.confirm('Confirm all inspected Campus Overview landmarks, outdoor walkways, and bridges as verified?')) {
                                    void onConfirmScope('overview');
                                }
                            }}
                            className="w-full rounded-lg bg-emerald-600 py-1.5 text-[11px] font-semibold text-white transition hover:bg-emerald-700 disabled:opacity-50"
                        >
                            Confirm Campus Overview (Outdoor)
                        </button>
                    )}
                </div>
            )}

            {/* Buildings */}
            <section className="space-y-2 border-b border-slate-100 pb-3.5">
                <div className="flex items-center justify-between">
                    <h2 className="text-xs font-bold uppercase tracking-wider text-brand-800">
                        Buildings ({buildings.length})
                    </h2>
                    {isDraftEditable && (
                        <button
                            type="button"
                            onClick={() => setShowNewBuilding((v) => !v)}
                            className="rounded-lg border border-brand-200 bg-brand-50 px-2 py-0.5 text-[11px] font-semibold text-brand-800 transition hover:bg-brand-100"
                        >
                            {showNewBuilding ? 'Cancel' : '+ Building'}
                        </button>
                    )}
                </div>

                {showNewBuilding && (
                    <form onSubmit={handleCreateBuildingSubmit} className="space-y-1.5 rounded-xl border border-brand-100 bg-brand-50/50 p-2.5">
                        <div className="grid grid-cols-3 gap-1.5">
                            <input
                                type="text"
                                required
                                placeholder="Code"
                                value={bldgCode}
                                onChange={(e) => setBldgCode(e.target.value)}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs uppercase focus:border-brand-700 focus:outline-none"
                            />
                            <input
                                type="text"
                                required
                                placeholder="Building name"
                                value={bldgName}
                                onChange={(e) => setBldgName(e.target.value)}
                                className="col-span-2 rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs focus:border-brand-700 focus:outline-none"
                            />
                        </div>
                        <input
                            type="text"
                            required
                            placeholder="Source reference"
                            value={bldgSource}
                            onChange={(e) => setBldgSource(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs focus:border-brand-700 focus:outline-none"
                        />
                        <button
                            type="submit"
                            disabled={busy}
                            className="w-full rounded-lg bg-brand-700 py-1.5 text-xs font-semibold text-white transition hover:bg-brand-800"
                        >
                            Add Building
                        </button>
                    </form>
                )}

                <div className="space-y-1.5">
                    {buildings.map((b) => {
                        const selected = b.id === selectedBuildingId;
                        return (
                            <div
                                key={b.id}
                                className={`flex items-center justify-between rounded-xl border px-2.5 py-2 text-xs transition ${
                                    selected
                                        ? 'border-brand-600 bg-brand-50 text-brand-900 shadow-2xs'
                                        : 'border-slate-200 bg-white text-slate-800 hover:border-brand-200 hover:bg-brand-50/30'
                                }`}
                            >
                                <button
                                    type="button"
                                    onClick={() => onSelectBuilding(b.id)}
                                    className="flex flex-1 flex-col text-left"
                                >
                                    <span className="font-semibold">
                                        {b.code} — {b.name}
                                    </span>
                                    <span className="text-[10px] text-slate-500">
                                        {b.has_indoor_plans ? 'Indoor Plans' : 'Outdoor Landmark'} ·{' '}
                                        {b.is_verified ? 'Verified' : 'DRAFT / UNVERIFIED'}
                                    </span>
                                </button>
                                {isDraftEditable && (
                                    <div className="ml-1 flex items-center gap-1">
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() =>
                                                onToggleVerify('building', b.id, !b.is_verified, b.source_reference)
                                            }
                                            className={`rounded-md px-1.5 py-0.5 text-[10px] font-semibold ${
                                                b.is_verified
                                                    ? 'bg-emerald-100 text-emerald-800'
                                                    : 'bg-amber-100 text-amber-900'
                                            }`}
                                            title="Toggle verification"
                                        >
                                            {b.is_verified ? 'Verified' : 'Verify'}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() => onDeleteBuilding(b.id)}
                                            className="rounded-md px-1.5 py-0.5 text-[10px] text-rose-700 hover:bg-rose-50"
                                            title="Delete building"
                                        >
                                            ×
                                        </button>
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            </section>

            {/* Floors & Drawing Upload */}
            <section className="space-y-2">
                <div className="flex items-center justify-between">
                    <h2 className="text-xs font-bold uppercase tracking-wider text-brand-800">
                        Floors ({buildingFloors.length})
                    </h2>
                    {isDraftEditable && selectedBuildingId && (
                        <button
                            type="button"
                            onClick={() => setShowNewFloor((v) => !v)}
                            className="rounded-lg border border-brand-200 bg-brand-50 px-2 py-0.5 text-[11px] font-semibold text-brand-800 transition hover:bg-brand-100"
                        >
                            {showNewFloor ? 'Cancel' : '+ Floor'}
                        </button>
                    )}
                </div>

                {showNewFloor && selectedBuildingId && (
                    <form onSubmit={handleCreateFloorSubmit} className="space-y-1.5 rounded-xl border border-brand-100 bg-brand-50/50 p-2.5">
                        <div className="grid grid-cols-3 gap-1.5">
                            <input
                                type="text"
                                required
                                placeholder="e.g. Ground Floor"
                                value={floorName}
                                onChange={(e) => setFloorName(e.target.value)}
                                className="col-span-2 rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs focus:border-brand-700 focus:outline-none"
                            />
                            <input
                                type="number"
                                required
                                value={floorOrder}
                                onChange={(e) => setFloorOrder(e.target.value)}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs focus:border-brand-700 focus:outline-none"
                                title="Level order"
                            />
                        </div>
                        <label className="flex items-center gap-1.5 text-[11px] text-slate-700">
                            <input
                                type="checkbox"
                                checked={floorNotToScale}
                                onChange={(e) => setFloorNotToScale(e.target.checked)}
                            />
                            Drawing is NOT TO SCALE (ESTIMATED)
                        </label>
                        <input
                            type="text"
                            required
                            placeholder="Source PNG filename / note"
                            value={floorSource}
                            onChange={(e) => setFloorSource(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs focus:border-brand-700 focus:outline-none"
                        />
                        <button
                            type="submit"
                            disabled={busy}
                            className="w-full rounded-lg bg-brand-700 py-1.5 text-xs font-semibold text-white transition hover:bg-brand-800"
                        >
                            Add Floor
                        </button>
                    </form>
                )}

                <div className="space-y-1.5">
                    {selectedBuildingId && buildingFloors.length === 0 && (
                        <div className="rounded-xl border border-dashed border-slate-200 p-2.5 text-[11px] text-slate-500">
                            Standalone outdoor landmark (no indoor floor plans). Use <strong>Campus Overview (Outdoor)</strong> above.
                        </div>
                    )}
                    {buildingFloors.map((f) => {
                        const selected = f.id === selectedFloorId;
                        return (
                            <div
                                key={f.id}
                                className={`flex items-center justify-between rounded-xl border px-2.5 py-2 text-xs transition ${
                                    selected
                                        ? 'border-brand-600 bg-brand-50 text-brand-900 shadow-2xs'
                                        : 'border-slate-200 bg-white text-slate-800 hover:border-brand-200 hover:bg-brand-50/30'
                                }`}
                            >
                                <button
                                    type="button"
                                    onClick={() => onSelectFloor(f.id)}
                                    className="flex flex-1 flex-col text-left"
                                >
                                    <span className="font-semibold">
                                        [{f.level_order}] {f.display_name}
                                    </span>
                                    <span className="text-[10px] text-slate-500">
                                        {f.image_path ? `${f.image_width_px}×${f.image_height_px}px` : 'No image'} ·{' '}
                                        {f.is_verified ? 'Verified' : 'DRAFT'}
                                    </span>
                                </button>
                                {isDraftEditable && (
                                    <div className="ml-1 flex items-center gap-1">
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() =>
                                                onToggleVerify('floor', f.id, !f.is_verified, f.source_reference)
                                            }
                                            className={`rounded-md px-1.5 py-0.5 text-[10px] font-semibold ${
                                                f.is_verified
                                                    ? 'bg-emerald-100 text-emerald-800'
                                                    : 'bg-amber-100 text-amber-900'
                                            }`}
                                        >
                                            {f.is_verified ? 'Verified' : 'Verify'}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() => onDeleteFloor(f.id)}
                                            className="rounded-md px-1.5 py-0.5 text-[10px] text-rose-700 hover:bg-rose-50"
                                        >
                                            ×
                                        </button>
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>

                {/* Selected Floor Drawing Upload & Scale Summary */}
                {selectedFloor && isDraftEditable && (
                    <div className="space-y-2 rounded-xl border border-brand-200 bg-brand-50/50 p-3 text-xs">
                        <div className="font-semibold text-brand-900">
                            Drawing Upload ({selectedFloor.display_name})
                        </div>
                        <input
                            type="file"
                            accept="image/png,image/jpeg,image/webp"
                            disabled={busy}
                            onChange={(e) => {
                                const file = e.target.files?.[0];
                                if (file) {
                                    void onUploadFloorImage(selectedFloor.id, file);
                                    e.target.value = '';
                                }
                            }}
                            className="block w-full text-[11px] text-slate-600 file:mr-2 file:rounded-lg file:border-0 file:bg-brand-700 file:px-3 file:py-1 file:text-[11px] file:font-semibold file:text-white hover:file:bg-brand-800"
                        />
                        <div className="text-[11px] text-slate-600">
                            Scale:{' '}
                            {selectedFloor.scale_meters_per_px ? (
                                <span className="font-mono font-semibold text-brand-900">
                                    {toNumber(selectedFloor.scale_meters_per_px).toFixed(5)} m/px
                                </span>
                            ) : (
                                <span className="text-amber-700">Not calibrated</span>
                            )}{' '}
                            · {selectedFloor.scale_note ?? 'NOT TO SCALE'}
                        </div>
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => {
                                if (
                                    window.confirm(
                                        `Confirm ${selectedFloor.display_name} and all its inspected rooms, nodes, edges, stops, and kiosks as verified?`,
                                    )
                                ) {
                                    void onConfirmScope('floor', selectedFloor.id);
                                }
                            }}
                            className="w-full rounded-lg bg-emerald-600 py-1.5 text-[11px] font-semibold text-white transition hover:bg-emerald-700 disabled:opacity-50"
                        >
                            Confirm Selected Floor (Verified)
                        </button>
                    </div>
                )}
            </section>
        </aside>
    );
};
