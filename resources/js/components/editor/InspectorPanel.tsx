import React, { useEffect, useState } from 'react';
import {
    EDGE_TYPE_OPTIONS,
    NODE_TYPE_OPTIONS,
    toNumber,
    type CalibrationPoint,
    type EdgeType,
    type EditorToolMode,
    type FloorRecord,
    type KioskRecord,
    type NavEdgeRecord,
    type NavNodeRecord,
    type NodeType,
    type RoomRecord,
    type SelectedEntity,
    type VerifiableEntityType,
} from '../../types/campusMap';

export interface NodeToolDefaults {
    nodeType: NodeType;
    label: string;
    sourceReference: string;
}

export interface EdgeToolDefaults {
    edgeType: EdgeType;
    isAccessible: boolean;
    oneWay: boolean;
    instructionText: string;
    manualDistance: string;
    sourceReference: string;
}

export interface RoomPolygonDraftForm {
    name: string;
    roomNumber: string;
    category: string;
    aliasesText: string;
    areaSqm: string;
    staffOnly: boolean;
    primaryNodeId: string;
    sourceReference: string;
}

interface InspectorPanelProps {
    isDraftEditable: boolean;
    overviewMode?: boolean;
    busy: boolean;
    toolMode: EditorToolMode;
    floor: FloorRecord | null;
    floorNodes: NavNodeRecord[];
    floorEdges: NavEdgeRecord[];
    bridgeEdges?: NavEdgeRecord[];
    allNodes?: NavNodeRecord[];
    floorRooms: RoomRecord[];
    floorKiosks: KioskRecord[];
    selectedEntity: SelectedEntity;
    onSelectEdge?: (edgeId: number) => void;
    calibPointA: CalibrationPoint | null;
    calibPointB: CalibrationPoint | null;
    draftPolygon: [number, number][];
    pendingEdgeFromNodeId: number | null;
    highlightedEdgeIds: number[];
    nodeToolDefaults: NodeToolDefaults;
    edgeToolDefaults: EdgeToolDefaults;
    onChangeNodeToolDefaults: (next: NodeToolDefaults) => void;
    onChangeEdgeToolDefaults: (next: EdgeToolDefaults) => void;
    onSaveCalibration: (payload: {
        point_a: CalibrationPoint;
        point_b: CalibrationPoint;
        reference_meters: number;
        is_not_to_scale: boolean;
        scale_verified: boolean;
        scale_note: string;
        reestimate_unverified_edges: boolean;
    }) => Promise<void>;
    onClearCalibrationPoints: () => void;
    onUndoPolygonPoint: () => void;
    onClearPolygon: () => void;
    onCreateRoomFromPolygon: (form: RoomPolygonDraftForm) => Promise<void>;
    onUpdateNode: (
        nodeId: number,
        payload: { node_type: NodeType; label: string | null; x: number; y: number; source_reference: string },
    ) => Promise<void>;
    onDeleteNode: (nodeId: number) => Promise<void>;
    onUpdateEdge: (
        edgeId: number,
        payload: {
            edge_type: EdgeType;
            distance: number;
            distance_is_verified: boolean;
            is_accessible: boolean;
            is_verified_accessible: boolean;
            one_way: boolean;
            is_closed: boolean;
            instruction_text: string;
            reverse_instruction_text: string | null;
            source_reference: string;
        },
    ) => Promise<void>;
    onDeleteEdge: (edgeId: number) => Promise<void>;
    onToggleHighlightEdge: (edgeId: number) => void;
    onUpdateRoom: (
        roomId: number,
        payload: {
            name: string;
            room_number: string | null;
            category: string;
            aliases_json: string[] | null;
            area_sqm: number | null;
            primary_node_id: number | null;
            staff_only: boolean;
            is_searchable: boolean;
            source_reference: string;
        },
    ) => Promise<void>;
    onDeleteRoom: (roomId: number) => Promise<void>;
    onVerifyEntity: (
        entityType: VerifiableEntityType,
        entityId: number,
        nextVerified: boolean,
        sourceReference?: string,
        isVerifiedAccessible?: boolean,
    ) => Promise<void>;
    onCancelPendingEdge: () => void;
}

export const InspectorPanel: React.FC<InspectorPanelProps> = ({
    isDraftEditable,
    overviewMode = false,
    busy,
    toolMode,
    floor,
    floorNodes,
    floorEdges,
    bridgeEdges = [],
    allNodes = [],
    floorRooms,
    floorKiosks,
    selectedEntity,
    onSelectEdge,
    calibPointA,
    calibPointB,
    draftPolygon,
    pendingEdgeFromNodeId,
    highlightedEdgeIds,
    nodeToolDefaults,
    edgeToolDefaults,
    onChangeNodeToolDefaults,
    onChangeEdgeToolDefaults,
    onSaveCalibration,
    onClearCalibrationPoints,
    onUndoPolygonPoint,
    onClearPolygon,
    onCreateRoomFromPolygon,
    onUpdateNode,
    onDeleteNode,
    onUpdateEdge,
    onDeleteEdge,
    onToggleHighlightEdge,
    onUpdateRoom,
    onDeleteRoom,
    onVerifyEntity,
    onCancelPendingEdge,
}) => {
    // Calibration form state
    const [refMeters, setRefMeters] = useState('10');
    const [calibNotToScale, setCalibNotToScale] = useState<boolean>(floor?.is_not_to_scale ?? true);
    const [calibVerified, setCalibVerified] = useState<boolean>(false);
    const [calibNote, setCalibNote] = useState<string>(floor?.scale_note ?? 'NOT TO SCALE (ESTIMATED)');
    const [reestimateEdges, setReestimateEdges] = useState<boolean>(true);

    // Polygon room form state
    const [polyRoom, setPolyRoom] = useState<RoomPolygonDraftForm>({
        name: '',
        roomNumber: '',
        category: 'classroom',
        aliasesText: '',
        areaSqm: '',
        staffOnly: false,
        primaryNodeId: '',
        sourceReference: '[ADMIN ENTRY]',
    });

    // Selected Entity Edit States
    const selectedNode =
        selectedEntity?.type === 'nav_node'
            ? floorNodes.find((n) => n.id === selectedEntity.id) ?? null
            : null;
    const selectedEdge =
        selectedEntity?.type === 'nav_edge'
            ? floorEdges.find((e) => e.id === selectedEntity.id) ??
              bridgeEdges.find((e) => e.id === selectedEntity.id) ??
              null
            : null;
    const selectedRoom =
        selectedEntity?.type === 'room'
            ? floorRooms.find((r) => r.id === selectedEntity.id) ?? null
            : null;
    const selectedKiosk =
        selectedEntity?.type === 'kiosk'
            ? floorKiosks.find((k) => k.id === selectedEntity.id) ?? null
            : null;

    const [nodeEdit, setNodeEdit] = useState({
        node_type: 'hallway' as NodeType,
        label: '',
        x: '0',
        y: '0',
        source_reference: '',
    });

    const [edgeEdit, setEdgeEdit] = useState({
        edge_type: 'hallway' as EdgeType,
        distance: '0',
        distance_is_verified: false,
        is_accessible: false,
        is_verified_accessible: false,
        one_way: false,
        is_closed: false,
        instruction_text: '',
        reverse_instruction_text: '',
        source_reference: '',
    });

    const [roomEdit, setRoomEdit] = useState({
        name: '',
        room_number: '',
        category: 'classroom',
        aliasesText: '',
        area_sqm: '',
        primary_node_id: '',
        staff_only: false,
        is_searchable: true,
        source_reference: '',
    });

    useEffect(() => {
        if (floor) {
            setCalibNotToScale(floor.is_not_to_scale);
            setCalibVerified(floor.is_not_to_scale ? false : floor.scale_verified);
            setCalibNote(floor.scale_note ?? (floor.is_not_to_scale ? 'NOT TO SCALE (ESTIMATED)' : 'Calibrated'));
            if (floor.calibration_json?.reference_meters) {
                setRefMeters(String(floor.calibration_json.reference_meters));
            }
        }
    }, [floor?.id, floor?.is_not_to_scale, floor?.scale_verified, floor?.scale_note]);

    useEffect(() => {
        if (selectedNode) {
            setNodeEdit({
                node_type: selectedNode.node_type,
                label: selectedNode.label ?? '',
                x: String(toNumber(selectedNode.x)),
                y: String(toNumber(selectedNode.y)),
                source_reference: selectedNode.source_reference,
            });
        }
    }, [selectedNode]);

    useEffect(() => {
        if (selectedEdge) {
            setEdgeEdit({
                edge_type: selectedEdge.edge_type,
                distance: String(toNumber(selectedEdge.distance)),
                distance_is_verified: selectedEdge.distance_is_verified,
                is_accessible: selectedEdge.is_accessible,
                is_verified_accessible: selectedEdge.is_verified_accessible,
                one_way: selectedEdge.one_way,
                is_closed: selectedEdge.is_closed,
                instruction_text: selectedEdge.instruction_text,
                reverse_instruction_text: selectedEdge.reverse_instruction_text ?? '',
                source_reference: selectedEdge.source_reference,
            });
        }
    }, [selectedEdge]);

    useEffect(() => {
        if (selectedRoom) {
            setRoomEdit({
                name: selectedRoom.name,
                room_number: selectedRoom.room_number ?? '',
                category: selectedRoom.category,
                aliasesText: (selectedRoom.aliases_json ?? []).join(', '),
                area_sqm: selectedRoom.area_sqm !== null ? String(toNumber(selectedRoom.area_sqm)) : '',
                primary_node_id: selectedRoom.primary_node_id ? String(selectedRoom.primary_node_id) : '',
                staff_only: selectedRoom.staff_only,
                is_searchable: selectedRoom.is_searchable,
                source_reference: selectedRoom.source_reference,
            });
        }
    }, [selectedRoom]);

    const calibPixelDist =
        calibPointA && calibPointB
            ? Math.hypot(calibPointB.x - calibPointA.x, calibPointB.y - calibPointA.y)
            : null;

    return (
        <aside className="flex h-full flex-col gap-3.5 overflow-y-auto rounded-2xl border border-slate-200 bg-white p-3.5 shadow-sm">
            {/* Active Tool Inspector */}
            {toolMode === 'calibrate' && (
                <section className="space-y-2.5 rounded-xl border border-amber-200 bg-amber-50/70 p-3 text-xs">
                    <h2 className="font-bold text-amber-950">Two-Point Scale Calibration</h2>
                    <p className="text-[11px] text-amber-900">
                        Click Point A and Point B on the floor plan, enter the known distance in meters, and save.
                    </p>
                    <div className="grid grid-cols-2 gap-1.5 font-mono text-[11px] text-slate-800">
                        <div className="rounded-lg bg-white p-1.5">
                            A: {calibPointA ? `${calibPointA.x.toFixed(1)}, ${calibPointA.y.toFixed(1)}` : 'Click canvas'}
                        </div>
                        <div className="rounded-lg bg-white p-1.5">
                            B: {calibPointB ? `${calibPointB.x.toFixed(1)}, ${calibPointB.y.toFixed(1)}` : 'Click canvas'}
                        </div>
                    </div>
                    {calibPixelDist !== null && (
                        <div className="text-[11px] font-medium text-slate-700">
                            Pixel span: <span className="font-mono">{calibPixelDist.toFixed(2)} px</span>
                            {Number(refMeters) > 0 && calibPixelDist > 0 && (
                                <span className="ml-2 font-mono text-brand-700">
                                    ({(Number(refMeters) / calibPixelDist).toFixed(5)} m/px)
                                </span>
                            )}
                        </div>
                    )}
                    <label className="block space-y-1">
                        <span className="font-medium text-slate-700">Reference Distance (meters)</span>
                        <input
                            type="number"
                            step="0.01"
                            min="0.01"
                            value={refMeters}
                            onChange={(e) => setRefMeters(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                        />
                    </label>
                    <label className="flex items-center gap-1.5 text-[11px] font-medium text-slate-800">
                        <input
                            type="checkbox"
                            checked={calibNotToScale}
                            onChange={(e) => {
                                const checked = e.target.checked;
                                setCalibNotToScale(checked);
                                if (checked) {
                                    setCalibVerified(false);
                                    setCalibNote('NOT TO SCALE (ESTIMATED)');
                                }
                            }}
                        />
                        Drawing is NOT TO SCALE (keep distances ESTIMATED)
                    </label>
                    <label className="flex items-center gap-1.5 text-[11px] text-slate-700">
                        <input
                            type="checkbox"
                            disabled={calibNotToScale}
                            checked={!calibNotToScale && calibVerified}
                            onChange={(e) => setCalibVerified(e.target.checked)}
                        />
                        Mark scale_verified (only when true-to-scale)
                    </label>
                    <label className="flex items-center gap-1.5 text-[11px] text-slate-700">
                        <input
                            type="checkbox"
                            checked={reestimateEdges}
                            onChange={(e) => setReestimateEdges(e.target.checked)}
                        />
                        Re-estimate unverified edge distances on this floor
                    </label>
                    <input
                        type="text"
                        placeholder="Scale note"
                        value={calibNote}
                        onChange={(e) => setCalibNote(e.target.value)}
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    />
                    <div className="flex gap-1.5">
                        <button
                            type="button"
                            onClick={onClearCalibrationPoints}
                            className="rounded-lg border border-slate-300 bg-white px-2.5 py-1 font-medium text-slate-700 hover:bg-slate-50"
                        >
                            Reset Pins
                        </button>
                        <button
                            type="button"
                            disabled={!isDraftEditable || overviewMode || busy || !calibPointA || !calibPointB || Number(refMeters) <= 0}
                            onClick={() => {
                                if (!calibPointA || !calibPointB) return;
                                void onSaveCalibration({
                                    point_a: calibPointA,
                                    point_b: calibPointB,
                                    reference_meters: Number(refMeters),
                                    is_not_to_scale: calibNotToScale,
                                    scale_verified: calibNotToScale ? false : calibVerified,
                                    scale_note: calibNote,
                                    reestimate_unverified_edges: reestimateEdges,
                                });
                            }}
                            className="flex-1 rounded-lg bg-amber-600 py-1.5 font-semibold text-white hover:bg-amber-700 disabled:opacity-50"
                        >
                            Save Calibration
                        </button>
                    </div>
                </section>
            )}

            {toolMode === 'add_node' && (
                <section className="space-y-2 rounded-xl border border-brand-200 bg-brand-50/70 p-3 text-xs">
                    <h2 className="font-bold text-brand-900">Place Node Tool</h2>
                    <p className="text-[11px] text-brand-800">
                        Click anywhere on the floor drawing to place a node. All new nodes start as{' '}
                        <strong>DRAFT / UNVERIFIED</strong>.
                    </p>
                    <select
                        value={nodeToolDefaults.nodeType}
                        onChange={(e) =>
                            onChangeNodeToolDefaults({
                                ...nodeToolDefaults,
                                nodeType: e.target.value as NodeType,
                            })
                        }
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    >
                        {NODE_TYPE_OPTIONS.map((opt) => (
                            <option key={opt.value} value={opt.value}>
                                {opt.label}
                            </option>
                        ))}
                    </select>
                    <input
                        type="text"
                        placeholder="Optional default label (e.g. Hallway Junction)"
                        value={nodeToolDefaults.label}
                        onChange={(e) =>
                            onChangeNodeToolDefaults({
                                ...nodeToolDefaults,
                                label: e.target.value,
                            })
                        }
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    />
                    <input
                        type="text"
                        placeholder="Source reference"
                        value={nodeToolDefaults.sourceReference}
                        onChange={(e) =>
                            onChangeNodeToolDefaults({
                                ...nodeToolDefaults,
                                sourceReference: e.target.value,
                            })
                        }
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    />
                </section>
            )}

            {toolMode === 'connect_edge' && (
                <section className="space-y-2 rounded-xl border border-brand-200 bg-brand-50/70 p-3 text-xs">
                    <h2 className="font-bold text-brand-900">Connect Nodes Tool</h2>
                    <p className="text-[11px] text-brand-800">
                        {pendingEdgeFromNodeId
                            ? `From Node #${pendingEdgeFromNodeId} → Now click target Node on the canvas.`
                            : 'Click the starting node on the floor plan, then click the destination node.'}
                    </p>
                    {pendingEdgeFromNodeId && (
                        <button
                            type="button"
                            onClick={onCancelPendingEdge}
                            className="rounded-lg border border-brand-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-brand-800 hover:bg-brand-50"
                        >
                            Cancel Source Node
                        </button>
                    )}
                    <select
                        value={edgeToolDefaults.edgeType}
                        onChange={(e) =>
                            onChangeEdgeToolDefaults({
                                ...edgeToolDefaults,
                                edgeType: e.target.value as EdgeType,
                            })
                        }
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    >
                        {EDGE_TYPE_OPTIONS.map((opt) => (
                            <option key={opt.value} value={opt.value}>
                                {opt.label}
                            </option>
                        ))}
                    </select>
                    <input
                        type="text"
                        placeholder="Instruction text (e.g. Walk along main corridor)"
                        value={edgeToolDefaults.instructionText}
                        onChange={(e) =>
                            onChangeEdgeToolDefaults({
                                ...edgeToolDefaults,
                                instructionText: e.target.value,
                            })
                        }
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    />
                    <input
                        type="number"
                        step="0.01"
                        min="0"
                        placeholder="Optional manual distance (m); blank = ESTIMATE"
                        value={edgeToolDefaults.manualDistance}
                        onChange={(e) =>
                            onChangeEdgeToolDefaults({
                                ...edgeToolDefaults,
                                manualDistance: e.target.value,
                            })
                        }
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    />
                    <div className="flex gap-3 text-[11px]">
                        <label className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={edgeToolDefaults.isAccessible}
                                onChange={(e) =>
                                    onChangeEdgeToolDefaults({
                                        ...edgeToolDefaults,
                                        isAccessible: e.target.checked,
                                    })
                                }
                            />
                            Wheelchair Accessible
                        </label>
                        <label className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={edgeToolDefaults.oneWay}
                                onChange={(e) =>
                                    onChangeEdgeToolDefaults({
                                        ...edgeToolDefaults,
                                        oneWay: e.target.checked,
                                    })
                                }
                            />
                            One-way
                        </label>
                    </div>
                    <input
                        type="text"
                        placeholder="Source reference"
                        value={edgeToolDefaults.sourceReference}
                        onChange={(e) =>
                            onChangeEdgeToolDefaults({
                                ...edgeToolDefaults,
                                sourceReference: e.target.value,
                            })
                        }
                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                    />
                </section>
            )}

            {toolMode === 'draw_polygon' && (
                <section className="space-y-2 rounded-xl border border-brand-200 bg-brand-50/70 p-3 text-xs">
                    <h2 className="font-bold text-brand-900">Draw Room Polygon Hotspot</h2>
                    <p className="text-[11px] text-brand-800">
                        Click vertices around a room on the drawing ({draftPolygon.length} placed; need 3+ vertices).
                        Click near the first vertex or click Save below to finish.
                    </p>
                    <div className="flex gap-1.5">
                        <button
                            type="button"
                            disabled={draftPolygon.length === 0}
                            onClick={onUndoPolygonPoint}
                            className="rounded-lg border border-brand-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-brand-800 hover:bg-brand-50 disabled:opacity-50"
                        >
                            Undo Point
                        </button>
                        <button
                            type="button"
                            disabled={draftPolygon.length === 0}
                            onClick={onClearPolygon}
                            className="rounded-lg border border-brand-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-brand-800 hover:bg-brand-50 disabled:opacity-50"
                        >
                            Clear
                        </button>
                    </div>

                    <form
                        onSubmit={async (e) => {
                            e.preventDefault();
                            if (draftPolygon.length < 3 || !polyRoom.name.trim()) return;
                            await onCreateRoomFromPolygon(polyRoom);
                            setPolyRoom((prev) => ({
                                ...prev,
                                name: '',
                                roomNumber: '',
                                aliasesText: '',
                                areaSqm: '',
                            }));
                        }}
                        className="space-y-1.5 border-t border-brand-200 pt-2"
                    >
                        <input
                            type="text"
                            required
                            placeholder="Room Name (exact label)"
                            value={polyRoom.name}
                            onChange={(e) => setPolyRoom({ ...polyRoom, name: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <div className="grid grid-cols-2 gap-1.5">
                            <input
                                type="text"
                                placeholder="Room # (optional)"
                                value={polyRoom.roomNumber}
                                onChange={(e) => setPolyRoom({ ...polyRoom, roomNumber: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            />
                            <input
                                type="text"
                                required
                                placeholder="Category"
                                value={polyRoom.category}
                                onChange={(e) => setPolyRoom({ ...polyRoom, category: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            />
                        </div>
                        <input
                            type="text"
                            placeholder="Aliases (comma separated)"
                            value={polyRoom.aliasesText}
                            onChange={(e) => setPolyRoom({ ...polyRoom, aliasesText: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <div className="grid grid-cols-2 gap-1.5">
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                placeholder="Area sqm"
                                value={polyRoom.areaSqm}
                                onChange={(e) => setPolyRoom({ ...polyRoom, areaSqm: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            />
                            <select
                                value={polyRoom.primaryNodeId}
                                onChange={(e) => setPolyRoom({ ...polyRoom, primaryNodeId: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            >
                                <option value="">Entry node...</option>
                                {floorNodes.map((n) => (
                                    <option key={n.id} value={n.id}>
                                        #{n.id} {n.label || n.node_type}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <label className="flex items-center gap-1.5 text-[11px]">
                            <input
                                type="checkbox"
                                checked={polyRoom.staffOnly}
                                onChange={(e) => setPolyRoom({ ...polyRoom, staffOnly: e.target.checked })}
                            />
                            Staff-Only (mark restricted boundary)
                        </label>
                        <input
                            type="text"
                            required
                            placeholder="Source reference"
                            value={polyRoom.sourceReference}
                            onChange={(e) => setPolyRoom({ ...polyRoom, sourceReference: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <button
                            type="submit"
                            disabled={!isDraftEditable || busy || draftPolygon.length < 3 || !polyRoom.name.trim()}
                            className="w-full rounded-lg bg-brand-700 py-1.5 font-semibold text-white transition hover:bg-brand-800 disabled:opacity-50"
                        >
                            Close Polygon &amp; Save Room
                        </button>
                    </form>
                </section>
            )}

            {/* Selected Entity Inspector */}
            <section className="space-y-2 text-xs">
                <h2 className="text-xs font-bold uppercase tracking-wider text-brand-800">
                    Selected Item Inspector
                </h2>

                {!selectedNode && !selectedEdge && !selectedRoom && !selectedKiosk && (
                    <div className="rounded-xl border border-dashed border-slate-300 bg-slate-50/50 p-3 text-[11px] text-slate-500">
                        Use the <strong>Select / Drag</strong> tool to click a room polygon, node, edge, or kiosk on
                        the floor plan, or drag a node to reposition it.
                    </div>
                )}

                {selectedNode && (
                    <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                        <div className="flex items-center justify-between">
                            <span className="font-bold text-slate-900">Node #{selectedNode.id}</span>
                            <span
                                className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                    selectedNode.is_verified
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-amber-100 text-amber-900'
                                }`}
                            >
                                {selectedNode.is_verified ? 'VERIFIED' : 'DRAFT / UNVERIFIED'}
                            </span>
                        </div>
                        <select
                            value={nodeEdit.node_type}
                            onChange={(e) => setNodeEdit({ ...nodeEdit, node_type: e.target.value as NodeType })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        >
                            {NODE_TYPE_OPTIONS.map((o) => (
                                <option key={o.value} value={o.value}>
                                    {o.label}
                                </option>
                            ))}
                        </select>
                        <input
                            type="text"
                            placeholder="Label"
                            value={nodeEdit.label}
                            onChange={(e) => setNodeEdit({ ...nodeEdit, label: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <div className="grid grid-cols-2 gap-1.5">
                            <input
                                type="number"
                                step="0.1"
                                value={nodeEdit.x}
                                onChange={(e) => setNodeEdit({ ...nodeEdit, x: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 font-mono focus:border-brand-700 focus:outline-none"
                            />
                            <input
                                type="number"
                                step="0.1"
                                value={nodeEdit.y}
                                onChange={(e) => setNodeEdit({ ...nodeEdit, y: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 font-mono focus:border-brand-700 focus:outline-none"
                            />
                        </div>
                        <input
                            type="text"
                            placeholder="Source reference"
                            value={nodeEdit.source_reference}
                            onChange={(e) => setNodeEdit({ ...nodeEdit, source_reference: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        {isDraftEditable && (
                            <div className="grid grid-cols-2 gap-1.5 pt-1">
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        onUpdateNode(selectedNode.id, {
                                            node_type: nodeEdit.node_type,
                                            label: nodeEdit.label.trim() || null,
                                            x: Number(nodeEdit.x),
                                            y: Number(nodeEdit.y),
                                            source_reference: nodeEdit.source_reference.trim(),
                                        })
                                    }
                                    className="rounded-lg bg-brand-700 py-1.5 font-semibold text-white transition hover:bg-brand-800"
                                >
                                    Save Node
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        onVerifyEntity(
                                            'nav_node',
                                            selectedNode.id,
                                            !selectedNode.is_verified,
                                            nodeEdit.source_reference,
                                        )
                                    }
                                    className={`rounded-lg py-1.5 font-semibold ${
                                        selectedNode.is_verified
                                            ? 'bg-amber-100 text-amber-900'
                                            : 'bg-emerald-600 text-white hover:bg-emerald-700'
                                    }`}
                                >
                                    {selectedNode.is_verified ? 'Revert Draft' : 'Confirm & Verify'}
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => onDeleteNode(selectedNode.id)}
                                    className="col-span-2 rounded-lg border border-rose-300 bg-white py-1 font-medium text-rose-700 hover:bg-rose-50"
                                >
                                    Delete Node
                                </button>
                            </div>
                        )}
                    </div>
                )}

                {selectedEdge && (
                    <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                        <div className="flex items-center justify-between">
                            <span className="font-bold text-slate-900">
                                Edge #{selectedEdge.id} (#{selectedEdge.from_node_id} → #{selectedEdge.to_node_id})
                            </span>
                            <span
                                className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                    selectedEdge.is_verified
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-amber-100 text-amber-900'
                                }`}
                            >
                                {selectedEdge.is_verified ? 'VERIFIED' : 'DRAFT'}
                            </span>
                        </div>
                        <button
                            type="button"
                            onClick={() => onToggleHighlightEdge(selectedEdge.id)}
                            className={`w-full rounded-lg border py-1.5 text-[11px] font-semibold transition ${
                                highlightedEdgeIds.includes(selectedEdge.id)
                                    ? 'border-brand-600 bg-brand-50 text-brand-900'
                                    : 'border-slate-300 bg-white text-slate-700 hover:border-brand-300'
                            }`}
                        >
                            {highlightedEdgeIds.includes(selectedEdge.id)
                                ? 'Clear Route Segment Highlight'
                                : 'Highlight as Route Segment Preview'}
                        </button>
                        <select
                            value={edgeEdit.edge_type}
                            onChange={(e) => setEdgeEdit({ ...edgeEdit, edge_type: e.target.value as EdgeType })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        >
                            {EDGE_TYPE_OPTIONS.map((o) => (
                                <option key={o.value} value={o.value}>
                                    {o.label}
                                </option>
                            ))}
                        </select>
                        <div className="grid grid-cols-2 gap-1.5">
                            <label className="space-y-0.5">
                                <span className="text-[10px] text-slate-600">Distance (m)</span>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={edgeEdit.distance}
                                    onChange={(e) => setEdgeEdit({ ...edgeEdit, distance: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 font-mono focus:border-brand-700 focus:outline-none"
                                />
                            </label>
                            <label className="flex items-end gap-1 pb-1.5 text-[11px]">
                                <input
                                    type="checkbox"
                                    checked={edgeEdit.distance_is_verified}
                                    onChange={(e) =>
                                        setEdgeEdit({ ...edgeEdit, distance_is_verified: e.target.checked })
                                    }
                                />
                                Verified Measured
                            </label>
                        </div>
                        <div className="grid grid-cols-2 gap-1.5 text-[11px]">
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    checked={edgeEdit.is_accessible}
                                    onChange={(e) => setEdgeEdit({ ...edgeEdit, is_accessible: e.target.checked })}
                                />
                                Accessible
                            </label>
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    checked={edgeEdit.is_verified_accessible}
                                    onChange={(e) =>
                                        setEdgeEdit({ ...edgeEdit, is_verified_accessible: e.target.checked })
                                    }
                                />
                                Verified Access
                            </label>
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    checked={edgeEdit.one_way}
                                    onChange={(e) => setEdgeEdit({ ...edgeEdit, one_way: e.target.checked })}
                                />
                                One-Way
                            </label>
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    checked={edgeEdit.is_closed}
                                    onChange={(e) => setEdgeEdit({ ...edgeEdit, is_closed: e.target.checked })}
                                />
                                Closed / Blocked
                            </label>
                        </div>
                        <input
                            type="text"
                            placeholder="Forward instruction"
                            value={edgeEdit.instruction_text}
                            onChange={(e) => setEdgeEdit({ ...edgeEdit, instruction_text: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <input
                            type="text"
                            placeholder="Reverse instruction (optional)"
                            value={edgeEdit.reverse_instruction_text}
                            onChange={(e) => setEdgeEdit({ ...edgeEdit, reverse_instruction_text: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <input
                            type="text"
                            placeholder="Source reference"
                            value={edgeEdit.source_reference}
                            onChange={(e) => setEdgeEdit({ ...edgeEdit, source_reference: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        {isDraftEditable && (
                            <div className="grid grid-cols-2 gap-1.5 pt-1">
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        onUpdateEdge(selectedEdge.id, {
                                            edge_type: edgeEdit.edge_type,
                                            distance: Number(edgeEdit.distance),
                                            distance_is_verified: edgeEdit.distance_is_verified,
                                            is_accessible: edgeEdit.is_accessible,
                                            is_verified_accessible: edgeEdit.is_verified_accessible,
                                            one_way: edgeEdit.one_way,
                                            is_closed: edgeEdit.is_closed,
                                            instruction_text: edgeEdit.instruction_text.trim(),
                                            reverse_instruction_text: edgeEdit.reverse_instruction_text.trim() || null,
                                            source_reference: edgeEdit.source_reference.trim(),
                                        })
                                    }
                                    className="rounded-lg bg-brand-700 py-1.5 font-semibold text-white transition hover:bg-brand-800"
                                >
                                    Save Edge
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        onVerifyEntity(
                                            'nav_edge',
                                            selectedEdge.id,
                                            !selectedEdge.is_verified,
                                            edgeEdit.source_reference,
                                            edgeEdit.is_verified_accessible,
                                        )
                                    }
                                    className={`rounded-lg py-1.5 font-semibold ${
                                        selectedEdge.is_verified
                                            ? 'bg-amber-100 text-amber-900'
                                            : 'bg-emerald-600 text-white hover:bg-emerald-700'
                                    }`}
                                >
                                    {selectedEdge.is_verified ? 'Revert Draft' : 'Confirm & Verify'}
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => onDeleteEdge(selectedEdge.id)}
                                    className="col-span-2 rounded-lg border border-rose-300 bg-white py-1 font-medium text-rose-700 hover:bg-rose-50"
                                >
                                    Delete Edge
                                </button>
                            </div>
                        )}
                    </div>
                )}

                {selectedRoom && (
                    <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                        <div className="flex items-center justify-between">
                            <span className="font-bold text-slate-900">Room #{selectedRoom.id}</span>
                            <span
                                className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                    selectedRoom.is_verified
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-amber-100 text-amber-900'
                                }`}
                            >
                                {selectedRoom.is_verified ? 'VERIFIED' : 'DRAFT / UNVERIFIED'}
                            </span>
                        </div>
                        <input
                            type="text"
                            value={roomEdit.name}
                            onChange={(e) => setRoomEdit({ ...roomEdit, name: e.target.value })}
                            placeholder="Room name"
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <div className="grid grid-cols-2 gap-1.5">
                            <input
                                type="text"
                                value={roomEdit.room_number}
                                onChange={(e) => setRoomEdit({ ...roomEdit, room_number: e.target.value })}
                                placeholder="Room #"
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            />
                            <input
                                type="text"
                                value={roomEdit.category}
                                onChange={(e) => setRoomEdit({ ...roomEdit, category: e.target.value })}
                                placeholder="Category"
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            />
                        </div>
                        <input
                            type="text"
                            value={roomEdit.aliasesText}
                            onChange={(e) => setRoomEdit({ ...roomEdit, aliasesText: e.target.value })}
                            placeholder="Aliases (comma separated)"
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        <div className="grid grid-cols-2 gap-1.5">
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={roomEdit.area_sqm}
                                onChange={(e) => setRoomEdit({ ...roomEdit, area_sqm: e.target.value })}
                                placeholder="Area sqm"
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            />
                            <select
                                value={roomEdit.primary_node_id}
                                onChange={(e) => setRoomEdit({ ...roomEdit, primary_node_id: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                            >
                                <option value="">No entry node</option>
                                {floorNodes.map((n) => (
                                    <option key={n.id} value={n.id}>
                                        #{n.id} {n.label || n.node_type}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex gap-3 text-[11px]">
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    checked={roomEdit.staff_only}
                                    onChange={(e) => setRoomEdit({ ...roomEdit, staff_only: e.target.checked })}
                                />
                                Staff-Only
                            </label>
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    checked={roomEdit.is_searchable}
                                    onChange={(e) => setRoomEdit({ ...roomEdit, is_searchable: e.target.checked })}
                                />
                                Searchable
                            </label>
                        </div>
                        <input
                            type="text"
                            value={roomEdit.source_reference}
                            onChange={(e) => setRoomEdit({ ...roomEdit, source_reference: e.target.value })}
                            placeholder="Source reference"
                            className="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 focus:border-brand-700 focus:outline-none"
                        />
                        {isDraftEditable && (
                            <div className="grid grid-cols-2 gap-1.5 pt-1">
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => {
                                        const aliases = roomEdit.aliasesText
                                            .split(',')
                                            .map((s) => s.trim())
                                            .filter(Boolean);
                                        void onUpdateRoom(selectedRoom.id, {
                                            name: roomEdit.name.trim(),
                                            room_number: roomEdit.room_number.trim() || null,
                                            category: roomEdit.category.trim(),
                                            aliases_json: aliases.length > 0 ? aliases : null,
                                            area_sqm: roomEdit.area_sqm ? Number(roomEdit.area_sqm) : null,
                                            primary_node_id: roomEdit.primary_node_id
                                                ? Number(roomEdit.primary_node_id)
                                                : null,
                                            staff_only: roomEdit.staff_only,
                                            is_searchable: roomEdit.is_searchable,
                                            source_reference: roomEdit.source_reference.trim(),
                                        });
                                    }}
                                    className="rounded-lg bg-brand-700 py-1.5 font-semibold text-white transition hover:bg-brand-800"
                                >
                                    Save Room
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                        onVerifyEntity(
                                            'room',
                                            selectedRoom.id,
                                            !selectedRoom.is_verified,
                                            roomEdit.source_reference,
                                        )
                                    }
                                    className={`rounded-lg py-1.5 font-semibold ${
                                        selectedRoom.is_verified
                                            ? 'bg-amber-100 text-amber-900'
                                            : 'bg-emerald-600 text-white hover:bg-emerald-700'
                                    }`}
                                >
                                    {selectedRoom.is_verified ? 'Revert Draft' : 'Confirm & Verify'}
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => onDeleteRoom(selectedRoom.id)}
                                    className="col-span-2 rounded-lg border border-rose-300 bg-white py-1 font-medium text-rose-700 hover:bg-rose-50"
                                >
                                    Delete Room
                                </button>
                            </div>
                        )}
                    </div>
                )}

                {selectedKiosk && (
                    <div className="space-y-2 rounded-xl border border-brand-200 bg-brand-50/70 p-3">
                        <div className="flex items-center justify-between">
                            <span className="font-bold text-brand-900">
                                {selectedKiosk.code} — {selectedKiosk.name}
                            </span>
                            <span
                                className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                    selectedKiosk.is_verified
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-amber-100 text-amber-900'
                                }`}
                            >
                                {selectedKiosk.is_verified ? 'VERIFIED' : 'DRAFT'}
                            </span>
                        </div>
                        <div className="text-[11px] text-slate-700">
                            Assigned Node: #{selectedKiosk.assigned_node_id} · Src: {selectedKiosk.source_reference}
                        </div>
                        {isDraftEditable && (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() =>
                                    onVerifyEntity(
                                        'kiosk',
                                        selectedKiosk.id,
                                        !selectedKiosk.is_verified,
                                        selectedKiosk.source_reference,
                                    )
                                }
                                className={`w-full rounded-lg py-1.5 font-semibold ${
                                    selectedKiosk.is_verified
                                        ? 'bg-amber-100 text-amber-900'
                                        : 'bg-emerald-600 text-white hover:bg-emerald-700'
                                }`}
                            >
                                {selectedKiosk.is_verified ? 'Revert Kiosk to Draft' : 'Confirm & Verify Kiosk'}
                            </button>
                        )}
                    </div>
                )}
            </section>

            {/* Cross-Building & Entrance Bridge Links */}
            {bridgeEdges.length > 0 && (
                <section className="space-y-1.5 border-t border-slate-100 pt-3 text-xs">
                    <h2 className="text-xs font-bold uppercase tracking-wider text-brand-800">
                        Cross-Building &amp; Portal Bridges ({bridgeEdges.length})
                    </h2>
                    <div className="max-h-48 space-y-1.5 overflow-y-auto pr-0.5">
                        {bridgeEdges.map((edge) => {
                            const fromNode = allNodes.find((n) => n.id === edge.from_node_id);
                            const toNode = allNodes.find((n) => n.id === edge.to_node_id);
                            const active = selectedEntity?.type === 'nav_edge' && selectedEntity.id === edge.id;
                            return (
                                <button
                                    key={edge.id}
                                    type="button"
                                    onClick={() => onSelectEdge?.(edge.id)}
                                    className={`w-full rounded-xl border px-2.5 py-1.5 text-left text-[11px] transition ${
                                        active
                                            ? 'border-brand-600 bg-brand-50 text-brand-900'
                                            : 'border-slate-200 bg-slate-50 text-slate-800 hover:border-brand-200 hover:bg-brand-50/40'
                                    }`}
                                >
                                    <div className="flex items-center justify-between gap-1 font-semibold">
                                        <span>
                                            #{edge.id} [{edge.edge_type}]
                                        </span>
                                        <span
                                            className={`rounded-full px-1.5 py-0.5 text-[9px] ${
                                                edge.is_verified
                                                    ? 'bg-emerald-100 text-emerald-800'
                                                    : 'bg-amber-100 text-amber-900'
                                            }`}
                                        >
                                            {edge.is_verified ? 'VERIFIED' : 'DRAFT'}
                                        </span>
                                    </div>
                                    <div className="truncate text-[10px] text-slate-600">
                                        {fromNode?.label || `#${edge.from_node_id}`} ↔{' '}
                                        {toNode?.label || `#${edge.to_node_id}`}
                                    </div>
                                </button>
                            );
                        })}
                    </div>
                </section>
            )}
        </aside>
    );
};
