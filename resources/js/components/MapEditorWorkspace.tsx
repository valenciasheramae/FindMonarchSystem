import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { extractApiErrorMessage, mapApi } from '../lib/mapApi';
import type {
    CalibrationPoint,
    EditorToolMode,
    FloorRecord,
    MapVersionRecord,
    MapVersionStatePayload,
    NavNodeRecord,
    SelectedEntity,
    VerifiableEntityType,
} from '../types/campusMap';
import { FloorPlanViewer } from './FloorPlanViewer';
import { ConnectorsAndVerificationPanel } from './editor/ConnectorsAndVerificationPanel';
import { HierarchyPanel } from './editor/HierarchyPanel';
import {
    InspectorPanel,
    type EdgeToolDefaults,
    type NodeToolDefaults,
    type RoomPolygonDraftForm,
} from './editor/InspectorPanel';

const TOOLS: { id: EditorToolMode; label: string; hint: string }[] = [
    { id: 'select', label: 'Select / Drag', hint: 'Select rooms/nodes/edges, drag nodes, Alt+Drag to pan' },
    { id: 'calibrate', label: 'Calibrate Scale', hint: 'Mark 2 points and enter meters (ESTIMATED if NOT TO SCALE)' },
    { id: 'add_node', label: 'Place Node', hint: 'Click floor plan to add a draft graph node' },
    { id: 'connect_edge', label: 'Connect Edge', hint: 'Click Node 1 then Node 2 on this floor' },
    { id: 'draw_polygon', label: 'Draw Room Polygon', hint: 'Click polygon vertices around a room, then save' },
];

function WorkspaceToolIcon({ toolId }: { toolId: EditorToolMode }) {
    const cls = 'h-3.5 w-3.5 shrink-0';
    switch (toolId) {
        case 'select':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M5 3l14 9-6 2-3 6-5-17z" />
                </svg>
            );
        case 'calibrate':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M4 16L16 4l4 4L8 20H4v-4z" />
                </svg>
            );
        case 'add_node':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <circle cx="12" cy="12" r="4" />
                    <path strokeLinecap="round" strokeLinejoin="round" d="M12 3v3m0 12v3m9-9h-3M6 12H3" />
                </svg>
            );
        case 'connect_edge':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <circle cx="6" cy="18" r="2.5" />
                    <circle cx="18" cy="6" r="2.5" />
                    <path strokeLinecap="round" strokeLinejoin="round" d="M8 16l8-8" />
                </svg>
            );
        case 'draw_polygon':
            return (
                <svg className={cls} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M5 7l7-3 7 5-2 10H7L5 7z" />
                </svg>
            );
    }
}

export const MapEditorWorkspace: React.FC = () => {
    const userRole =
        (typeof document !== 'undefined'
            ? document.getElementById('map-editor-root')?.dataset.userRole
            : null) ?? 'map_editor';
    const initialCanPublish =
        typeof document !== 'undefined'
            ? document.getElementById('map-editor-root')?.dataset.canPublish === '1'
            : false;
    const [versions, setVersions] = useState<MapVersionRecord[]>([]);
    const [activeVersionId, setActiveVersionId] = useState<number | null>(null);
    const [mapState, setMapState] = useState<MapVersionStatePayload | null>(null);

    const [selectedBuildingId, setSelectedBuildingId] = useState<number | null>(null);
    const [selectedFloorId, setSelectedFloorId] = useState<number | null>(null);
    const [overviewMode, setOverviewMode] = useState<boolean>(false);
    const [selectedEntity, setSelectedEntity] = useState<SelectedEntity>(null);
    const [toolMode, setToolMode] = useState<EditorToolMode>('select');

    const [calibPointA, setCalibPointA] = useState<CalibrationPoint | null>(null);
    const [calibPointB, setCalibPointB] = useState<CalibrationPoint | null>(null);
    const [draftPolygon, setDraftPolygon] = useState<[number, number][]>([]);
    const [pendingEdgeFromNodeId, setPendingEdgeFromNodeId] = useState<number | null>(null);
    const [highlightedEdgeIds, setHighlightedEdgeIds] = useState<number[]>([]);
    const [imageBustToken, setImageBustToken] = useState<number>(Date.now());
    const [editorViewMode, setEditorViewMode] = useState<'floor_plan' | 'kiosk'>('floor_plan');
    const [showFloorPlanUnderneath, setShowFloorPlanUnderneath] = useState<boolean>(false);

    const [nodeDefaults, setNodeDefaults] = useState<NodeToolDefaults>({
        nodeType: 'hallway',
        label: '',
        sourceReference: '[ADMIN ENTRY]',
    });

    const [edgeDefaults, setEdgeDefaults] = useState<EdgeToolDefaults>({
        edgeType: 'hallway',
        isAccessible: false,
        oneWay: false,
        instructionText: 'Walk along corridor',
        manualDistance: '',
        sourceReference: '[ADMIN ENTRY]',
    });

    const [busy, setBusy] = useState<boolean>(false);
    const [errorBanner, setErrorBanner] = useState<string | null>(null);
    const [statusBanner, setStatusBanner] = useState<string | null>(null);
    const [requestedDockTab, setRequestedDockTab] = useState<{
        tab: 'connectors' | 'kiosks' | 'verification' | 'validation' | 'history';
        nonce: number;
    } | null>(null);

    const notifySuccess = (msg: string) => {
        setErrorBanner(null);
        setStatusBanner(msg);
    };

    const notifyError = (err: unknown) => {
        setStatusBanner(null);
        setErrorBanner(extractApiErrorMessage(err));
    };

    const loadVersionState = useCallback(async (versionId: number) => {
        const payload = await mapApi.getVersionState(versionId);
        setMapState(payload);
        setSelectedBuildingId((prevBldg) => {
            if (prevBldg && payload.buildings.some((b) => b.id === prevBldg)) {
                return prevBldg;
            }
            return payload.buildings[0]?.id ?? null;
        });
        setSelectedFloorId((prevFloor) => {
            if (prevFloor && payload.floors.some((f) => f.id === prevFloor)) {
                return prevFloor;
            }
            const firstBldgId = payload.buildings[0]?.id;
            return (
                payload.floors.find((f) => f.building_id === firstBldgId)?.id ??
                payload.floors[0]?.id ??
                null
            );
        });
    }, []);

    const bootstrap = useCallback(async () => {
        setBusy(true);
        try {
            const list = await mapApi.listVersions();
            setVersions(list);
            const preferred = list.find((v) => v.status === 'draft') ?? list[0] ?? null;
            if (preferred) {
                setActiveVersionId(preferred.id);
                await loadVersionState(preferred.id);
            } else {
                setActiveVersionId(null);
                setMapState(null);
            }
        } catch (err) {
            notifyError(err);
        } finally {
            setBusy(false);
        }
    }, [loadVersionState]);

    useEffect(() => {
        void bootstrap();
    }, [bootstrap]);

    const refreshCurrentState = useCallback(async () => {
        if (!activeVersionId) {
            return;
        }
        const [list] = await Promise.all([mapApi.listVersions(), loadVersionState(activeVersionId)]);
        setVersions(list);
    }, [activeVersionId, loadVersionState]);

    const activeVersion = mapState?.version ?? null;
    const canPublish = mapState?.permissions?.can_publish ?? (userRole === 'admin' && initialCanPublish);
    const isDraftEditable = activeVersion?.status === 'draft';
    const buildings = mapState?.buildings ?? [];
    const floors = mapState?.floors ?? [];

    const selectedBuilding = useMemo(
        () => buildings.find((b) => b.id === selectedBuildingId) ?? null,
        [buildings, selectedBuildingId],
    );

    const selectedFloor = useMemo(
        () => (overviewMode ? null : floors.find((f) => f.id === selectedFloorId) ?? null),
        [floors, selectedFloorId, overviewMode],
    );

    const overviewCanvasFloor = useMemo<FloorRecord | null>(() => {
        if (!overviewMode || !activeVersionId) {
            return null;
        }
        return {
            id: 0,
            map_version_id: activeVersionId,
            building_id: selectedBuildingId ?? buildings[0]?.id ?? 0,
            display_name: 'CAMPUS OVERVIEW (map visualization.png)',
            level_order: 0,
            image_disk: 'campus_maps',
            image_path: 'map visualization.png',
            image_width_px: 733,
            image_height_px: 721,
            scale_meters_per_px: null,
            is_not_to_scale: true,
            scale_verified: false,
            scale_note: 'NOT TO SCALE (ESTIMATED)',
            calibration_json: null,
            source_reference: '[SRC: LAYOUT/map visualization.png]',
            is_verified: false,
        };
    }, [overviewMode, activeVersionId, selectedBuildingId, buildings]);

    const activeCanvasFloor = overviewMode ? overviewCanvasFloor : selectedFloor;

    useEffect(() => {
        setCalibPointA(selectedFloor?.calibration_json?.point_a ?? null);
        setCalibPointB(selectedFloor?.calibration_json?.point_b ?? null);
        setDraftPolygon([]);
        setPendingEdgeFromNodeId(null);
        setSelectedEntity(null);
    }, [selectedFloorId, overviewMode]);

    const floorNodes = useMemo(
        () =>
            overviewMode
                ? (mapState?.nav_nodes ?? []).filter((n) => n.is_outdoor)
                : (mapState?.nav_nodes ?? []).filter((n) => n.floor_id === selectedFloorId),
        [mapState?.nav_nodes, selectedFloorId, overviewMode],
    );

    const floorNodeIdSet = useMemo(() => new Set(floorNodes.map((n) => n.id)), [floorNodes]);

    const floorEdges = useMemo(
        () =>
            (mapState?.nav_edges ?? []).filter(
                (e) => floorNodeIdSet.has(e.from_node_id) && floorNodeIdSet.has(e.to_node_id),
            ),
        [mapState?.nav_edges, floorNodeIdSet],
    );

    const offCanvasBridgeEdges = useMemo(
        () =>
            (mapState?.nav_edges ?? []).filter(
                (e) =>
                    (floorNodeIdSet.has(e.from_node_id) && !floorNodeIdSet.has(e.to_node_id)) ||
                    (!floorNodeIdSet.has(e.from_node_id) && floorNodeIdSet.has(e.to_node_id)),
            ),
        [mapState?.nav_edges, floorNodeIdSet],
    );

    const floorRooms = useMemo(
        () =>
            overviewMode
                ? (mapState?.rooms ?? []).filter((r) => r.floor_id === null)
                : (mapState?.rooms ?? []).filter((r) => r.floor_id === selectedFloorId),
        [mapState?.rooms, selectedFloorId, overviewMode],
    );

    const floorKiosks = useMemo(
        () =>
            overviewMode
                ? []
                : (mapState?.kiosks ?? []).filter((k) => k.floor_id === selectedFloorId),
        [mapState?.kiosks, selectedFloorId, overviewMode],
    );

    const floorImageUrl = overviewMode
        ? activeVersionId
            ? `/admin/api/map-versions/${activeVersionId}/overview-image?v=${imageBustToken}`
            : null
        : selectedFloor?.image_path
          ? `/admin/api/floors/${selectedFloor.id}/image?v=${imageBustToken}`
          : null;

    const runAction = async (fn: () => Promise<string | void>) => {
        setBusy(true);
        try {
            const msg = await fn();
            await refreshCurrentState();
            if (msg) {
                notifySuccess(msg);
            }
        } catch (err) {
            notifyError(err);
        } finally {
            setBusy(false);
        }
    };

    const handleCanvasClick = (x: number, y: number) => {
        if (!activeCanvasFloor || !activeVersionId || !isDraftEditable) {
            return;
        }

        if (toolMode === 'calibrate') {
            if (overviewMode) {
                notifyError(new Error('Scale calibration applies to individual indoor floors.'));
                return;
            }
            if (!calibPointA || (calibPointA && calibPointB)) {
                setCalibPointA({ x, y });
                setCalibPointB(null);
            } else {
                setCalibPointB({ x, y });
            }
            return;
        }

        if (toolMode === 'draw_polygon') {
            setDraftPolygon((prev) => [...prev, [Number(x.toFixed(2)), Number(y.toFixed(2))]]);
            return;
        }

        if (toolMode === 'add_node') {
            void runAction(async () => {
                const created = await mapApi.createNode(activeVersionId, {
                    building_id: overviewMode ? null : activeCanvasFloor.building_id,
                    floor_id: overviewMode ? null : activeCanvasFloor.id,
                    is_outdoor: overviewMode,
                    node_type: nodeDefaults.nodeType,
                    label: nodeDefaults.label.trim() || null,
                    x,
                    y,
                    source_reference: nodeDefaults.sourceReference.trim() || '[ADMIN ENTRY]',
                });
                setSelectedEntity({ type: 'nav_node', id: created.id });
                return `Placed draft node #${created.id} at (${x.toFixed(1)}, ${y.toFixed(1)}).`;
            });
        }
    };

    const handleNodeClick = (node: NavNodeRecord) => {
        if (toolMode === 'connect_edge') {
            if (!isDraftEditable || !activeVersionId) {
                return;
            }
            if (!pendingEdgeFromNodeId) {
                setPendingEdgeFromNodeId(node.id);
                notifySuccess(`Selected start Node #${node.id}. Now click the target node.`);
                return;
            }
            if (pendingEdgeFromNodeId === node.id) {
                setPendingEdgeFromNodeId(null);
                return;
            }
            const fromId = pendingEdgeFromNodeId;
            setPendingEdgeFromNodeId(null);
            void runAction(async () => {
                const manualDist = edgeDefaults.manualDistance.trim()
                    ? Number(edgeDefaults.manualDistance.trim())
                    : null;
                const edge = await mapApi.createEdge(activeVersionId, {
                    from_node_id: fromId,
                    to_node_id: node.id,
                    edge_type: edgeDefaults.edgeType,
                    is_accessible: edgeDefaults.isAccessible,
                    one_way: edgeDefaults.oneWay,
                    distance: manualDist,
                    distance_is_verified: manualDist !== null,
                    instruction_text: edgeDefaults.instructionText.trim() || 'Walk along path',
                    source_reference: edgeDefaults.sourceReference.trim() || '[ADMIN ENTRY]',
                });
                setSelectedEntity({ type: 'nav_edge', id: edge.id });
                return `Connected Node #${fromId} → Node #${node.id} (${edge.distance}m).`;
            });
            return;
        }

        setSelectedEntity({ type: 'nav_node', id: node.id });
    };

    const handleNodeMove = (nodeId: number, x: number, y: number) => {
        if (!isDraftEditable) {
            return;
        }
        void runAction(async () => {
            await mapApi.updateNode(nodeId, { x, y });
            return `Moved Node #${nodeId} to (${x.toFixed(1)}, ${y.toFixed(1)}) — marked DRAFT / UNVERIFIED.`;
        });
    };

    const handleVerify = async (
        entityType: VerifiableEntityType,
        entityId: number,
        nextVerified: boolean,
        sourceReference?: string,
        isVerifiedAccessible?: boolean,
    ) => {
        if (!activeVersionId) {
            return;
        }
        await runAction(async () => {
            await mapApi.verifyEntity(activeVersionId, {
                entity_type: entityType,
                entity_id: entityId,
                is_verified: nextVerified,
                source_reference: sourceReference,
                is_verified_accessible: isVerifiedAccessible,
            });
            return `${entityType} #${entityId} marked ${nextVerified ? 'VERIFIED' : 'DRAFT / UNVERIFIED'}.`;
        });
    };

    const handleSelectAndLoadVersion = useCallback(
        async (versionId: number) => {
            setBusy(true);
            try {
                setActiveVersionId(versionId);
                setSelectedBuildingId(null);
                setSelectedFloorId(null);
                setOverviewMode(false);
                setSelectedEntity(null);
                await loadVersionState(versionId);
                notifySuccess('Loaded map version.');
            } catch (err) {
                notifyError(err);
            } finally {
                setBusy(false);
            }
        },
        [loadVersionState],
    );

    const handleCloneTargetVersion = useCallback(
        async (sourceVersionId: number) => {
            setBusy(true);
            try {
                const cloned = await mapApi.cloneVersion(sourceVersionId);
                const list = await mapApi.listVersions();
                setVersions(list);
                setActiveVersionId(cloned.id);
                setOverviewMode(false);
                setSelectedEntity(null);
                await loadVersionState(cloned.id);
                notifySuccess(`Cloned into editable Draft v${cloned.version_number} (${cloned.label}).`);
            } catch (err) {
                notifyError(err);
            } finally {
                setBusy(false);
            }
        },
        [loadVersionState],
    );

    const handleRollbackTargetVersion = useCallback(
        async (sourceVersionId: number, notes?: string) => {
            setBusy(true);
            try {
                const res = await mapApi.rollbackVersion(sourceVersionId, notes ? { notes } : {});
                const list = await mapApi.listVersions();
                setVersions(list);
                setActiveVersionId(res.version.id);
                setOverviewMode(false);
                setSelectedEntity(null);
                await loadVersionState(res.version.id);
                notifySuccess(
                    `Rolled back v${res.rolled_back_from.version_number} and published new live v${res.version.version_number}.`,
                );
            } catch (err) {
                notifyError(err);
            } finally {
                setBusy(false);
            }
        },
        [loadVersionState],
    );

    const activeToolMeta = TOOLS.find((t) => t.id === toolMode);

    return (
        <div className="space-y-4">
            {/* Workspace Header + Tool Strip */}
            <header className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-5 py-3.5 shadow-sm">
                <div className="space-y-1">
                    <div className="flex flex-wrap items-center gap-2.5">
                        <h1 className="text-lg font-bold text-slate-900">
                            Map Editor Workspace
                        </h1>
                        <span
                            className={`inline-block rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                                canPublish
                                    ? 'border border-brand-200 bg-brand-50 text-brand-800'
                                    : 'border border-amber-200 bg-amber-50 text-amber-900'
                            }`}
                        >
                            {canPublish
                                ? 'Administrator — Publish Enabled'
                                : 'Map Editor (Draft Only — Administrator Required to Publish)'}
                        </span>
                    </div>
                    <p className="text-xs text-slate-600">
                        Draft edits remain <strong className="text-brand-800">UNVERIFIED</strong> until explicitly confirmed per D-2.
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-1.5 rounded-xl border border-brand-100 bg-brand-50/60 p-1.5">
                    {TOOLS.map((tool) => (
                        <button
                            key={tool.id}
                            type="button"
                            disabled={!isDraftEditable && tool.id !== 'select'}
                            onClick={() => {
                                setToolMode(tool.id);
                                setPendingEdgeFromNodeId(null);
                            }}
                            title={tool.hint}
                            className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-semibold transition ${
                                toolMode === tool.id
                                    ? 'bg-brand-700 text-white shadow-xs'
                                    : 'bg-white text-slate-700 border border-slate-200 hover:border-brand-300 hover:text-brand-800 disabled:opacity-40'
                            }`}
                        >
                            <WorkspaceToolIcon toolId={tool.id} />
                            <span>{tool.label}</span>
                        </button>
                    ))}
                </div>
            </header>

            {/* Feedback & Active Hint */}
            {(errorBanner || statusBanner || activeToolMeta) && (
                <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div className="rounded-xl border border-brand-100 bg-brand-50/70 px-3.5 py-2 text-brand-900">
                        <strong className="font-bold text-brand-900">{activeToolMeta?.label}:</strong> {activeToolMeta?.hint}
                    </div>
                    {errorBanner && (
                        <div className="rounded-xl border border-rose-300 bg-rose-50 px-3.5 py-2 font-medium text-rose-800">
                            {errorBanner}
                        </div>
                    )}
                    {statusBanner && (
                        <div className="rounded-xl border border-emerald-300 bg-emerald-50 px-3.5 py-2 font-medium text-emerald-800">
                            {statusBanner}
                        </div>
                    )}
                </div>
            )}

            {/* Main 3-Column Editor Shell */}
            <div className="grid gap-4 lg:grid-cols-[280px_minmax(0,1fr)_320px]" style={{ minHeight: '600px' }}>
                <HierarchyPanel
                    versions={versions}
                    activeVersion={activeVersion}
                    buildings={buildings}
                    floors={floors}
                    readiness={mapState?.readiness ?? null}
                    validation={mapState?.validation ?? null}
                    selectedBuildingId={selectedBuildingId}
                    selectedFloorId={selectedFloorId}
                    overviewMode={overviewMode}
                    userRole={userRole}
                    canPublish={canPublish}
                    busy={busy}
                    onSelectVersion={handleSelectAndLoadVersion}
                    onCreateVersion={async (label, notes) => {
                        setBusy(true);
                        try {
                            const created = await mapApi.createVersion({ label, notes: notes || null });
                            const list = await mapApi.listVersions();
                            setVersions(list);
                            setActiveVersionId(created.id);
                            await loadVersionState(created.id);
                            notifySuccess(`Created draft version v${created.version_number}.`);
                        } catch (err) {
                            notifyError(err);
                        } finally {
                            setBusy(false);
                        }
                    }}
                    onCreateSampleData={async () => {
                        setBusy(true);
                        try {
                            const sample = await mapApi.createSampleData();
                            const list = await mapApi.listVersions();
                            setVersions(list);
                            setActiveVersionId(sample.id);
                            setSelectedBuildingId(null);
                            setSelectedFloorId(null);
                            await loadVersionState(sample.id);
                            notifySuccess('Created deletable [SAMPLE DATA] draft floor with grid PNG.');
                        } catch (err) {
                            notifyError(err);
                        } finally {
                            setBusy(false);
                        }
                    }}
                    onCloneVersion={async () => {
                        if (!activeVersionId) return;
                        await handleCloneTargetVersion(activeVersionId);
                    }}
                    onViewHistory={() =>
                        setRequestedDockTab((prev) => ({ tab: 'history', nonce: (prev?.nonce ?? 0) + 1 }))
                    }
                    onOpenVerification={() =>
                        setRequestedDockTab((prev) => ({ tab: 'verification', nonce: (prev?.nonce ?? 0) + 1 }))
                    }
                    onOpenValidation={() =>
                        setRequestedDockTab((prev) => ({ tab: 'validation', nonce: (prev?.nonce ?? 0) + 1 }))
                    }
                    onDeleteSampleData={async (versionId) => {
                        setBusy(true);
                        try {
                            await mapApi.deleteSampleData(versionId);
                            await bootstrap();
                            notifySuccess('Deleted [SAMPLE DATA] draft version and test grid image.');
                        } catch (err) {
                            notifyError(err);
                        } finally {
                            setBusy(false);
                        }
                    }}
                    onConfirmScope={async (scope, floorId) => {
                        if (!activeVersionId) return;
                        await runAction(async () => {
                            const res = await mapApi.verifyScope(activeVersionId, { scope, floor_id: floorId });
                            return `Confirmed ${res.confirmed_count} item(s). ${res.readiness.unverified_count} unverified item(s) remain in version.`;
                        });
                    }}
                    onPublishVersion={async () => {
                        if (!activeVersionId) return;
                        await runAction(async () => {
                            const res = await mapApi.publishVersion(activeVersionId);
                            return `Published MapVersion v${res.version.version_number} (${res.version.label}) live.`;
                        });
                    }}
                    onSelectOverview={() => {
                        setOverviewMode(true);
                        setSelectedFloorId(null);
                    }}
                    onSelectBuilding={(bId) => {
                        setSelectedBuildingId(bId);
                        const chosen = buildings.find((b) => b.id === bId);
                        if (chosen && !chosen.has_indoor_plans) {
                            setOverviewMode(true);
                            setSelectedFloorId(null);
                            const landmarkRoom = (mapState?.rooms ?? []).find(
                                (r) => r.building_id === bId && r.floor_id === null,
                            );
                            if (landmarkRoom) {
                                setSelectedEntity({ type: 'room', id: landmarkRoom.id });
                            }
                            return;
                        }
                        setOverviewMode(false);
                        const firstFloor = floors.find((f) => f.building_id === bId);
                        setSelectedFloorId(firstFloor?.id ?? null);
                    }}
                    onSelectFloor={(fId) => {
                        setOverviewMode(false);
                        setSelectedFloorId(fId);
                    }}
                    onCreateBuilding={async (payload) => {
                        if (!activeVersionId) return;
                        await runAction(async () => {
                            const b = await mapApi.createBuilding(activeVersionId, payload);
                            setSelectedBuildingId(b.id);
                            setSelectedFloorId(null);
                            return `Created building ${b.code} (${b.name}).`;
                        });
                    }}
                    onDeleteBuilding={async (bId) => {
                        await runAction(async () => {
                            await mapApi.deleteBuilding(bId);
                            setSelectedBuildingId(null);
                            setSelectedFloorId(null);
                            return 'Deleted building.';
                        });
                    }}
                    onCreateFloor={async (bId, payload) => {
                        await runAction(async () => {
                            const fl = await mapApi.createFloor(bId, payload);
                            setSelectedFloorId(fl.id);
                            return `Created floor "${fl.display_name}".`;
                        });
                    }}
                    onDeleteFloor={async (fId) => {
                        await runAction(async () => {
                            await mapApi.deleteFloor(fId);
                            setSelectedFloorId(null);
                            return 'Deleted floor.';
                        });
                    }}
                    onUploadFloorImage={async (fId, file) => {
                        await runAction(async () => {
                            const fl = await mapApi.uploadFloorImage(fId, file);
                            setImageBustToken(Date.now());
                            return `Uploaded private floor plan (${fl.image_width_px}×${fl.image_height_px} px).`;
                        });
                    }}
                    onToggleVerify={(type, id, nextVerified, src) =>
                        handleVerify(type, id, nextVerified, src)
                    }
                />

                <div className="flex min-w-0 flex-col gap-2.5">
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-[#EDE9FE] bg-white px-3.5 py-2.5 shadow-xs">
                        <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Editor map view mode">
                            <button
                                type="button"
                                onClick={() => setEditorViewMode('kiosk')}
                                className={`inline-flex h-[44px] min-h-[44px] items-center gap-2 rounded-xl px-4 text-sm font-bold transition ${
                                    editorViewMode === 'kiosk'
                                        ? 'bg-[#5B21B6] text-white shadow-xs'
                                        : 'bg-[#F3EEFF] text-[#5B21B6] hover:bg-[#EDE9FE]'
                                }`}
                            >
                                <span aria-hidden="true">🗺️</span>
                                <span>Kiosk View</span>
                            </button>
                            <button
                                type="button"
                                onClick={() => setEditorViewMode('floor_plan')}
                                className={`inline-flex h-[44px] min-h-[44px] items-center gap-2 rounded-xl px-4 text-sm font-bold transition ${
                                    editorViewMode === 'floor_plan'
                                        ? 'bg-[#5B21B6] text-white shadow-xs'
                                        : 'bg-[#F3EEFF] text-[#5B21B6] hover:bg-[#EDE9FE]'
                                }`}
                            >
                                <span aria-hidden="true">📐</span>
                                <span>Floor Plan</span>
                            </button>
                        </div>

                        <button
                            type="button"
                            role="switch"
                            aria-checked={showFloorPlanUnderneath}
                            disabled={editorViewMode !== 'kiosk'}
                            onClick={() => setShowFloorPlanUnderneath((prev) => !prev)}
                            title={
                                editorViewMode === 'kiosk'
                                    ? 'Show the original floor-plan image at 25% opacity beneath pastel rooms'
                                    : 'Switch to Kiosk View to preview the floor plan underneath'
                            }
                            className={`inline-flex h-[40px] items-center gap-2.5 rounded-xl border px-3 text-xs font-bold transition ${
                                editorViewMode !== 'kiosk'
                                    ? 'cursor-not-allowed border-slate-200 bg-slate-50 text-slate-400'
                                    : showFloorPlanUnderneath
                                      ? 'border-[#5B21B6] bg-[#F3EEFF] text-[#3B0764]'
                                      : 'border-[#EDE9FE] bg-white text-[#5B21B6] hover:bg-[#F5F2FF]'
                            }`}
                        >
                            <span
                                className={`relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors ${
                                    editorViewMode !== 'kiosk'
                                        ? 'bg-slate-200'
                                        : showFloorPlanUnderneath
                                          ? 'bg-[#5B21B6]'
                                          : 'bg-[#DDD6FE]'
                                }`}
                            >
                                <span
                                    className={`inline-block h-3.5 w-3.5 rounded-full bg-white shadow-xs transition-transform ${
                                        showFloorPlanUnderneath ? 'translate-x-[18px]' : 'translate-x-[3px]'
                                    }`}
                                />
                            </span>
                            <span>Show floor plan underneath</span>
                        </button>
                    </div>

                    <div className="min-h-0 flex-1">
                        <FloorPlanViewer
                            floor={activeCanvasFloor}
                            imageUrl={floorImageUrl}
                            rooms={floorRooms}
                            nodes={floorNodes}
                            edges={floorEdges}
                            kiosks={floorKiosks}
                            toolMode={toolMode}
                            selectedEntity={selectedEntity}
                            draftPolygon={draftPolygon}
                            pendingEdgeFromNodeId={pendingEdgeFromNodeId}
                            calibPointA={calibPointA}
                            calibPointB={calibPointB}
                            highlightedEdgeIds={highlightedEdgeIds}
                            cleanMode={editorViewMode === 'kiosk'}
                            underlayOpacity={editorViewMode === 'kiosk' && showFloorPlanUnderneath ? 0.25 : 0}
                            showLegend={editorViewMode === 'kiosk'}
                            onSelectEntity={setSelectedEntity}
                            onCanvasClick={handleCanvasClick}
                            onNodeClick={handleNodeClick}
                            onNodeMove={handleNodeMove}
                            onCompletePolygon={() => notifySuccess('Polygon loop closed visually — fill Room details on right and click Save Room.')}
                        />
                    </div>
                </div>

                <InspectorPanel
                    isDraftEditable={Boolean(isDraftEditable)}
                    overviewMode={overviewMode}
                    busy={busy}
                    toolMode={toolMode}
                    floor={activeCanvasFloor}
                    floorNodes={floorNodes}
                    floorEdges={floorEdges}
                    bridgeEdges={offCanvasBridgeEdges}
                    allNodes={mapState?.nav_nodes ?? []}
                    floorRooms={floorRooms}
                    floorKiosks={floorKiosks}
                    selectedEntity={selectedEntity}
                    onSelectEdge={(edgeId) => setSelectedEntity({ type: 'nav_edge', id: edgeId })}
                    calibPointA={calibPointA}
                    calibPointB={calibPointB}
                    draftPolygon={draftPolygon}
                    pendingEdgeFromNodeId={pendingEdgeFromNodeId}
                    highlightedEdgeIds={highlightedEdgeIds}
                    nodeToolDefaults={nodeDefaults}
                    edgeToolDefaults={edgeDefaults}
                    onChangeNodeToolDefaults={setNodeDefaults}
                    onChangeEdgeToolDefaults={setEdgeDefaults}
                    onSaveCalibration={async (payload) => {
                        if (!selectedFloor) return;
                        await runAction(async () => {
                            const res = await mapApi.calibrateFloor(selectedFloor.id, payload);
                            return `Saved calibration (${res.floor.scale_meters_per_px} m/px). Re-estimated ${res.reestimated_edges_count} edge(s).`;
                        });
                    }}
                    onClearCalibrationPoints={() => {
                        setCalibPointA(null);
                        setCalibPointB(null);
                    }}
                    onUndoPolygonPoint={() => setDraftPolygon((prev) => prev.slice(0, -1))}
                    onClearPolygon={() => setDraftPolygon([])}
                    onCreateRoomFromPolygon={async (form: RoomPolygonDraftForm) => {
                        if (!activeVersionId) return;
                        const targetBuildingId = overviewMode
                            ? selectedBuilding && !selectedBuilding.has_indoor_plans
                                ? selectedBuilding.id
                                : null
                            : selectedFloor?.building_id ?? null;
                        if (!targetBuildingId) {
                            notifyError(new Error('Select an outdoor landmark building or indoor floor to save a polygon.'));
                            return;
                        }
                        const aliases = form.aliasesText
                            .split(',')
                            .map((s) => s.trim())
                            .filter(Boolean);
                        await runAction(async () => {
                            const room = await mapApi.createRoom(activeVersionId, {
                                building_id: targetBuildingId,
                                floor_id: overviewMode ? null : selectedFloor!.id,
                                primary_node_id: form.primaryNodeId ? Number(form.primaryNodeId) : null,
                                name: form.name.trim(),
                                room_number: form.roomNumber.trim() || null,
                                category: form.category.trim(),
                                aliases_json: aliases.length > 0 ? aliases : null,
                                area_sqm: form.areaSqm ? Number(form.areaSqm) : null,
                                staff_only: form.staffOnly,
                                is_searchable: true,
                                hotspot_polygon_json: draftPolygon,
                                source_reference: form.sourceReference.trim(),
                            });
                            setDraftPolygon([]);
                            setSelectedEntity({ type: 'room', id: room.id });
                            setToolMode('select');
                            return `Saved draft room "${room.name}" with ${draftPolygon.length}-vertex polygon.`;
                        });
                    }}
                    onUpdateNode={async (nodeId, payload) => {
                        await runAction(async () => {
                            await mapApi.updateNode(nodeId, payload);
                            return `Updated Node #${nodeId}.`;
                        });
                    }}
                    onDeleteNode={async (nodeId) => {
                        await runAction(async () => {
                            await mapApi.deleteNode(nodeId);
                            setSelectedEntity(null);
                            return `Deleted Node #${nodeId}.`;
                        });
                    }}
                    onUpdateEdge={async (edgeId, payload) => {
                        await runAction(async () => {
                            await mapApi.updateEdge(edgeId, payload);
                            return `Updated Edge #${edgeId}.`;
                        });
                    }}
                    onDeleteEdge={async (edgeId) => {
                        await runAction(async () => {
                            await mapApi.deleteEdge(edgeId);
                            setSelectedEntity(null);
                            return `Deleted Edge #${edgeId}.`;
                        });
                    }}
                    onToggleHighlightEdge={(edgeId) => {
                        setHighlightedEdgeIds((prev) =>
                            prev.includes(edgeId) ? prev.filter((id) => id !== edgeId) : [...prev, edgeId],
                        );
                    }}
                    onUpdateRoom={async (roomId, payload) => {
                        await runAction(async () => {
                            await mapApi.updateRoom(roomId, payload);
                            return `Updated Room #${roomId}.`;
                        });
                    }}
                    onDeleteRoom={async (roomId) => {
                        await runAction(async () => {
                            await mapApi.deleteRoom(roomId);
                            setSelectedEntity(null);
                            return `Deleted Room #${roomId}.`;
                        });
                    }}
                    onVerifyEntity={handleVerify}
                    onCancelPendingEdge={() => setPendingEdgeFromNodeId(null)}
                />
            </div>

            {/* Bottom Connectors, Kiosks & D-2 Unverified Queue Dock */}
            <ConnectorsAndVerificationPanel
                isDraftEditable={Boolean(isDraftEditable)}
                canPublish={canPublish}
                busy={busy}
                versions={versions}
                activeVersionId={activeVersionId}
                requestedTab={requestedDockTab}
                selectedBuildingId={selectedBuildingId}
                selectedFloorId={selectedFloorId}
                buildings={buildings}
                floors={floors}
                rooms={mapState?.rooms ?? []}
                allNodes={mapState?.nav_nodes ?? []}
                connectors={mapState?.floor_connectors ?? []}
                kiosks={mapState?.kiosks ?? []}
                readiness={mapState?.readiness ?? null}
                validation={mapState?.validation ?? null}
                onCreateConnector={async (payload) => {
                    if (!activeVersionId) return;
                    await runAction(async () => {
                        const conn = await mapApi.createConnector(activeVersionId, payload);
                        return `Created vertical connector "${conn.name}".`;
                    });
                }}
                onDeleteConnector={async (cId) => {
                    await runAction(async () => {
                        await mapApi.deleteConnector(cId);
                        return 'Deleted floor connector.';
                    });
                }}
                onAddConnectorStop={async (cId, payload) => {
                    await runAction(async () => {
                        await mapApi.addConnectorStop(cId, payload);
                        return 'Linked floor stop to connector.';
                    });
                }}
                onRemoveConnectorStop={async (stopId) => {
                    await runAction(async () => {
                        await mapApi.removeConnectorStop(stopId);
                        return 'Removed connector stop.';
                    });
                }}
                onCreateKiosk={async (payload) => {
                    if (!activeVersionId) return;
                    await runAction(async () => {
                        const k = await mapApi.createKiosk(activeVersionId, payload);
                        return `Assigned kiosk ${k.code} to Node #${k.assigned_node_id}.`;
                    });
                }}
                onDeleteKiosk={async (kId) => {
                    await runAction(async () => {
                        await mapApi.deleteKiosk(kId);
                        return 'Deleted kiosk.';
                    });
                }}
                onVerifyItem={(type, id, nextVerified, src) => handleVerify(type, id, nextVerified, src)}
                onRefreshValidation={async () => {
                    if (!activeVersionId) return;
                    await runAction(async () => {
                        const val = await mapApi.getValidation(activeVersionId);
                        return `Validation refreshed: ${val.critical_count} critical, ${val.warning_count} warnings.`;
                    });
                }}
                onTestRoute={async (originId, destRoomIds) => {
                    if (!activeVersionId) {
                        throw new Error('Select a map version first.');
                    }
                    return mapApi.validateRoute(activeVersionId, {
                        origin_node_id: originId,
                        destination_room_ids: destRoomIds,
                    });
                }}
                onFocusFinding={(finding) => {
                    if (finding.building_id !== null) {
                        setSelectedBuildingId(finding.building_id);
                    }
                    if (finding.floor_id !== null) {
                        setOverviewMode(false);
                        setSelectedFloorId(finding.floor_id);
                    } else if (finding.entity_type === 'nav_node' || finding.entity_type === 'room') {
                        setOverviewMode(true);
                        setSelectedFloorId(null);
                    }
                    if (finding.entity_id !== null) {
                        if (finding.entity_type === 'nav_node') {
                            setSelectedEntity({ type: 'nav_node', id: finding.entity_id });
                        } else if (finding.entity_type === 'nav_edge') {
                            setSelectedEntity({ type: 'nav_edge', id: finding.entity_id });
                        } else if (finding.entity_type === 'room') {
                            setSelectedEntity({ type: 'room', id: finding.entity_id });
                        } else if (finding.entity_type === 'kiosk') {
                            setSelectedEntity({ type: 'kiosk', id: finding.entity_id });
                        }
                    }
                }}
                onHighlightEdges={(edgeIds) => {
                    setHighlightedEdgeIds(edgeIds);
                    notifySuccess(`Highlighted ${edgeIds.length} route edge(s) across the map.`);
                }}
                onSelectVersion={handleSelectAndLoadVersion}
                onCloneVersionById={handleCloneTargetVersion}
                onRollbackVersion={handleRollbackTargetVersion}
            />
        </div>
    );
};
