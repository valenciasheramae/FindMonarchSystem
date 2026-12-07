import React, { useEffect, useState } from 'react';
import {
    CONNECTOR_TYPE_OPTIONS,
    type AdminRouteTestResult,
    type BuildingRecord,
    type ConnectorType,
    type FloorConnectorRecord,
    type FloorRecord,
    type KioskRecord,
    type MapVersionRecord,
    type NavNodeRecord,
    type ReadinessSummary,
    type RoomRecord,
    type ValidationFinding,
    type ValidationReport,
    type VerifiableEntityType,
} from '../../types/campusMap';

interface ConnectorsAndVerificationPanelProps {
    isDraftEditable: boolean;
    canPublish?: boolean;
    busy: boolean;
    versions?: MapVersionRecord[];
    activeVersionId?: number | null;
    requestedTab?: { tab: 'connectors' | 'kiosks' | 'verification' | 'validation' | 'history'; nonce: number } | null;
    selectedBuildingId: number | null;
    selectedFloorId: number | null;
    buildings?: BuildingRecord[];
    floors: FloorRecord[];
    rooms?: RoomRecord[];
    allNodes: NavNodeRecord[];
    connectors: FloorConnectorRecord[];
    kiosks: KioskRecord[];
    readiness: ReadinessSummary | null;
    validation?: ValidationReport | null;
    onCreateConnector: (payload: {
        building_id: number;
        name: string;
        connector_type: ConnectorType;
        is_accessible: boolean;
        source_reference: string;
    }) => Promise<void>;
    onDeleteConnector: (connectorId: number) => Promise<void>;
    onAddConnectorStop: (
        connectorId: number,
        payload: { floor_id: number; nav_node_id: number; can_go_up: boolean; can_go_down: boolean },
    ) => Promise<void>;
    onRemoveConnectorStop: (stopId: number) => Promise<void>;
    onCreateKiosk: (payload: {
        building_id: number | null;
        floor_id: number | null;
        assigned_node_id: number;
        code: string;
        name: string;
        source_reference: string;
    }) => Promise<void>;
    onDeleteKiosk: (kioskId: number) => Promise<void>;
    onVerifyItem: (
        entityType: VerifiableEntityType,
        entityId: number,
        isVerified: boolean,
        sourceReference?: string,
    ) => Promise<void>;
    onRefreshValidation?: () => Promise<void>;
    onTestRoute?: (originNodeId: number, destRoomIds: number[]) => Promise<AdminRouteTestResult>;
    onFocusFinding?: (finding: ValidationFinding) => void;
    onHighlightEdges?: (edgeIds: number[]) => void;
    onSelectVersion?: (versionId: number) => Promise<void> | void;
    onCloneVersionById?: (versionId: number) => Promise<void>;
    onRollbackVersion?: (versionId: number, notes?: string) => Promise<void>;
}

export const ConnectorsAndVerificationPanel: React.FC<ConnectorsAndVerificationPanelProps> = ({
    isDraftEditable,
    canPublish = false,
    busy,
    versions = [],
    activeVersionId = null,
    requestedTab = null,
    selectedBuildingId,
    selectedFloorId,
    buildings = [],
    floors,
    rooms = [],
    allNodes,
    connectors,
    kiosks,
    readiness,
    validation = null,
    onCreateConnector,
    onDeleteConnector,
    onAddConnectorStop,
    onRemoveConnectorStop,
    onCreateKiosk,
    onDeleteKiosk,
    onVerifyItem,
    onRefreshValidation,
    onTestRoute,
    onFocusFinding,
    onHighlightEdges,
    onSelectVersion,
    onCloneVersionById,
    onRollbackVersion,
}) => {
    const [activeTab, setActiveTab] = useState<'connectors' | 'kiosks' | 'verification' | 'validation' | 'history'>(
        'connectors',
    );
    const [rollbackTargetId, setRollbackTargetId] = useState<number | null>(null);
    const [rollbackNotes, setRollbackNotes] = useState('');

    useEffect(() => {
        if (requestedTab) {
            setActiveTab(requestedTab.tab);
        }
    }, [requestedTab]);

    const [testerOriginId, setTesterOriginId] = useState<number | ''>('');
    const [testerDestRoomId, setTesterDestRoomId] = useState<number | ''>('');
    const [testerBusy, setTesterBusy] = useState(false);
    const [testerError, setTesterError] = useState<string | null>(null);
    const [testerResult, setTesterResult] = useState<AdminRouteTestResult | null>(null);

    // Connector form
    const [connName, setConnName] = useState('');
    const [connType, setConnType] = useState<ConnectorType>('stairs');
    const [connAccessible, setConnAccessible] = useState(false);
    const [connSource, setConnSource] = useState('[ADMIN ENTRY]');

    // Stop form per connector
    const [stopConnectorId, setStopConnectorId] = useState<number | ''>('');
    const [stopFloorId, setStopFloorId] = useState<number | ''>('');
    const [stopNodeId, setStopNodeId] = useState<number | ''>('');
    const [stopUp, setStopUp] = useState(true);
    const [stopDown, setStopDown] = useState(true);

    // Kiosk form
    const [kioskCode, setKioskCode] = useState('');
    const [kioskName, setKioskName] = useState('');
    const [kioskNodeId, setKioskNodeId] = useState<number | ''>('');
    const [kioskSource, setKioskSource] = useState('[ADMIN KIOSK CONFIG]');

    const buildingConnectors = selectedBuildingId
        ? connectors.filter((c) => c.building_id === selectedBuildingId)
        : connectors;
    const buildingFloors = selectedBuildingId
        ? floors.filter((f) => f.building_id === selectedBuildingId)
        : floors;
    const floorNodes = selectedFloorId ? allNodes.filter((n) => n.floor_id === selectedFloorId) : allNodes;
    const stopFloorNodes = stopFloorId ? allNodes.filter((n) => n.floor_id === Number(stopFloorId)) : [];

    return (
        <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
            <div className="mb-3 flex flex-wrap items-center gap-1.5 border-b border-slate-200 pb-2">
                {(
                    [
                        ['connectors', `Floor Connectors (${buildingConnectors.length})`],
                        ['kiosks', `Kiosks (${kiosks.length})`],
                        [
                            'verification',
                            `Unverified Queue (${readiness?.unverified_count ?? 0})`,
                        ],
                        [
                            'validation',
                            `Validation & Route Tester (${validation?.critical_count ?? 0} crit / ${validation?.warning_count ?? 0} warn)`,
                        ],
                        ['history', `Version History (${versions.length})`],
                    ] as const
                ).map(([tabKey, tabLabel]) => (
                    <button
                        key={tabKey}
                        type="button"
                        onClick={() => setActiveTab(tabKey)}
                        className={`rounded-md px-3 py-1 text-xs font-semibold transition ${
                            activeTab === tabKey
                                ? 'bg-slate-900 text-white'
                                : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                        }`}
                    >
                        {tabLabel}
                    </button>
                ))}
            </div>

            {/* TAB 1: Multi-floor Vertical Connectors */}
            {activeTab === 'connectors' && (
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="space-y-2">
                        <h3 className="text-xs font-bold uppercase text-slate-600">
                            Vertical Connectors (Stairs / Elevators / Ramps)
                        </h3>
                        {buildingConnectors.length === 0 && (
                            <p className="text-xs text-slate-500">No vertical connectors added for this building yet.</p>
                        )}
                        <div className="max-h-56 space-y-2 overflow-y-auto pr-1">
                            {buildingConnectors.map((conn) => (
                                <div key={conn.id} className="rounded-lg border border-slate-200 bg-slate-50 p-2 text-xs">
                                    <div className="flex items-center justify-between gap-2">
                                        <div>
                                            <span className="font-semibold text-slate-900">{conn.name}</span>{' '}
                                            <span className="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] uppercase">
                                                {conn.connector_type}
                                            </span>{' '}
                                            {conn.is_accessible && (
                                                <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] text-emerald-800">
                                                    Accessible
                                                </span>
                                            )}
                                        </div>
                                        {isDraftEditable && (
                                            <div className="flex items-center gap-1">
                                                <button
                                                    type="button"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        onVerifyItem(
                                                            'floor_connector',
                                                            conn.id,
                                                            !conn.is_verified,
                                                            conn.source_reference,
                                                        )
                                                    }
                                                    className={`rounded px-2 py-0.5 text-[10px] font-semibold ${
                                                        conn.is_verified
                                                            ? 'bg-emerald-100 text-emerald-800'
                                                            : 'bg-amber-100 text-amber-900'
                                                    }`}
                                                >
                                                    {conn.is_verified ? 'Verified' : 'Verify'}
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={busy}
                                                    onClick={() => onDeleteConnector(conn.id)}
                                                    className="rounded px-1.5 py-0.5 text-[10px] text-rose-700 hover:bg-rose-100"
                                                >
                                                    Delete
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                    <div className="mt-1.5 space-y-1 pl-2">
                                        {conn.stops.map((stop) => {
                                            const fl = floors.find((f) => f.id === stop.floor_id);
                                            const nd = allNodes.find((n) => n.id === stop.nav_node_id);
                                            return (
                                                <div
                                                    key={stop.id}
                                                    className="flex items-center justify-between rounded bg-white px-2 py-1 text-[11px]"
                                                >
                                                    <span>
                                                        {fl?.display_name ?? `Floor #${stop.floor_id}`} → Node #
                                                        {stop.nav_node_id} {nd?.label ? `(${nd.label})` : ''} [
                                                        {stop.can_go_up ? 'UP' : ''}
                                                        {stop.can_go_up && stop.can_go_down ? '/' : ''}
                                                        {stop.can_go_down ? 'DN' : ''}]
                                                    </span>
                                                    {isDraftEditable && (
                                                        <div className="flex items-center gap-1">
                                                            <button
                                                                type="button"
                                                                disabled={busy}
                                                                onClick={() =>
                                                                    onVerifyItem(
                                                                        'floor_connector_stop',
                                                                        stop.id,
                                                                        !stop.is_verified,
                                                                    )
                                                                }
                                                                className={`rounded px-1.5 py-0.5 text-[10px] font-semibold ${
                                                                    stop.is_verified
                                                                        ? 'bg-emerald-100 text-emerald-800'
                                                                        : 'bg-amber-100 text-amber-900'
                                                                }`}
                                                            >
                                                                {stop.is_verified ? 'OK' : 'Verify'}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={busy}
                                                                onClick={() => onRemoveConnectorStop(stop.id)}
                                                                className="text-rose-600 hover:underline"
                                                            >
                                                                ×
                                                            </button>
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    {isDraftEditable && selectedBuildingId && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <form
                                onSubmit={async (e) => {
                                    e.preventDefault();
                                    if (!connName.trim() || !connSource.trim()) return;
                                    await onCreateConnector({
                                        building_id: selectedBuildingId,
                                        name: connName.trim(),
                                        connector_type: connType,
                                        is_accessible: connAccessible,
                                        source_reference: connSource.trim(),
                                    });
                                    setConnName('');
                                }}
                                className="space-y-2 rounded-lg border border-slate-200 p-2.5 text-xs"
                            >
                                <div className="font-semibold text-slate-800">New Vertical Connector</div>
                                <input
                                    type="text"
                                    required
                                    placeholder="e.g. West Stairway / Elevator"
                                    value={connName}
                                    onChange={(e) => setConnName(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2 py-1"
                                />
                                <select
                                    value={connType}
                                    onChange={(e) => setConnType(e.target.value as ConnectorType)}
                                    className="w-full rounded border border-slate-300 px-2 py-1"
                                >
                                    {CONNECTOR_TYPE_OPTIONS.map((opt) => (
                                        <option key={opt.value} value={opt.value}>
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                                <label className="flex items-center gap-1.5 text-[11px]">
                                    <input
                                        type="checkbox"
                                        checked={connAccessible}
                                        onChange={(e) => setConnAccessible(e.target.checked)}
                                    />
                                    Wheelchair accessible (draft flag)
                                </label>
                                <input
                                    type="text"
                                    required
                                    placeholder="Source reference"
                                    value={connSource}
                                    onChange={(e) => setConnSource(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2 py-1"
                                />
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="w-full rounded bg-slate-900 py-1 font-medium text-white hover:bg-slate-800"
                                >
                                    Create Connector
                                </button>
                            </form>

                            <form
                                onSubmit={async (e) => {
                                    e.preventDefault();
                                    if (!stopConnectorId || !stopFloorId || !stopNodeId) return;
                                    await onAddConnectorStop(Number(stopConnectorId), {
                                        floor_id: Number(stopFloorId),
                                        nav_node_id: Number(stopNodeId),
                                        can_go_up: stopUp,
                                        can_go_down: stopDown,
                                    });
                                    setStopNodeId('');
                                }}
                                className="space-y-2 rounded-lg border border-slate-200 p-2.5 text-xs"
                            >
                                <div className="font-semibold text-slate-800">Link Floor Stop to Connector</div>
                                <select
                                    required
                                    value={stopConnectorId}
                                    onChange={(e) => setStopConnectorId(e.target.value ? Number(e.target.value) : '')}
                                    className="w-full rounded border border-slate-300 px-2 py-1"
                                >
                                    <option value="">Select connector...</option>
                                    {buildingConnectors.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name} ({c.connector_type})
                                        </option>
                                    ))}
                                </select>
                                <select
                                    required
                                    value={stopFloorId}
                                    onChange={(e) => {
                                        setStopFloorId(e.target.value ? Number(e.target.value) : '');
                                        setStopNodeId('');
                                    }}
                                    className="w-full rounded border border-slate-300 px-2 py-1"
                                >
                                    <option value="">Select floor...</option>
                                    {buildingFloors.map((f) => (
                                        <option key={f.id} value={f.id}>
                                            {f.display_name}
                                        </option>
                                    ))}
                                </select>
                                <select
                                    required
                                    value={stopNodeId}
                                    onChange={(e) => setStopNodeId(e.target.value ? Number(e.target.value) : '')}
                                    className="w-full rounded border border-slate-300 px-2 py-1"
                                >
                                    <option value="">Select node on floor...</option>
                                    {stopFloorNodes.map((n) => (
                                        <option key={n.id} value={n.id}>
                                            #{n.id} {n.label || n.node_type}
                                        </option>
                                    ))}
                                </select>
                                <div className="flex gap-3 text-[11px]">
                                    <label className="flex items-center gap-1">
                                        <input
                                            type="checkbox"
                                            checked={stopUp}
                                            onChange={(e) => setStopUp(e.target.checked)}
                                        />
                                        Can Go Up
                                    </label>
                                    <label className="flex items-center gap-1">
                                        <input
                                            type="checkbox"
                                            checked={stopDown}
                                            onChange={(e) => setStopDown(e.target.checked)}
                                        />
                                        Can Go Down
                                    </label>
                                </div>
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="w-full rounded bg-sky-700 py-1 font-medium text-white hover:bg-sky-800"
                                >
                                    Add Stop
                                </button>
                            </form>
                        </div>
                    )}
                </div>
            )}

            {/* TAB 2: Kiosks */}
            {activeTab === 'kiosks' && (
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="max-h-56 space-y-1.5 overflow-y-auto pr-1 text-xs">
                        {kiosks.length === 0 && <p className="text-slate-500">No kiosks assigned in this draft.</p>}
                        {kiosks.map((k) => (
                            <div
                                key={k.id}
                                className="flex items-center justify-between rounded border border-slate-200 bg-slate-50 px-2.5 py-2"
                            >
                                <div>
                                    <div className="font-semibold text-slate-900">
                                        {k.code} — {k.name}
                                    </div>
                                    <div className="text-[11px] text-slate-500">
                                        Node #{k.assigned_node_id} · {k.is_verified ? 'Verified' : 'DRAFT / UNVERIFIED'}
                                    </div>
                                </div>
                                {isDraftEditable && (
                                    <div className="flex items-center gap-1">
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() =>
                                                onVerifyItem('kiosk', k.id, !k.is_verified, k.source_reference)
                                            }
                                            className={`rounded px-2 py-0.5 text-[10px] font-semibold ${
                                                k.is_verified
                                                    ? 'bg-emerald-100 text-emerald-800'
                                                    : 'bg-amber-100 text-amber-900'
                                            }`}
                                        >
                                            {k.is_verified ? 'Verified' : 'Verify'}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() => onDeleteKiosk(k.id)}
                                            className="rounded px-1.5 py-0.5 text-[10px] text-rose-700 hover:bg-rose-100"
                                        >
                                            Delete
                                        </button>
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>

                    {isDraftEditable && (
                        <form
                            onSubmit={async (e) => {
                                e.preventDefault();
                                if (!kioskCode.trim() || !kioskName.trim() || !kioskNodeId) return;
                                await onCreateKiosk({
                                    building_id: selectedBuildingId,
                                    floor_id: selectedFloorId,
                                    assigned_node_id: Number(kioskNodeId),
                                    code: kioskCode.trim(),
                                    name: kioskName.trim(),
                                    source_reference: kioskSource.trim() || '[ADMIN KIOSK CONFIG]',
                                });
                                setKioskCode('');
                                setKioskName('');
                                setKioskNodeId('');
                            }}
                            className="space-y-2 rounded-lg border border-slate-200 p-2.5 text-xs"
                        >
                            <div className="font-semibold text-slate-800">Assign Kiosk to Node</div>
                            <div className="grid grid-cols-3 gap-1.5">
                                <input
                                    type="text"
                                    required
                                    placeholder="Code"
                                    value={kioskCode}
                                    onChange={(e) => setKioskCode(e.target.value)}
                                    className="rounded border border-slate-300 px-2 py-1 uppercase"
                                />
                                <input
                                    type="text"
                                    required
                                    placeholder="Kiosk Name"
                                    value={kioskName}
                                    onChange={(e) => setKioskName(e.target.value)}
                                    className="col-span-2 rounded border border-slate-300 px-2 py-1"
                                />
                            </div>
                            <select
                                required
                                value={kioskNodeId}
                                onChange={(e) => setKioskNodeId(e.target.value ? Number(e.target.value) : '')}
                                className="w-full rounded border border-slate-300 px-2 py-1"
                            >
                                <option value="">Select node on current floor...</option>
                                {floorNodes.map((n) => (
                                    <option key={n.id} value={n.id}>
                                        #{n.id} {n.label || n.node_type}
                                    </option>
                                ))}
                            </select>
                            <input
                                type="text"
                                placeholder="Source reference"
                                value={kioskSource}
                                onChange={(e) => setKioskSource(e.target.value)}
                                className="w-full rounded border border-slate-300 px-2 py-1"
                            />
                            <button
                                type="submit"
                                disabled={busy}
                                className="w-full rounded bg-pink-700 py-1 font-medium text-white hover:bg-pink-800"
                            >
                                Assign Kiosk
                            </button>
                        </form>
                    )}
                </div>
            )}

            {/* TAB 3: D-2 Unverified Readiness Queue */}
            {activeTab === 'verification' && (
                <div className="space-y-2 text-xs">
                    <div className="flex items-center justify-between text-slate-600">
                        <span>
                            <strong>D-2 Rule:</strong> Draft or unverified items must be confirmed one-by-one with a valid
                            source reference before publishing is allowed.
                        </span>
                    </div>
                    {!readiness || readiness.unverified_items.length === 0 ? (
                        <div className="rounded border border-emerald-200 bg-emerald-50 p-3 font-medium text-emerald-800">
                            Zero unverified items remain in this draft version.
                        </div>
                    ) : (
                        <div className="max-h-56 divide-y divide-slate-200 overflow-y-auto rounded border border-slate-200">
                            {readiness.unverified_items.map((item) => (
                                <div
                                    key={`${item.entity_type}-${item.id}`}
                                    className="flex items-center justify-between px-3 py-1.5"
                                >
                                    <div>
                                        <span className="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-amber-900">
                                            {item.entity_type}
                                        </span>{' '}
                                        <span className="font-medium text-slate-900">{item.label}</span>
                                        {item.source_reference && (
                                            <span className="ml-2 text-[11px] text-slate-500">
                                                src: {item.source_reference}
                                            </span>
                                        )}
                                    </div>
                                    {isDraftEditable && (
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() =>
                                                onVerifyItem(
                                                    item.entity_type,
                                                    item.id,
                                                    true,
                                                    item.source_reference ?? undefined,
                                                )
                                            }
                                            className="rounded bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700"
                                        >
                                            Confirm &amp; Verify
                                        </button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {/* TAB 4: Connectivity Validation, Missing-Data Report & Dual Route Tester */}
            {activeTab === 'validation' && (
                <div className="space-y-4 text-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <span
                                className={`rounded px-2.5 py-1 font-bold ${
                                    validation?.can_publish
                                        ? 'bg-emerald-100 text-emerald-900'
                                        : 'bg-rose-100 text-rose-900'
                                }`}
                            >
                                Publish Gate: {validation?.can_publish ? 'READY' : 'BLOCKED'}
                            </span>
                            <span className="rounded bg-rose-50 px-2 py-1 font-semibold text-rose-800">
                                Critical Blockers: {validation?.critical_count ?? 0}
                            </span>
                            <span className="rounded bg-amber-50 px-2 py-1 font-semibold text-amber-900">
                                Missing-Data Warnings: {validation?.warning_count ?? 0}
                            </span>
                            <span className="rounded bg-slate-100 px-2 py-1 font-semibold text-slate-800">
                                Unverified D-2: {validation?.missing_data.unverified_items_count ?? readiness?.unverified_count ?? 0}
                            </span>
                            {!canPublish && (
                                <span className="rounded border border-slate-300 bg-slate-100 px-2 py-1 font-semibold text-slate-700">
                                    Publish: Administrator Only
                                </span>
                            )}
                        </div>

                        {onRefreshValidation && (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => void onRefreshValidation()}
                                className="rounded bg-slate-900 px-3 py-1.5 font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                            >
                                Re-run Validation Check
                            </button>
                        )}
                    </div>

                    {validation && (
                        <div className="grid gap-3 lg:grid-cols-2">
                            {/* Critical Blockers & Warnings */}
                            <div className="space-y-2 rounded-lg border border-slate-200 p-2.5">
                                <div className="font-bold text-slate-800">
                                    Connectivity &amp; Missing-Data Findings (Click to Jump &amp; Fix)
                                </div>

                                {validation.critical_failures.length === 0 && validation.warnings.length === 0 ? (
                                    <div className="rounded border border-emerald-200 bg-emerald-50 p-2 text-emerald-900">
                                        Zero connectivity blockers or missing-data warnings found.
                                    </div>
                                ) : (
                                    <div className="max-h-60 space-y-1 overflow-y-auto pr-1">
                                        {validation.critical_failures.map((f, idx) => (
                                            <button
                                                key={`crit-${f.code}-${idx}`}
                                                type="button"
                                                onClick={() => onFocusFinding?.(f)}
                                                className="block w-full rounded border border-rose-300 bg-rose-50 px-2.5 py-1.5 text-left hover:bg-rose-100"
                                            >
                                                <div className="font-bold text-rose-900">
                                                    [CRITICAL · {f.code}] {f.label}
                                                </div>
                                                <div className="text-[11px] text-rose-800">{f.message}</div>
                                            </button>
                                        ))}
                                        {validation.warnings.map((w, idx) => (
                                            <button
                                                key={`warn-${w.code}-${idx}`}
                                                type="button"
                                                onClick={() => onFocusFinding?.(w)}
                                                className="block w-full rounded border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-left hover:bg-amber-100"
                                            >
                                                <div className="font-semibold text-amber-950">
                                                    [WARNING · {w.code}] {w.label}
                                                </div>
                                                <div className="text-[11px] text-amber-900">{w.message}</div>
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>

                            {/* Dual-Mode Admin Route Tester */}
                            <div className="space-y-2 rounded-lg border border-slate-200 p-2.5">
                                <div className="font-bold text-slate-800">
                                    Admin Route Tester (Standard vs. Accessible)
                                </div>
                                <form
                                    onSubmit={async (e) => {
                                        e.preventDefault();
                                        if (!onTestRoute || !testerOriginId || !testerDestRoomId) return;
                                        setTesterBusy(true);
                                        setTesterError(null);
                                        try {
                                            const res = await onTestRoute(Number(testerOriginId), [Number(testerDestRoomId)]);
                                            setTesterResult(res);
                                        } catch (err) {
                                            setTesterError(err instanceof Error ? err.message : 'Route test failed.');
                                        } finally {
                                            setTesterBusy(false);
                                        }
                                    }}
                                    className="grid gap-1.5 sm:grid-cols-[1fr_1fr_auto]"
                                >
                                    <select
                                        required
                                        value={testerOriginId}
                                        onChange={(e) => setTesterOriginId(e.target.value ? Number(e.target.value) : '')}
                                        className="rounded border border-slate-300 px-2 py-1"
                                    >
                                        <option value="">Origin node...</option>
                                        {allNodes
                                            .filter((n) => n.label && ['building_entrance', 'kiosk', 'landmark', 'hallway', 'outdoor_walkway'].includes(n.node_type))
                                            .map((n) => {
                                                const b = buildings.find((bg) => bg.id === n.building_id);
                                                return (
                                                    <option key={n.id} value={n.id}>
                                                        #{n.id} {n.label} ({n.is_outdoor ? 'Outdoors' : b?.code ?? '?'})
                                                    </option>
                                                );
                                            })}
                                    </select>

                                    <select
                                        required
                                        value={testerDestRoomId}
                                        onChange={(e) => setTesterDestRoomId(e.target.value ? Number(e.target.value) : '')}
                                        className="rounded border border-slate-300 px-2 py-1"
                                    >
                                        <option value="">Destination room...</option>
                                        {rooms
                                            .filter((r) => !r.staff_only && r.primary_node_id !== null)
                                            .map((r) => {
                                                const b = buildings.find((bg) => bg.id === r.building_id);
                                                return (
                                                    <option key={r.id} value={r.id}>
                                                        {r.name} ({b?.code ?? '?'})
                                                    </option>
                                                );
                                            })}
                                    </select>

                                    <button
                                        type="submit"
                                        disabled={testerBusy || !onTestRoute}
                                        className="rounded bg-sky-700 px-3 py-1 font-bold text-white hover:bg-sky-800 disabled:opacity-50"
                                    >
                                        {testerBusy ? 'Testing...' : 'Test Both'}
                                    </button>
                                </form>

                                {testerError && (
                                    <div className="rounded border border-rose-300 bg-rose-50 px-2 py-1 text-rose-800">
                                        {testerError}
                                    </div>
                                )}

                                {testerResult && (
                                    <div className="grid gap-2 sm:grid-cols-2">
                                        {([testerResult.standard, testerResult.accessible] as const).map((side) => (
                                            <div
                                                key={side.route_mode}
                                                className={`space-y-1 rounded border p-2 ${
                                                    side.route_found
                                                        ? 'border-emerald-300 bg-emerald-50/50'
                                                        : 'border-rose-300 bg-rose-50/60'
                                                }`}
                                            >
                                                <div className="flex items-center justify-between font-bold uppercase">
                                                    <span>{side.route_mode}</span>
                                                    <span>
                                                        {side.route_found
                                                            ? `${side.step_count} steps · ${side.display_total_distance ?? ''}`
                                                            : side.error_code ?? 'NO ROUTE'}
                                                    </span>
                                                </div>
                                                {side.route_found ? (
                                                    <>
                                                        {onHighlightEdges && side.steps && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    const eids = (side.steps ?? []).flatMap(
                                                                        (s) => s.edge_ids ?? (s.edge_id ? [s.edge_id] : []),
                                                                    );
                                                                    onHighlightEdges(eids);
                                                                }}
                                                                className="rounded border border-emerald-500 bg-white px-2 py-0.5 text-[11px] font-semibold text-emerald-900 hover:bg-emerald-50"
                                                            >
                                                                Highlight on Floor Plan
                                                            </button>
                                                        )}
                                                        <ol className="max-h-36 list-decimal space-y-0.5 overflow-y-auto pl-4 text-[11px] text-slate-800">
                                                            {(side.steps ?? []).map((s) => (
                                                                <li key={s.step_index}>
                                                                    <strong>{s.step_type ?? 'STEP'}:</strong> {s.instruction}{' '}
                                                                    <span className="text-slate-500">[{s.display_distance ?? ''}]</span>
                                                                </li>
                                                            ))}
                                                        </ol>
                                                    </>
                                                ) : (
                                                    <div className="space-y-1 text-[11px] text-rose-900">
                                                        <div>{side.error_reason}</div>
                                                        {side.blocking_links?.map((b) => (
                                                            <div key={`${b.edge_id}-${b.blocking_reason}`} className="font-mono text-[10px]">
                                                                • Edge #{b.edge_id}: {b.from_label} → {b.to_label} [{b.blocking_reason}]
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            )}

            {/* TAB 5: Version History & Non-Destructive Rollback */}
            {activeTab === 'history' && (
                <div className="space-y-3 text-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2 text-slate-600">
                        <span>
                            <strong>Version History:</strong> Draft, Published, and Archived versions are permanently
                            preserved.
                            {canPublish
                                ? ' Administrators can roll back an archived version to publish its content as a brand-new live version.'
                                : ' Map Editors can inspect or clone any historical version into a Draft; Administrators perform live rollbacks.'}
                        </span>
                    </div>

                    {versions.length === 0 ? (
                        <div className="rounded border border-slate-200 bg-slate-50 p-3 text-slate-600">
                            No map versions recorded yet.
                        </div>
                    ) : (
                        <div className="max-h-72 overflow-y-auto rounded-lg border border-slate-200">
                            <table className="min-w-full divide-y divide-slate-200 text-left">
                                <thead className="sticky top-0 bg-slate-50 text-[10px] font-bold uppercase text-slate-500">
                                    <tr>
                                        <th className="px-2.5 py-2">Version</th>
                                        <th className="px-2.5 py-2">Status</th>
                                        <th className="px-2.5 py-2">Label &amp; Lineage</th>
                                        <th className="px-2.5 py-2">Audit &amp; Size</th>
                                        <th className="px-2.5 py-2 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200">
                                    {versions.map((ver) => {
                                        const isCurrentView = ver.id === activeVersionId;
                                        const isSample = ver.label.startsWith('[SAMPLE DATA]');
                                        const canRollbackThis =
                                            canPublish &&
                                            ver.status === 'archived' &&
                                            !isSample &&
                                            Boolean(onRollbackVersion);

                                        return (
                                            <React.Fragment key={ver.id}>
                                                <tr className={isCurrentView ? 'bg-sky-50/50' : 'hover:bg-slate-50'}>
                                                    <td className="px-2.5 py-2 font-bold text-slate-900">
                                                        v{ver.version_number}
                                                        {isCurrentView && (
                                                            <div className="text-[10px] font-semibold text-sky-700">
                                                                Viewing
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-2.5 py-2">
                                                        <span
                                                            className={`inline-block rounded px-1.5 py-0.5 text-[10px] font-bold uppercase ${
                                                                ver.status === 'published'
                                                                    ? 'bg-emerald-100 text-emerald-900'
                                                                    : ver.status === 'draft'
                                                                      ? 'bg-amber-100 text-amber-900'
                                                                      : 'bg-slate-200 text-slate-800'
                                                            }`}
                                                        >
                                                            {ver.status}
                                                        </span>
                                                    </td>
                                                    <td className="px-2.5 py-2">
                                                        <div className="font-semibold text-slate-900">{ver.label}</div>
                                                        {ver.rolled_back_from && (
                                                            <div className="text-[11px] font-medium text-indigo-700">
                                                                Rolled back from v{ver.rolled_back_from.version_number}{' '}
                                                                ({ver.rolled_back_from.label})
                                                            </div>
                                                        )}
                                                        {!ver.rolled_back_from && ver.cloned_from && (
                                                            <div className="text-[11px] font-medium text-sky-700">
                                                                Cloned from v{ver.cloned_from.version_number} (
                                                                {ver.cloned_from.label})
                                                            </div>
                                                        )}
                                                        {ver.notes && (
                                                            <div className="text-[11px] text-slate-500">{ver.notes}</div>
                                                        )}
                                                    </td>
                                                    <td className="px-2.5 py-2 text-[11px] text-slate-600">
                                                        <div>
                                                            Created: <strong>{ver.creator?.name ?? 'System'}</strong>
                                                        </div>
                                                        {ver.published_at && (
                                                            <div>
                                                                Published:{' '}
                                                                <strong>{ver.publisher?.name ?? 'Admin'}</strong> (
                                                                {new Date(ver.published_at).toLocaleString()})
                                                            </div>
                                                        )}
                                                        {ver.buildings_count !== undefined && (
                                                            <div className="text-[10px] text-slate-500">
                                                                {ver.buildings_count} bldg · {ver.floors_count ?? 0} fl ·{' '}
                                                                {ver.rooms_count ?? 0} rm · {ver.nav_nodes_count ?? 0}{' '}
                                                                nodes · {ver.kiosks_count ?? 0} kiosks
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-2.5 py-2 text-right">
                                                        <div className="flex flex-wrap justify-end gap-1">
                                                            {!isCurrentView && onSelectVersion && (
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={() => void onSelectVersion(ver.id)}
                                                                    className="rounded border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-100"
                                                                >
                                                                    Inspect
                                                                </button>
                                                            )}
                                                            {!isSample && onCloneVersionById && (
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={() => {
                                                                        if (
                                                                            window.confirm(
                                                                                `Clone v${ver.version_number} (${ver.label}) into an editable Draft version?`,
                                                                            )
                                                                        ) {
                                                                            void onCloneVersionById(ver.id);
                                                                        }
                                                                    }}
                                                                    className="rounded border border-sky-300 bg-sky-50 px-2 py-0.5 text-[11px] font-semibold text-sky-900 hover:bg-sky-100"
                                                                >
                                                                    Clone to Draft
                                                                </button>
                                                            )}
                                                            {canRollbackThis && (
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={() => {
                                                                        setRollbackTargetId(
                                                                            rollbackTargetId === ver.id ? null : ver.id,
                                                                        );
                                                                        setRollbackNotes('');
                                                                    }}
                                                                    className="rounded border border-indigo-400 bg-indigo-50 px-2 py-0.5 text-[11px] font-bold text-indigo-900 hover:bg-indigo-100"
                                                                >
                                                                    Rollback &amp; Publish New
                                                                </button>
                                                            )}
                                                            {!canPublish && ver.status === 'archived' && !isSample && (
                                                                <span className="rounded border border-slate-200 bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-500">
                                                                    Rollback: Admin Only
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                                {rollbackTargetId === ver.id && canRollbackThis && (
                                                    <tr className="bg-indigo-50/70">
                                                        <td colSpan={5} className="px-3 py-2">
                                                            <form
                                                                onSubmit={async (e) => {
                                                                    e.preventDefault();
                                                                    if (!onRollbackVersion) return;
                                                                    const msg = `Publish archived v${ver.version_number} (${ver.label}) as a NEW live MapVersion? Currently published version will be archived (not deleted).`;
                                                                    if (!window.confirm(msg)) return;
                                                                    await onRollbackVersion(
                                                                        ver.id,
                                                                        rollbackNotes.trim() || undefined,
                                                                    );
                                                                    setRollbackTargetId(null);
                                                                    setRollbackNotes('');
                                                                }}
                                                                className="flex flex-wrap items-center gap-2"
                                                            >
                                                                <span className="font-semibold text-indigo-950">
                                                                    Roll back to v{ver.version_number}:
                                                                </span>
                                                                <input
                                                                    type="text"
                                                                    placeholder="Optional rollback reason (audit notes)..."
                                                                    value={rollbackNotes}
                                                                    onChange={(e) => setRollbackNotes(e.target.value)}
                                                                    className="min-w-[220px] flex-1 rounded border border-indigo-300 bg-white px-2 py-1 text-xs"
                                                                />
                                                                <button
                                                                    type="submit"
                                                                    disabled={busy}
                                                                    className="rounded bg-indigo-700 px-3 py-1 text-[11px] font-bold text-white hover:bg-indigo-800 disabled:opacity-50"
                                                                >
                                                                    Confirm Rollback &amp; Publish
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={() => {
                                                                        setRollbackTargetId(null);
                                                                        setRollbackNotes('');
                                                                    }}
                                                                    className="rounded border border-slate-300 bg-white px-2.5 py-1 text-[11px] text-slate-700"
                                                                >
                                                                    Cancel
                                                                </button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                )}
                                            </React.Fragment>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
};
