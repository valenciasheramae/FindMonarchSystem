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
        <aside className="flex h-full flex-col gap-3 overflow-y-auto rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
            {/* Map Version Selector */}
            <section className="space-y-2 border-b border-slate-200 pb-3">
                <div className="flex items-center justify-between gap-2">
                    <h2 className="text-xs font-bold uppercase tracking-wider text-slate-600">
                        Map Draft Version
                    </h2>
                    <div className="flex items-center gap-1">
                        {onViewHistory && (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={onViewHistory}
                                className="rounded border border-slate-300 px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                            >
                                History ({versions.length})
                            </button>
                        )}
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => setShowNewVersion((v) => !v)}
                            className="rounded border border-slate-300 px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                        >
                            {showNewVersion ? 'Cancel' : '+ Draft'}
                        </button>
                    </div>
                </div>

                <select
                    aria-label="Select Map Version"
                    value={activeVersion?.id ?? ''}
                    onChange={(e) => e.target.value && onSelectVersion(Number(e.target.value))}
                    className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-900"
                >
                    {versions.length === 0 && <option value="">No map versions yet</option>}
                    {versions.map((v) => (
                        <option key={v.id} value={v.id}>
                            v{v.version_number} [{v.status.toUpperCase()}] — {v.label}
                        </option>
                    ))}
                </select>

                <div className="flex flex-wrap gap-1.5">
                    {activeVersion && !isSampleVersion && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => {
                                if (window.confirm(`Clone v${activeVersion.version_number} (${activeVersion.label}) into an editable Draft version?`)) {
                                    void onCloneVersion();
                                }
                            }}
                            className="rounded border border-sky-300 bg-sky-50 px-2 py-1 text-[11px] font-semibold text-sky-900 hover:bg-sky-100 disabled:opacity-50"
                        >
                            Clone v{activeVersion.version_number} to New Draft
                        </button>
                    )}
                    <button
                        type="button"
                        disabled={busy}
                        onClick={onCreateSampleData}
                        className="rounded border border-amber-300 bg-amber-50 px-2 py-1 text-[11px] font-semibold text-amber-800 hover:bg-amber-100 disabled:opacity-50"
                    >
                        + Create [SAMPLE DATA] Floor
                    </button>
                    {isSampleVersion && isDraftEditable && activeVersion && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => onDeleteSampleData(activeVersion.id)}
                            className="rounded border border-rose-300 bg-rose-50 px-2 py-1 text-[11px] font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-50"
                        >
                            Delete [SAMPLE DATA]
                        </button>
                    )}
                </div>

                {activeVersion && readiness && (
                    <div className="space-y-1.5">
                        <div
                            className={`rounded-md border px-2.5 py-1.5 text-[11px] ${
                                readiness.can_publish && (validation?.critical_count ?? 0) === 0
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : 'border-amber-200 bg-amber-50 text-amber-900'
                            }`}
                        >
                            {readiness.can_publish && (validation?.critical_count ?? 0) === 0 ? (
                                <span className="font-semibold">All items verified &amp; connected (ready to publish).</span>
                            ) : (
                                <span>
                                    <strong>{readiness.unverified_count} unverified</strong>
                                    {(validation?.critical_count ?? 0) > 0 && (
                                        <span className="ml-1 font-bold text-rose-700">
                                            · {validation?.critical_count} critical blocker(s)
                                        </span>
                                    )}{' '}
                                    blocked from publishing.
                                </span>
                            )}
                        </div>

                        {activeVersion.status === 'draft' && (
                            <div className="grid grid-cols-2 gap-1.5">
                                <a
                                    href={`/?preview_draft=1&draft_version_id=${activeVersion.id}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="rounded border border-sky-300 bg-sky-50 px-2 py-1 text-center text-[11px] font-semibold text-sky-900 hover:bg-sky-100"
                                >
                                    Draft Search Preview ↗
                                </a>
                                <a
                                    href={`/kiosk?preview_draft=1&draft_version_id=${activeVersion.id}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-center text-[11px] font-semibold text-indigo-900 hover:bg-indigo-100"
                                >
                                    Draft Kiosk Preview ↗
                                </a>
                            </div>
                        )}

                        {canPublish && isDraftEditable && (
                            <button
                                type="button"
                                disabled={busy || !readiness.can_publish || (validation?.critical_count ?? 0) > 0}
                                onClick={() => {
                                    if (window.confirm('Publish this fully verified and validated MapVersion live for public kiosks and QR mobile users?')) {
                                        void onPublishVersion();
                                    }
                                }}
                                title={
                                    readiness.can_publish && (validation?.critical_count ?? 0) === 0
                                        ? 'Publish live for public kiosks and students'
                                        : 'Resolve critical validation blockers and verify all items before publishing'
                                }
                                className="w-full rounded bg-emerald-700 py-1.5 text-[11px] font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                            >
                                Publish Version Live (Validated &amp; D-2)
                            </button>
                        )}
                        {!canPublish && isDraftEditable && (
                            <div className="rounded-md border border-slate-300 bg-slate-100 px-2.5 py-1.5 text-[11px] text-slate-700">
                                <strong className="text-slate-900">Administrator-only action:</strong> Map Editors can
                                save, edit, validate, and verify drafts, but only an Administrator can publish this
                                version live.
                            </div>
                        )}
                    </div>
                )}

                {showNewVersion && (
                    <form onSubmit={handleCreateVersionSubmit} className="space-y-2 rounded-md bg-slate-50 p-2">
                        <input
                            type="text"
                            required
                            placeholder="Draft label (e.g. Phase 4 Upload Test)"
                            value={newVersionLabel}
                            onChange={(e) => setNewVersionLabel(e.target.value)}
                            className="w-full rounded border border-slate-300 px-2 py-1 text-xs"
                        />
                        <input
                            type="text"
                            placeholder="Optional notes"
                            value={newVersionNotes}
                            onChange={(e) => setNewVersionNotes(e.target.value)}
                            className="w-full rounded border border-slate-300 px-2 py-1 text-xs"
                        />
                        <button
                            type="submit"
                            disabled={busy}
                            className="w-full rounded bg-slate-900 py-1 text-xs font-medium text-white hover:bg-slate-800"
                        >
                            Create Draft Version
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
                        className={`w-full rounded-lg border px-2.5 py-2 text-left text-xs transition ${
                            overviewMode
                                ? 'border-emerald-500 bg-emerald-50 text-emerald-950 shadow-sm'
                                : 'border-slate-200 bg-slate-50 text-slate-800 hover:bg-slate-100'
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
                            className="w-full rounded border border-emerald-300 bg-emerald-600 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                        >
                            Confirm Campus Overview (Outdoor)
                        </button>
                    )}
                </div>
            )}

            {/* Buildings */}
            <section className="space-y-2 border-b border-slate-200 pb-3">
                <div className="flex items-center justify-between">
                    <h2 className="text-xs font-bold uppercase tracking-wider text-slate-600">
                        Buildings ({buildings.length})
                    </h2>
                    {isDraftEditable && (
                        <button
                            type="button"
                            onClick={() => setShowNewBuilding((v) => !v)}
                            className="rounded border border-slate-300 px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                        >
                            {showNewBuilding ? 'Cancel' : '+ Building'}
                        </button>
                    )}
                </div>

                {showNewBuilding && (
                    <form onSubmit={handleCreateBuildingSubmit} className="space-y-1.5 rounded-md bg-slate-50 p-2">
                        <div className="grid grid-cols-3 gap-1.5">
                            <input
                                type="text"
                                required
                                placeholder="Code"
                                value={bldgCode}
                                onChange={(e) => setBldgCode(e.target.value)}
                                className="rounded border border-slate-300 px-2 py-1 text-xs uppercase"
                            />
                            <input
                                type="text"
                                required
                                placeholder="Building name"
                                value={bldgName}
                                onChange={(e) => setBldgName(e.target.value)}
                                className="col-span-2 rounded border border-slate-300 px-2 py-1 text-xs"
                            />
                        </div>
                        <input
                            type="text"
                            required
                            placeholder="Source reference"
                            value={bldgSource}
                            onChange={(e) => setBldgSource(e.target.value)}
                            className="w-full rounded border border-slate-300 px-2 py-1 text-xs"
                        />
                        <button
                            type="submit"
                            disabled={busy}
                            className="w-full rounded bg-sky-700 py-1 text-xs font-medium text-white hover:bg-sky-800"
                        >
                            Add Building
                        </button>
                    </form>
                )}

                <div className="space-y-1">
                    {buildings.map((b) => {
                        const selected = b.id === selectedBuildingId;
                        return (
                            <div
                                key={b.id}
                                className={`flex items-center justify-between rounded-md border px-2 py-1.5 text-xs ${
                                    selected
                                        ? 'border-sky-500 bg-sky-50 text-sky-950'
                                        : 'border-slate-200 bg-white text-slate-800 hover:bg-slate-50'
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
                                            className={`rounded px-1.5 py-0.5 text-[10px] font-semibold ${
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
                                            className="rounded px-1.5 py-0.5 text-[10px] text-rose-700 hover:bg-rose-50"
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
                    <h2 className="text-xs font-bold uppercase tracking-wider text-slate-600">
                        Floors ({buildingFloors.length})
                    </h2>
                    {isDraftEditable && selectedBuildingId && (
                        <button
                            type="button"
                            onClick={() => setShowNewFloor((v) => !v)}
                            className="rounded border border-slate-300 px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                        >
                            {showNewFloor ? 'Cancel' : '+ Floor'}
                        </button>
                    )}
                </div>

                {showNewFloor && selectedBuildingId && (
                    <form onSubmit={handleCreateFloorSubmit} className="space-y-1.5 rounded-md bg-slate-50 p-2">
                        <div className="grid grid-cols-3 gap-1.5">
                            <input
                                type="text"
                                required
                                placeholder="e.g. Ground Floor"
                                value={floorName}
                                onChange={(e) => setFloorName(e.target.value)}
                                className="col-span-2 rounded border border-slate-300 px-2 py-1 text-xs"
                            />
                            <input
                                type="number"
                                required
                                value={floorOrder}
                                onChange={(e) => setFloorOrder(e.target.value)}
                                className="rounded border border-slate-300 px-2 py-1 text-xs"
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
                            className="w-full rounded border border-slate-300 px-2 py-1 text-xs"
                        />
                        <button
                            type="submit"
                            disabled={busy}
                            className="w-full rounded bg-sky-700 py-1 text-xs font-medium text-white hover:bg-sky-800"
                        >
                            Add Floor
                        </button>
                    </form>
                )}

                <div className="space-y-1">
                    {selectedBuildingId && buildingFloors.length === 0 && (
                        <div className="rounded border border-dashed border-slate-200 p-2 text-[11px] text-slate-500">
                            Standalone outdoor landmark (no indoor floor plans). Use <strong>Campus Overview (Outdoor)</strong> above.
                        </div>
                    )}
                    {buildingFloors.map((f) => {
                        const selected = f.id === selectedFloorId;
                        return (
                            <div
                                key={f.id}
                                className={`flex items-center justify-between rounded-md border px-2 py-1.5 text-xs ${
                                    selected
                                        ? 'border-sky-500 bg-sky-50 text-sky-950'
                                        : 'border-slate-200 bg-white text-slate-800 hover:bg-slate-50'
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
                                            className={`rounded px-1.5 py-0.5 text-[10px] font-semibold ${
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
                                            className="rounded px-1.5 py-0.5 text-[10px] text-rose-700 hover:bg-rose-50"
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
                    <div className="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-xs">
                        <div className="font-semibold text-slate-800">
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
                            className="block w-full text-[11px] text-slate-600 file:mr-2 file:rounded file:border-0 file:bg-sky-700 file:px-2.5 file:py-1 file:text-[11px] file:font-semibold file:text-white hover:file:bg-sky-800"
                        />
                        <div className="text-[11px] text-slate-600">
                            Scale:{' '}
                            {selectedFloor.scale_meters_per_px ? (
                                <span className="font-mono font-semibold text-slate-800">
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
                            className="w-full rounded bg-emerald-600 py-1.5 text-[11px] font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                        >
                            Confirm Selected Floor (Verified)
                        </button>
                    </div>
                )}
            </section>
        </aside>
    );
};
