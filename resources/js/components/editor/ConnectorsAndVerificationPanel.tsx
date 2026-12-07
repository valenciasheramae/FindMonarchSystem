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

function formatDirectionArrows(canUp: boolean, canDown: boolean): string {
    if (canUp && canDown) return '↕';
    if (canUp) return '↑';
    if (canDown) return '↓';
    return '—';
}

function formatCompactFloorChipName(floorName: string, buildingName?: string): string {
    let text = floorName.trim();
    if (buildingName) {
        const escaped = buildingName.trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        if (escaped) {
            text = text.replace(new RegExp(`^${escaped}(?:\\s*[-–—:·/|]\\s*|\\s+)`, 'i'), '').trim();
        }
    }
    text = text.replace(/\s+floor$/i, '').trim();
    const lower = text.toLowerCase();
    const ordinals: Record<string, string> = {
        'lower ground': 'Lower Ground',
        ground: 'Ground',
        first: '1st',
        second: '2nd',
        third: '3rd',
        fourth: '4th',
        fifth: '5th',
        sixth: '6th',
    };
    if (ordinals[lower]) return ordinals[lower];
    return text.replace(/\b\w+/g, (w) => w.charAt(0).toUpperCase() + w.slice(1).toLowerCase());
}

function ConnectorTypeIcon({ type }: { type: ConnectorType }) {
    const cls = 'h-4 w-4 shrink-0 text-[#5B21B6]';
    if (type === 'elevator') {
        return (
            <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                <rect x="4" y="4" width="16" height="16" rx="3" />
                <path strokeLinecap="round" strokeLinejoin="round" d="M9 10l3-3 3 3M9 14l3 3 3-3" />
            </svg>
        );
    }
    if (type === 'ramp') {
        return (
            <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                <path strokeLinecap="round" strokeLinejoin="round" d="M4 18L20 7v11H4z" />
            </svg>
        );
    }
    return (
        <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" d="M4 19h4v-4h4v-4h4V7h4" />
        </svg>
    );
}

const VALIDATION_CODE_TITLES: Record<string, string> = {
    no_active_kiosk: 'No active kiosk configured',
    unreachable_kiosk: 'Kiosk points to missing node',
    documented_stair_stub_unlinked: 'Stairway not connected',
    disconnected_node: 'Disconnected navigation node',
    node_behind_closed_links: 'Only reachable through closed paths',
    public_room_without_door_node: 'Public room missing doorway node',
    staff_room_without_door_node: 'Staff room missing doorway node',
    unreachable_public_room: 'Public room cannot be reached',
    unreachable_staff_room: 'Staff room in restricted area',
    floor_without_vertical_or_bridge_link: 'Floor lacks stairs or elevator link',
    unreachable_floor: 'Floor not reachable from kiosks',
    building_without_entrance_connection: 'Building lacks entrance connection',
    accessible_edge_unverified: 'Accessible path not verified',
    accessible_connector_unverified: 'Accessible connector not verified',
};

function formatValidationFindingTitle(code: string): string {
    if (VALIDATION_CODE_TITLES[code]) {
        return VALIDATION_CODE_TITLES[code];
    }
    return code
        .split('_')
        .filter(Boolean)
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' ');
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

    // Validation findings UI filter state
    const [findingSeverityFilter, setFindingSeverityFilter] = useState<'all' | 'critical' | 'warning'>('all');
    const [findingBuildingFilter, setFindingBuildingFilter] = useState<number | 'all'>('all');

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

    // Connector panel UI state
    const [connectorDrawerOpen, setConnectorDrawerOpen] = useState(false);
    const [openMenuConnectorId, setOpenMenuConnectorId] = useState<number | null>(null);
    const [removeStopMenuConnectorId, setRemoveStopMenuConnectorId] = useState<number | null>(null);
    const [expandedConnectorIds, setExpandedConnectorIds] = useState<number[]>([]);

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
        <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <div className="mb-3.5 flex flex-wrap items-center gap-1.5 border-b border-slate-100 pb-2.5">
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
                        className={`rounded-xl px-3.5 py-1.5 text-xs font-semibold transition ${
                            activeTab === tabKey
                                ? 'bg-brand-700 text-white shadow-xs'
                                : 'bg-brand-50 text-brand-800 hover:bg-brand-100'
                        }`}
                    >
                        {tabLabel}
                    </button>
                ))}
            </div>

            {/* TAB 1: Multi-floor Vertical Connectors */}
            {activeTab === 'connectors' && (
                <div className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-xs font-bold uppercase tracking-wider text-brand-800">
                            Vertical Connectors (Stairs / Elevators / Ramps)
                        </h3>
                        {isDraftEditable && selectedBuildingId && (
                            <button
                                type="button"
                                onClick={() => setConnectorDrawerOpen(true)}
                                className="inline-flex cursor-pointer items-center gap-1.5 rounded-xl bg-brand-700 px-3.5 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-brand-800"
                            >
                                <span>+ Add connector</span>
                            </button>
                        )}
                    </div>

                    {buildingConnectors.length === 0 ? (
                        <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50 p-5 text-center text-xs text-slate-500">
                            No vertical connectors added for this building yet.
                        </div>
                    ) : (
                        <div className="max-h-72 space-y-2.5 overflow-y-auto pr-1">
                            {buildingConnectors.map((conn) => {
                                const bldg = buildings.find((b) => b.id === conn.building_id);
                                const sortedStops = [...conn.stops].sort((a, b) => {
                                    const fa = floors.find((f) => f.id === a.floor_id)?.level_order ?? 0;
                                    const fb = floors.find((f) => f.id === b.floor_id)?.level_order ?? 0;
                                    return fa - fb;
                                });
                                const isExpanded = expandedConnectorIds.includes(conn.id);
                                const isMenuOpen = openMenuConnectorId === conn.id;
                                const isRemovePickerOpen = removeStopMenuConnectorId === conn.id;
                                const unverifiedStops = sortedStops.filter((s) => !s.is_verified);

                                return (
                                    <div
                                        key={conn.id}
                                        className="rounded-2xl border border-[#EDE9FE] bg-white p-3.5 text-xs shadow-2xs transition hover:border-[#C4B5FD]"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-[#F5F2FF]">
                                                    <ConnectorTypeIcon type={conn.connector_type} />
                                                </div>
                                                <span className="text-sm font-bold text-slate-900">{conn.name}</span>
                                                <span className="rounded-full bg-[#EDE9FE] px-2.5 py-0.5 text-[10px] font-bold uppercase text-[#5B21B6]">
                                                    {conn.connector_type}
                                                </span>
                                                {conn.is_accessible && (
                                                    <span
                                                        title="Wheelchair accessible"
                                                        className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800"
                                                    >
                                                        ♿
                                                    </span>
                                                )}
                                                {!conn.is_verified && (
                                                    <span
                                                        title="Connector unverified"
                                                        className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-900"
                                                    >
                                                        <span className="h-1.5 w-1.5 rounded-full bg-amber-500" />
                                                        Draft
                                                    </span>
                                                )}
                                            </div>

                                            <div className="relative flex items-center gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setExpandedConnectorIds((prev) =>
                                                            prev.includes(conn.id)
                                                                ? prev.filter((id) => id !== conn.id)
                                                                : [...prev, conn.id],
                                                        )
                                                    }
                                                    className="cursor-pointer rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] font-semibold text-slate-600 transition hover:bg-slate-100"
                                                >
                                                    {isExpanded ? 'Hide details ▴' : 'Details ▾'}
                                                </button>

                                                {isDraftEditable && (
                                                    <div className="relative">
                                                        <button
                                                            type="button"
                                                            aria-label={`Actions for ${conn.name}`}
                                                            onClick={() => {
                                                                setOpenMenuConnectorId(isMenuOpen ? null : conn.id);
                                                                setRemoveStopMenuConnectorId(null);
                                                            }}
                                                            className="flex h-7 w-8 cursor-pointer items-center justify-center rounded-lg border border-[#EDE9FE] bg-[#F5F2FF] text-sm font-extrabold text-[#5B21B6] transition hover:bg-[#EDE9FE]"
                                                        >
                                                            ⋯
                                                        </button>

                                                        {isMenuOpen && (
                                                            <div className="absolute right-0 z-20 mt-1.5 w-56 rounded-xl border border-[#EDE9FE] bg-white p-1.5 text-xs shadow-xl">
                                                                <button
                                                                    type="button"
                                                                    disabled={busy || unverifiedStops.length === 0}
                                                                    onClick={async () => {
                                                                        setOpenMenuConnectorId(null);
                                                                        for (const st of unverifiedStops) {
                                                                            await onVerifyItem('floor_connector_stop', st.id, true);
                                                                        }
                                                                    }}
                                                                    className="flex w-full cursor-pointer items-center justify-between rounded-lg px-2.5 py-1.5 text-left font-semibold text-slate-700 hover:bg-[#F5F2FF] disabled:cursor-not-allowed disabled:opacity-45"
                                                                >
                                                                    <span>Verify all stops</span>
                                                                    {unverifiedStops.length > 0 && (
                                                                        <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900">
                                                                            {unverifiedStops.length}
                                                                        </span>
                                                                    )}
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={async () => {
                                                                        setOpenMenuConnectorId(null);
                                                                        await onVerifyItem(
                                                                            'floor_connector',
                                                                            conn.id,
                                                                            !conn.is_verified,
                                                                            conn.source_reference,
                                                                        );
                                                                    }}
                                                                    className="flex w-full cursor-pointer items-center justify-between rounded-lg px-2.5 py-1.5 text-left font-semibold text-slate-700 hover:bg-[#F5F2FF]"
                                                                >
                                                                    <span>
                                                                        {conn.is_verified ? 'Mark connector unverified' : 'Verify connector'}
                                                                    </span>
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    disabled={busy || sortedStops.length === 0}
                                                                    onClick={() =>
                                                                        setRemoveStopMenuConnectorId(
                                                                            isRemovePickerOpen ? null : conn.id,
                                                                        )
                                                                    }
                                                                    className="flex w-full cursor-pointer items-center justify-between rounded-lg px-2.5 py-1.5 text-left font-semibold text-slate-700 hover:bg-[#F5F2FF] disabled:cursor-not-allowed disabled:opacity-45"
                                                                >
                                                                    <span>Remove stop…</span>
                                                                    <span className="text-[10px] text-slate-400">
                                                                        {isRemovePickerOpen ? '▴' : '▾'}
                                                                    </span>
                                                                </button>

                                                                {isRemovePickerOpen && sortedStops.length > 0 && (
                                                                    <div className="my-1 max-h-32 space-y-1 overflow-y-auto rounded-lg border border-slate-100 bg-slate-50 p-1">
                                                                        {sortedStops.map((st) => {
                                                                            const fl = floors.find((f) => f.id === st.floor_id);
                                                                            return (
                                                                                <button
                                                                                    key={`rm-${st.id}`}
                                                                                    type="button"
                                                                                    disabled={busy}
                                                                                    onClick={async () => {
                                                                                        setOpenMenuConnectorId(null);
                                                                                        setRemoveStopMenuConnectorId(null);
                                                                                        await onRemoveConnectorStop(st.id);
                                                                                    }}
                                                                                    className="flex w-full cursor-pointer items-center justify-between rounded-md px-2 py-1 text-left text-[11px] font-medium text-rose-700 hover:bg-rose-50"
                                                                                >
                                                                                    <span className="truncate">
                                                                                        {fl ? formatCompactFloorChipName(fl.display_name, bldg?.name) : `Floor ${st.floor_id}`}
                                                                                    </span>
                                                                                    <span>Remove</span>
                                                                                </button>
                                                                            );
                                                                        })}
                                                                    </div>
                                                                )}

                                                                <div className="my-1 border-t border-slate-100" />
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={async () => {
                                                                        setOpenMenuConnectorId(null);
                                                                        await onDeleteConnector(conn.id);
                                                                    }}
                                                                    className="flex w-full cursor-pointer items-center rounded-lg px-2.5 py-1.5 text-left font-semibold text-rose-700 hover:bg-rose-50"
                                                                >
                                                                    Delete connector
                                                                </button>
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        </div>

                                        {/* Compact Floor Chain */}
                                        <div className="mt-2.5 flex flex-wrap items-center gap-1.5">
                                            {sortedStops.length === 0 ? (
                                                <span className="text-[11px] italic text-slate-400">
                                                    No floor stops linked yet
                                                </span>
                                            ) : (
                                                sortedStops.map((stop, idx) => {
                                                    const fl = floors.find((f) => f.id === stop.floor_id);
                                                    const nd = allNodes.find((n) => n.id === stop.nav_node_id);
                                                    const chipName = fl
                                                        ? formatCompactFloorChipName(fl.display_name, bldg?.name)
                                                        : 'Floor';
                                                    const arrow = formatDirectionArrows(stop.can_go_up, stop.can_go_down);
                                                    const tooltipText = `Node #${stop.nav_node_id}${nd?.label ? ` (${nd.label})` : ''} · ${stop.is_verified ? 'Verified' : 'Unverified'}`;

                                                    return (
                                                        <React.Fragment key={stop.id}>
                                                            {idx > 0 && (
                                                                <span className="text-xs font-bold text-[#7C3AED]/70" aria-hidden="true">
                                                                    ↔
                                                                </span>
                                                            )}
                                                            <span
                                                                title={tooltipText}
                                                                className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[11px] font-semibold ${
                                                                    stop.is_verified
                                                                        ? 'border-[#EDE9FE] bg-[#F5F2FF] text-[#3B0764]'
                                                                        : 'border-amber-200 bg-amber-50/80 text-amber-950'
                                                                }`}
                                                            >
                                                                {!stop.is_verified && (
                                                                    <span
                                                                        className="h-2 w-2 shrink-0 rounded-full bg-amber-500"
                                                                        title="Unverified stop"
                                                                    />
                                                                )}
                                                                <span>{chipName}</span>
                                                                <span className="text-[11px] font-bold text-[#5B21B6]">{arrow}</span>
                                                            </span>
                                                        </React.Fragment>
                                                    );
                                                })
                                            )}
                                        </div>

                                        {/* Expandable Details Row (raw node IDs & full floor details) */}
                                        {isExpanded && sortedStops.length > 0 && (
                                            <div className="mt-2.5 space-y-1 border-t border-slate-100 pt-2">
                                                {sortedStops.map((stop) => {
                                                    const fl = floors.find((f) => f.id === stop.floor_id);
                                                    const nd = allNodes.find((n) => n.id === stop.nav_node_id);
                                                    const arrow = formatDirectionArrows(stop.can_go_up, stop.can_go_down);
                                                    return (
                                                        <div
                                                            key={`detail-${stop.id}`}
                                                            className="flex items-center justify-between gap-2 rounded-lg bg-slate-50 px-2.5 py-1 text-[11px] text-slate-700"
                                                        >
                                                            <span className="min-w-0 truncate">
                                                                <strong className="text-slate-900">
                                                                    {fl?.display_name ?? `Floor #${stop.floor_id}`}
                                                                </strong>{' '}
                                                                · Node #{stop.nav_node_id}
                                                                {nd?.label ? ` (${nd.label})` : ''}
                                                            </span>
                                                            <span className="flex shrink-0 items-center gap-2 font-semibold">
                                                                <span className="text-[#5B21B6]">{arrow}</span>
                                                                <span
                                                                    className={
                                                                        stop.is_verified ? 'text-emerald-700' : 'text-amber-700'
                                                                    }
                                                                >
                                                                    {stop.is_verified ? 'Verified' : 'Unverified'}
                                                                </span>
                                                            </span>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}

                    {/* Modal / Drawer for Creating Connector & Linking Floor Stops */}
                    {isDraftEditable && selectedBuildingId && connectorDrawerOpen && (
                        <div
                            className="fixed inset-0 z-50 flex items-center justify-center bg-brand-900/60 p-4 backdrop-blur-xs"
                            role="dialog"
                            aria-modal="true"
                            aria-labelledby="connector-drawer-title"
                        >
                            <div className="w-full max-w-2xl overflow-hidden rounded-2xl border border-[#EDE9FE] bg-white shadow-2xl">
                                <div className="flex items-center justify-between bg-gradient-to-r from-[#3B0764] via-[#5B21B6] to-[#7C3AED] px-5 py-3.5 text-white">
                                    <div>
                                        <h4 id="connector-drawer-title" className="text-sm font-bold">
                                            Add Vertical Connector or Floor Stop
                                        </h4>
                                        <p className="text-[11px] text-purple-100">
                                            Create a stairway, elevator, or ramp, or link a node stop on a floor.
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        aria-label="Close connector modal"
                                        onClick={() => setConnectorDrawerOpen(false)}
                                        className="flex h-8 w-8 cursor-pointer items-center justify-center rounded-lg bg-white/15 text-sm font-bold text-white transition hover:bg-white/25"
                                    >
                                        ✕
                                    </button>
                                </div>

                                <div className="grid gap-4 p-5 sm:grid-cols-2">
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
                                        className="space-y-2.5 rounded-xl border border-[#EDE9FE] bg-[#F5F2FF]/60 p-3.5 text-xs"
                                    >
                                        <div className="font-bold text-brand-900">New Vertical Connector</div>
                                        <input
                                            type="text"
                                            required
                                            placeholder="e.g. West Stairway / Elevator"
                                            value={connName}
                                            onChange={(e) => setConnName(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 focus:border-brand-700 focus:outline-none"
                                        />
                                        <select
                                            value={connType}
                                            onChange={(e) => setConnType(e.target.value as ConnectorType)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 focus:border-brand-700 focus:outline-none"
                                        >
                                            {CONNECTOR_TYPE_OPTIONS.map((opt) => (
                                                <option key={opt.value} value={opt.value}>
                                                    {opt.label}
                                                </option>
                                            ))}
                                        </select>
                                        <label className="flex items-center gap-1.5 text-[11px] font-medium text-slate-700">
                                            <input
                                                type="checkbox"
                                                checked={connAccessible}
                                                onChange={(e) => setConnAccessible(e.target.checked)}
                                            />
                                            Wheelchair accessible
                                        </label>
                                        <input
                                            type="text"
                                            required
                                            placeholder="Source reference"
                                            value={connSource}
                                            onChange={(e) => setConnSource(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 focus:border-brand-700 focus:outline-none"
                                        />
                                        <button
                                            type="submit"
                                            disabled={busy}
                                            className="w-full cursor-pointer rounded-lg bg-brand-700 py-2 font-semibold text-white transition hover:bg-brand-800"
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
                                        className="space-y-2.5 rounded-xl border border-[#EDE9FE] bg-[#F5F2FF]/60 p-3.5 text-xs"
                                    >
                                        <div className="font-bold text-brand-900">Link Floor Stop</div>
                                        <select
                                            required
                                            value={stopConnectorId}
                                            onChange={(e) => setStopConnectorId(e.target.value ? Number(e.target.value) : '')}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 focus:border-brand-700 focus:outline-none"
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
                                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 focus:border-brand-700 focus:outline-none"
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
                                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 focus:border-brand-700 focus:outline-none"
                                        >
                                            <option value="">Select node on floor...</option>
                                            {stopFloorNodes.map((n) => (
                                                <option key={n.id} value={n.id}>
                                                    #{n.id} {n.label || n.node_type}
                                                </option>
                                            ))}
                                        </select>
                                        <div className="space-y-1 text-[11px]">
                                            <div className="font-semibold text-slate-700">Allow going up / down</div>
                                            <div className="flex gap-4">
                                                <label className="flex items-center gap-1">
                                                    <input
                                                        type="checkbox"
                                                        checked={stopUp}
                                                        onChange={(e) => setStopUp(e.target.checked)}
                                                    />
                                                    Up (↑)
                                                </label>
                                                <label className="flex items-center gap-1">
                                                    <input
                                                        type="checkbox"
                                                        checked={stopDown}
                                                        onChange={(e) => setStopDown(e.target.checked)}
                                                    />
                                                    Down (↓)
                                                </label>
                                            </div>
                                        </div>
                                        <button
                                            type="submit"
                                            disabled={busy}
                                            className="w-full cursor-pointer rounded-lg bg-brand-700 py-2 font-semibold text-white transition hover:bg-brand-800"
                                        >
                                            Add Stop
                                        </button>
                                    </form>
                                </div>
                            </div>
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
                                className="flex items-center justify-between rounded-xl border border-slate-200 bg-slate-50/70 px-3 py-2"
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
                                            className={`rounded-md px-2 py-0.5 text-[10px] font-semibold ${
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
                                            className="rounded-md px-1.5 py-0.5 text-[10px] text-rose-700 hover:bg-rose-100"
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
                            className="space-y-2 rounded-xl border border-brand-100 bg-brand-50/40 p-3 text-xs"
                        >
                            <div className="font-bold text-brand-900">Assign Kiosk to Node</div>
                            <div className="grid grid-cols-3 gap-1.5">
                                <input
                                    type="text"
                                    required
                                    placeholder="Code"
                                    value={kioskCode}
                                    onChange={(e) => setKioskCode(e.target.value)}
                                    className="rounded-lg border border-slate-300 bg-white px-2 py-1 uppercase focus:border-brand-700 focus:outline-none"
                                />
                                <input
                                    type="text"
                                    required
                                    placeholder="Kiosk Name"
                                    value={kioskName}
                                    onChange={(e) => setKioskName(e.target.value)}
                                    className="col-span-2 rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                                />
                            </div>
                            <select
                                required
                                value={kioskNodeId}
                                onChange={(e) => setKioskNodeId(e.target.value ? Number(e.target.value) : '')}
                                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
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
                                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                            />
                            <button
                                type="submit"
                                disabled={busy}
                                className="w-full rounded-lg bg-brand-700 py-1.5 font-semibold text-white transition hover:bg-brand-800"
                            >
                                Assign Kiosk
                            </button>
                        </form>
                    )}
                </div>
            )}

            {/* TAB 3: D-2 Unverified Readiness Queue */}
            {activeTab === 'verification' && (
                <div className="space-y-2.5 text-xs">
                    <div className="flex items-center justify-between text-slate-600">
                        <span>
                            <strong className="text-brand-800">D-2 Rule:</strong> Draft or unverified items must be confirmed one-by-one with a valid
                            source reference before publishing is allowed.
                        </span>
                    </div>
                    {!readiness || readiness.unverified_items.length === 0 ? (
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 font-medium text-emerald-800">
                            Zero unverified items remain in this draft version.
                        </div>
                    ) : (
                        <div className="max-h-56 divide-y divide-slate-200 overflow-y-auto rounded-xl border border-slate-200">
                            {readiness.unverified_items.map((item) => (
                                <div
                                    key={`${item.entity_type}-${item.id}`}
                                    className="flex items-center justify-between px-3 py-2 even:bg-brand-50/25"
                                >
                                    <div>
                                        <span className="rounded-md bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-amber-900">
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
                                            className="rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700"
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
            {activeTab === 'validation' &&
                (() => {
                    const criticalCount = validation?.critical_count ?? 0;
                    const warningCount = validation?.warning_count ?? 0;
                    const unverifiedCount =
                        validation?.missing_data.unverified_items_count ?? readiness?.unverified_count ?? 0;
                    const blockedOnlyByUnverified =
                        Boolean(validation) &&
                        !validation?.can_publish &&
                        criticalCount === 0 &&
                        unverifiedCount > 0;

                    const allFindings = [
                        ...(validation?.critical_failures ?? []),
                        ...(validation?.warnings ?? []),
                    ];
                    const filteredFindings = allFindings.filter((item) => {
                        if (findingSeverityFilter !== 'all' && item.severity !== findingSeverityFilter) {
                            return false;
                        }
                        if (
                            findingBuildingFilter !== 'all' &&
                            item.building_id !== Number(findingBuildingFilter)
                        ) {
                            return false;
                        }
                        return true;
                    });

                    return (
                        <div className="space-y-4 text-xs">
                            {/* Status Chips Row */}
                            <div className="flex flex-wrap items-center justify-between gap-2.5">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span
                                        className={`rounded-full px-3 py-1 font-bold ${
                                            validation?.can_publish
                                                ? 'bg-emerald-100 text-emerald-900'
                                                : 'bg-rose-100 text-rose-900'
                                        }`}
                                    >
                                        Publish Gate: {validation?.can_publish ? 'READY' : 'BLOCKED'}
                                    </span>

                                    {blockedOnlyByUnverified && (
                                        <span className="inline-flex flex-wrap items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-3 py-1 font-semibold text-amber-950">
                                            <span>
                                                Publish blocked: {unverifiedCount.toLocaleString()}{' '}
                                                {unverifiedCount === 1 ? 'item needs' : 'items need'} verification
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => setActiveTab('verification')}
                                                className="cursor-pointer rounded-full bg-[#5B21B6] px-2.5 py-0.5 text-[11px] font-bold text-white transition hover:bg-[#4C1D95]"
                                            >
                                                Open Unverified Queue
                                            </button>
                                        </span>
                                    )}

                                    <span className="rounded-full bg-rose-50 px-2.5 py-1 font-semibold text-rose-800">
                                        Critical: {criticalCount}
                                    </span>
                                    <span className="rounded-full bg-amber-50 px-2.5 py-1 font-semibold text-amber-900">
                                        Warnings: {warningCount}
                                    </span>
                                    {!blockedOnlyByUnverified && (
                                        <span className="rounded-full bg-brand-50 px-2.5 py-1 font-semibold text-brand-800">
                                            Unverified: {unverifiedCount.toLocaleString()}
                                        </span>
                                    )}
                                    {!canPublish && (
                                        <span className="rounded-full border border-slate-300 bg-slate-100 px-2.5 py-1 font-semibold text-slate-700">
                                            Publish: Administrator Only
                                        </span>
                                    )}
                                </div>

                                {onRefreshValidation && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => void onRefreshValidation()}
                                        className="cursor-pointer rounded-xl bg-brand-700 px-3.5 py-1.5 font-semibold text-white shadow-2xs transition hover:bg-brand-800 disabled:opacity-50"
                                    >
                                        Re-run validation
                                    </button>
                                )}
                            </div>

                            {validation && (
                                <div className="grid min-w-0 gap-3 lg:grid-cols-2">
                                    {/* Left: Filterable Readable Findings List */}
                                    <div className="min-w-0 space-y-2.5 overflow-hidden rounded-2xl border border-[#EDE9FE] bg-white p-3.5 shadow-2xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="font-bold text-slate-800">
                                                Connectivity &amp; Missing-Data Findings ({filteredFindings.length})
                                            </div>
                                            <span className="text-[11px] text-slate-500">Click any item to jump &amp; fix</span>
                                        </div>

                                        {/* Filter Row */}
                                        {allFindings.length > 0 && (
                                            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-100 bg-slate-50 p-1.5">
                                                <div className="flex flex-wrap items-center gap-1">
                                                    {(
                                                        [
                                                            ['all', `All (${allFindings.length})`],
                                                            ['critical', `Critical (${criticalCount})`],
                                                            ['warning', `Warnings (${warningCount})`],
                                                        ] as const
                                                    ).map(([sevKey, sevLabel]) => (
                                                        <button
                                                            key={sevKey}
                                                            type="button"
                                                            onClick={() => setFindingSeverityFilter(sevKey)}
                                                            className={`cursor-pointer rounded-lg px-2.5 py-1 text-[11px] font-semibold transition ${
                                                                findingSeverityFilter === sevKey
                                                                    ? 'bg-[#5B21B6] text-white shadow-2xs'
                                                                    : 'bg-white text-slate-600 hover:bg-[#F5F2FF] hover:text-[#5B21B6]'
                                                            }`}
                                                        >
                                                            {sevLabel}
                                                        </button>
                                                    ))}
                                                </div>

                                                <select
                                                    aria-label="Filter findings by building"
                                                    value={findingBuildingFilter}
                                                    onChange={(e) =>
                                                        setFindingBuildingFilter(
                                                            e.target.value === 'all' ? 'all' : Number(e.target.value),
                                                        )
                                                    }
                                                    className="min-w-0 max-w-[180px] rounded-lg border border-slate-200 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 focus:border-brand-700 focus:outline-none"
                                                >
                                                    <option value="all">All buildings</option>
                                                    {buildings.map((b) => (
                                                        <option key={b.id} value={b.id}>
                                                            {b.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                        )}

                                        {allFindings.length === 0 ? (
                                            <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-emerald-900">
                                                Zero connectivity blockers or missing-data warnings found.
                                            </div>
                                        ) : filteredFindings.length === 0 ? (
                                            <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50 p-4 text-center text-slate-500">
                                                No findings match the current filter.
                                            </div>
                                        ) : (
                                            <div className="max-h-72 space-y-2 overflow-y-auto pr-1">
                                                {filteredFindings.map((item, idx) => {
                                                    const isCrit = item.severity === 'critical';
                                                    const bldg = item.building_id
                                                        ? buildings.find((b) => b.id === item.building_id)
                                                        : null;
                                                    const fl = item.floor_id
                                                        ? floors.find((f) => f.id === item.floor_id)
                                                        : null;
                                                    const locationLine = bldg
                                                        ? fl
                                                            ? `${bldg.name} · ${fl.display_name}`
                                                            : bldg.name
                                                        : fl
                                                          ? fl.display_name
                                                          : 'Campus Overview';

                                                    return (
                                                        <button
                                                            key={`${item.severity}-${item.code}-${item.entity_id ?? idx}-${idx}`}
                                                            type="button"
                                                            onClick={() => onFocusFinding?.(item)}
                                                            className={`block w-full cursor-pointer rounded-xl border border-slate-200 border-l-4 bg-white px-3 py-2 text-left transition hover:bg-[#F5F2FF]/50 ${
                                                                isCrit ? 'border-l-rose-500' : 'border-l-amber-400'
                                                            }`}
                                                        >
                                                            <div className="flex flex-wrap items-center justify-between gap-1.5">
                                                                <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                                                    <span
                                                                        className={`shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${
                                                                            isCrit
                                                                                ? 'bg-rose-100 text-rose-800'
                                                                                : 'bg-amber-100 text-amber-900'
                                                                        }`}
                                                                    >
                                                                        {isCrit ? 'Critical' : 'Warning'}
                                                                    </span>
                                                                    <span className="font-bold text-slate-900">
                                                                        {formatValidationFindingTitle(item.code)}
                                                                    </span>
                                                                </div>
                                                                <span
                                                                    title={item.code}
                                                                    className="max-w-full truncate rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-500"
                                                                >
                                                                    {item.code}
                                                                </span>
                                                            </div>
                                                            <div className="mt-1 text-[11px] font-semibold text-[#5B21B6]">
                                                                {locationLine}
                                                            </div>
                                                            <div className="mt-0.5 text-[11px] text-slate-600">
                                                                {item.message || item.label}
                                                            </div>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        )}
                                    </div>

                                    {/* Right: Dual-Mode Admin Route Tester */}
                                    <div className="min-w-0 space-y-3 overflow-hidden rounded-2xl border border-[#EDE9FE] bg-white p-3.5 shadow-2xs">
                                        <div className="font-bold text-slate-800">
                                            Admin Route Tester (Walking vs. Wheelchair)
                                        </div>
                                        <form
                                            onSubmit={async (e) => {
                                                e.preventDefault();
                                                if (!onTestRoute || !testerOriginId || !testerDestRoomId) return;
                                                setTesterBusy(true);
                                                setTesterError(null);
                                                try {
                                                    const res = await onTestRoute(
                                                        Number(testerOriginId),
                                                        [Number(testerDestRoomId)],
                                                    );
                                                    setTesterResult(res);
                                                } catch (err) {
                                                    setTesterError(
                                                        err instanceof Error ? err.message : 'Route test failed.',
                                                    );
                                                } finally {
                                                    setTesterBusy(false);
                                                }
                                            }}
                                            className="min-w-0 space-y-2.5"
                                        >
                                            <div className="min-w-0">
                                                <label
                                                    htmlFor="tester-origin-select"
                                                    className="mb-1 block text-[11px] font-bold text-slate-700"
                                                >
                                                    From
                                                </label>
                                                <select
                                                    id="tester-origin-select"
                                                    required
                                                    value={testerOriginId}
                                                    onChange={(e) =>
                                                        setTesterOriginId(
                                                            e.target.value ? Number(e.target.value) : '',
                                                        )
                                                    }
                                                    className="w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs text-slate-900 focus:border-brand-700 focus:outline-none"
                                                >
                                                    <option value="">Origin node...</option>
                                                    {allNodes
                                                        .filter(
                                                            (n) =>
                                                                n.label &&
                                                                [
                                                                    'building_entrance',
                                                                    'kiosk',
                                                                    'landmark',
                                                                    'hallway',
                                                                    'outdoor_walkway',
                                                                ].includes(n.node_type),
                                                        )
                                                        .map((n) => {
                                                            const b = buildings.find(
                                                                (bg) => bg.id === n.building_id,
                                                            );
                                                            return (
                                                                <option key={n.id} value={n.id}>
                                                                    #{n.id} {n.label} (
                                                                    {n.is_outdoor ? 'Outdoors' : b?.code ?? '?'})
                                                                </option>
                                                            );
                                                        })}
                                                </select>
                                            </div>

                                            <div className="min-w-0">
                                                <label
                                                    htmlFor="tester-dest-select"
                                                    className="mb-1 block text-[11px] font-bold text-slate-700"
                                                >
                                                    To
                                                </label>
                                                <select
                                                    id="tester-dest-select"
                                                    required
                                                    value={testerDestRoomId}
                                                    onChange={(e) =>
                                                        setTesterDestRoomId(
                                                            e.target.value ? Number(e.target.value) : '',
                                                        )
                                                    }
                                                    className="w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs text-slate-900 focus:border-brand-700 focus:outline-none"
                                                >
                                                    <option value="">Destination room...</option>
                                                    {rooms
                                                        .filter((r) => !r.staff_only && r.primary_node_id !== null)
                                                        .map((r) => {
                                                            const b = buildings.find(
                                                                (bg) => bg.id === r.building_id,
                                                            );
                                                            return (
                                                                <option key={r.id} value={r.id}>
                                                                    {r.name} ({b?.code ?? '?'})
                                                                </option>
                                                            );
                                                        })}
                                                </select>
                                            </div>

                                            <button
                                                type="submit"
                                                disabled={testerBusy || !onTestRoute}
                                                className="flex h-11 w-full cursor-pointer items-center justify-center whitespace-nowrap rounded-xl bg-[#5B21B6] px-4 text-xs font-bold text-white shadow-xs transition hover:bg-[#4C1D95] disabled:opacity-50"
                                            >
                                                {testerBusy ? 'Testing...' : 'Test route (Walking + Wheelchair)'}
                                            </button>
                                        </form>

                                        {testerError && (
                                            <div className="rounded-xl border border-rose-300 bg-rose-50 px-3 py-2 text-rose-800">
                                                {testerError}
                                            </div>
                                        )}

                                        {testerResult && (
                                            <div className="grid min-w-0 gap-2.5 sm:grid-cols-2">
                                                {([testerResult.standard, testerResult.accessible] as const).map(
                                                    (side) => (
                                                        <div
                                                            key={side.route_mode}
                                                            className={`min-w-0 space-y-1.5 overflow-hidden rounded-xl border p-2.5 ${
                                                                side.route_found
                                                                    ? 'border-emerald-300 bg-emerald-50/50'
                                                                    : 'border-rose-300 bg-rose-50/60'
                                                            }`}
                                                        >
                                                            <div className="flex flex-wrap items-center justify-between gap-1 font-bold">
                                                                <span className="text-slate-900">
                                                                    {side.route_mode === 'accessible'
                                                                        ? '♿ Wheelchair'
                                                                        : '🚶 Walking'}
                                                                </span>
                                                                <span className="text-[11px] text-slate-700">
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
                                                                                    (s) =>
                                                                                        s.edge_ids ??
                                                                                        (s.edge_id ? [s.edge_id] : []),
                                                                                );
                                                                                onHighlightEdges(eids);
                                                                            }}
                                                                            className="w-full cursor-pointer rounded-lg border border-brand-500 bg-white px-2.5 py-1 text-[11px] font-semibold text-brand-800 hover:bg-brand-50"
                                                                        >
                                                                            Highlight on Floor Plan
                                                                        </button>
                                                                    )}
                                                                    <ol className="max-h-40 list-decimal space-y-0.5 overflow-y-auto pl-4 text-[11px] text-slate-800">
                                                                        {(side.steps ?? []).map((s) => (
                                                                            <li key={s.step_index}>
                                                                                <strong>{s.step_type ?? 'STEP'}:</strong>{' '}
                                                                                {s.instruction}{' '}
                                                                                <span className="text-slate-500">
                                                                                    [{s.display_distance ?? ''}]
                                                                                </span>
                                                                            </li>
                                                                        ))}
                                                                    </ol>
                                                                </>
                                                            ) : (
                                                                <div className="space-y-1 text-[11px] text-rose-900">
                                                                    <div>{side.error_reason}</div>
                                                                    {side.blocking_links?.map((b) => (
                                                                        <div
                                                                            key={`${b.edge_id}-${b.blocking_reason}`}
                                                                            className="break-words font-mono text-[10px]"
                                                                        >
                                                                            • Edge #{b.edge_id}: {b.from_label} →{' '}
                                                                            {b.to_label} [{b.blocking_reason}]
                                                                        </div>
                                                                    ))}
                                                                </div>
                                                            )}
                                                        </div>
                                                    ),
                                                )}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    );
                })()}

            {/* TAB 5: Version History & Non-Destructive Rollback */}
            {activeTab === 'history' && (
                <div className="space-y-3 text-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2 text-slate-600">
                        <span>
                            <strong className="text-brand-800">Version History:</strong> Draft, Published, and Archived versions are permanently
                            preserved.
                            {canPublish
                                ? ' Administrators can roll back an archived version to publish its content as a brand-new live version.'
                                : ' Map Editors can inspect or clone any historical version into a Draft; Administrators perform live rollbacks.'}
                        </span>
                    </div>

                    {versions.length === 0 ? (
                        <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-slate-600">
                            No map versions recorded yet.
                        </div>
                    ) : (
                        <div className="max-h-72 overflow-y-auto rounded-xl border border-slate-200">
                            <table className="min-w-full divide-y divide-slate-200 text-left">
                                <thead className="sticky top-0 bg-brand-50 text-[10px] font-bold uppercase text-brand-800">
                                    <tr>
                                        <th className="px-3 py-2">Version</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2">Label &amp; Lineage</th>
                                        <th className="px-3 py-2">Audit &amp; Size</th>
                                        <th className="px-3 py-2 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200 bg-white">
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
                                                <tr className={isCurrentView ? 'bg-brand-50/70' : 'even:bg-brand-50/30 hover:bg-brand-50/50'}>
                                                    <td className="px-3 py-2 font-bold text-brand-900">
                                                        v{ver.version_number}
                                                        {isCurrentView && (
                                                            <div className="text-[10px] font-semibold text-brand-700">
                                                                Viewing
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <span
                                                            className={`inline-block rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${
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
                                                    <td className="px-3 py-2">
                                                        <div className="font-semibold text-slate-900">{ver.label}</div>
                                                        {ver.rolled_back_from && (
                                                            <div className="text-[11px] font-medium text-brand-700">
                                                                Rolled back from v{ver.rolled_back_from.version_number}{' '}
                                                                ({ver.rolled_back_from.label})
                                                            </div>
                                                        )}
                                                        {!ver.rolled_back_from && ver.cloned_from && (
                                                            <div className="text-[11px] font-medium text-brand-600">
                                                                Cloned from v{ver.cloned_from.version_number} (
                                                                {ver.cloned_from.label})
                                                            </div>
                                                        )}
                                                        {ver.notes && (
                                                            <div className="text-[11px] text-slate-500">{ver.notes}</div>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-[11px] text-slate-600">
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
                                                    <td className="px-3 py-2 text-right">
                                                        <div className="flex flex-wrap justify-end gap-1">
                                                            {!isCurrentView && onSelectVersion && (
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={() => void onSelectVersion(ver.id)}
                                                                    className="rounded-lg border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-100"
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
                                                                    className="rounded-lg border border-brand-200 bg-brand-50 px-2 py-0.5 text-[11px] font-semibold text-brand-800 hover:bg-brand-100"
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
                                                                    className="rounded-lg border border-brand-400 bg-brand-100 px-2 py-0.5 text-[11px] font-bold text-brand-900 hover:bg-brand-200"
                                                                >
                                                                    Rollback &amp; Publish New
                                                                </button>
                                                            )}
                                                            {!canPublish && ver.status === 'archived' && !isSample && (
                                                                <span className="rounded-lg border border-slate-200 bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-500">
                                                                    Rollback: Admin Only
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                                {rollbackTargetId === ver.id && canRollbackThis && (
                                                    <tr className="bg-brand-50">
                                                        <td colSpan={5} className="px-3 py-2.5">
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
                                                                <span className="font-semibold text-brand-900">
                                                                    Roll back to v{ver.version_number}:
                                                                </span>
                                                                <input
                                                                    type="text"
                                                                    placeholder="Optional rollback reason (audit notes)..."
                                                                    value={rollbackNotes}
                                                                    onChange={(e) => setRollbackNotes(e.target.value)}
                                                                    className="min-w-[220px] flex-1 rounded-lg border border-brand-300 bg-white px-2.5 py-1 text-xs focus:border-brand-700 focus:outline-none"
                                                                />
                                                                <button
                                                                    type="submit"
                                                                    disabled={busy}
                                                                    className="rounded-lg bg-brand-700 px-3 py-1 text-[11px] font-bold text-white hover:bg-brand-800 disabled:opacity-50"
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
                                                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] text-slate-700"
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
