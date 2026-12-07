export type MapVersionStatus = 'draft' | 'published' | 'archived';

export type NodeType =
    | 'room_entry'
    | 'hallway'
    | 'door'
    | 'stairs'
    | 'elevator'
    | 'ramp'
    | 'building_entrance'
    | 'outdoor_walkway'
    | 'kiosk'
    | 'landmark';

export type EdgeType = 'hallway' | 'door' | 'stairs' | 'elevator' | 'ramp' | 'outdoor';

export type ConnectorType = 'stairs' | 'elevator' | 'ramp';

export type VerifiableEntityType =
    | 'building'
    | 'floor'
    | 'room'
    | 'nav_node'
    | 'nav_edge'
    | 'floor_connector'
    | 'floor_connector_stop'
    | 'kiosk';

export interface MapVersionActorSummary {
    id: number;
    name: string;
    email?: string;
}

export interface MapVersionLineageRef {
    id: number;
    version_number: number;
    label: string;
}

export interface MapVersionRecord {
    id: number;
    version_number: number;
    label: string;
    status: MapVersionStatus;
    notes: string | null;
    created_by: number | null;
    published_by: number | null;
    published_at: string | null;
    created_at: string;
    updated_at: string;
    cloned_from_version_id?: number | null;
    rolled_back_from_version_id?: number | null;
    creator?: MapVersionActorSummary | null;
    publisher?: MapVersionActorSummary | null;
    cloned_from?: MapVersionLineageRef | null;
    rolled_back_from?: MapVersionLineageRef | null;
    validation_summary_json?: {
        lineage?: {
            type?: string;
            rolled_back_from_version_id?: number;
            rolled_back_from_version_number?: number;
            replaced_version_id?: number | null;
            replaced_version_number?: number | null;
        };
    } | null;
    buildings_count?: number;
    floors_count?: number;
    rooms_count?: number;
    nav_nodes_count?: number;
    nav_edges_count?: number;
    floor_connectors_count?: number;
    kiosks_count?: number;
}

export interface BuildingRecord {
    id: number;
    map_version_id: number;
    code: string;
    name: string;
    has_indoor_plans: boolean;
    overview_x: number | string | null;
    overview_y: number | string | null;
    source_reference: string;
    is_verified: boolean;
}

export interface CalibrationPoint {
    x: number;
    y: number;
}

export interface FloorCalibrationData {
    point_a?: CalibrationPoint;
    point_b?: CalibrationPoint;
    reference_meters?: number;
    pixel_distance?: number;
}

export interface FloorRecord {
    id: number;
    map_version_id: number;
    building_id: number;
    display_name: string;
    level_order: number;
    image_disk: string | null;
    image_path: string | null;
    image_width_px: number | null;
    image_height_px: number | null;
    public_image_disk?: string | null;
    public_image_path?: string | null;
    public_image_width_px?: number | null;
    public_image_height_px?: number | null;
    public_viewport_transform_json?: {
        scale_x: number;
        scale_y: number;
        offset_x: number;
        offset_y: number;
    } | null;
    scale_meters_per_px: number | string | null;
    is_not_to_scale: boolean;
    scale_verified: boolean;
    scale_note: string | null;
    calibration_json: FloorCalibrationData | null;
    source_reference: string;
    is_verified: boolean;
}

export interface RoomRecord {
    id: number;
    map_version_id: number;
    building_id: number;
    floor_id: number | null;
    primary_node_id: number | null;
    name: string;
    room_number: string | null;
    category: string;
    aliases_json: string[] | null;
    keywords_text: string | null;
    area_sqm: number | string | null;
    staff_only: boolean;
    is_searchable: boolean;
    hotspot_x: number | string | null;
    hotspot_y: number | string | null;
    hotspot_polygon_json: [number, number][] | null;
    source_reference: string;
    is_verified: boolean;
}

export interface NavNodeRecord {
    id: number;
    map_version_id: number;
    building_id: number | null;
    floor_id: number | null;
    is_outdoor: boolean;
    node_type: NodeType;
    label: string | null;
    x: number | string;
    y: number | string;
    source_reference: string;
    is_verified: boolean;
}

export interface NavEdgeRecord {
    id: number;
    map_version_id: number;
    from_node_id: number;
    to_node_id: number;
    edge_type: EdgeType;
    is_accessible: boolean;
    is_verified_accessible: boolean;
    one_way: boolean;
    is_closed: boolean;
    distance: number | string;
    distance_is_verified: boolean;
    instruction_text: string;
    reverse_instruction_text: string | null;
    source_reference: string;
    is_verified: boolean;
}

export interface FloorConnectorStopRecord {
    id: number;
    floor_connector_id: number;
    floor_id: number;
    nav_node_id: number;
    can_go_up: boolean;
    can_go_down: boolean;
    is_verified: boolean;
}

export interface FloorConnectorRecord {
    id: number;
    map_version_id: number;
    building_id: number;
    name: string;
    connector_type: ConnectorType;
    is_accessible: boolean;
    is_verified_accessible: boolean;
    source_reference: string;
    is_verified: boolean;
    stops: FloorConnectorStopRecord[];
}

export interface KioskRecord {
    id: number;
    map_version_id: number;
    building_id: number | null;
    floor_id: number | null;
    assigned_node_id: number;
    code: string;
    name: string;
    is_active: boolean;
    source_reference: string;
    is_verified: boolean;
}

export interface UnverifiedItemSummary {
    entity_type: VerifiableEntityType;
    id: number;
    label: string;
    floor_id: number | null;
    source_reference: string | null;
}

export interface ReadinessCountSummary {
    total: number;
    verified: number;
    unverified: number;
}

export interface ReadinessSummary {
    can_publish: boolean;
    unverified_count: number;
    unverified_items: UnverifiedItemSummary[];
    counts: Record<VerifiableEntityType, ReadinessCountSummary>;
}

export interface ValidationFinding {
    severity: 'critical' | 'warning';
    code: string;
    entity_type: string;
    entity_id: number | null;
    building_id: number | null;
    floor_id: number | null;
    label: string;
    message: string;
}

export interface ValidationReport {
    map_version_id: number;
    version_number: number;
    version_label: string;
    status: MapVersionStatus;
    can_publish: boolean;
    critical_count: number;
    warning_count: number;
    critical_failures: ValidationFinding[];
    warnings: ValidationFinding[];
    readiness: ReadinessSummary;
    connectivity: {
        disconnected_nodes: { id: number; label: string; location: string }[];
        unreachable_rooms: { id: number; name: string; location: string }[];
        floors_without_vertical_links: { id: number; building_name: string; display_name: string }[];
        buildings_without_entrance_connections: { id: number; code: string; name: string }[];
        destinations_without_nodes: { id: number; name: string; location: string }[];
    };
    missing_data: {
        rooms_without_nodes: { id: number; name: string; staff_only: boolean; location: string }[];
        nodes_without_edges: { id: number; label: string; node_type: string; location: string }[];
        unverified_items_count: number;
        accessible_tags_without_verification: {
            edges: { id: number; from_label: string; to_label: string; location: string }[];
            connectors: { id: number; name: string; building_name: string }[];
        };
    };
}

export interface AdminRouteSideResult {
    route_found: boolean;
    error_code?: string;
    error_reason?: string;
    route_mode: 'standard' | 'accessible';
    display_total_distance?: string | null;
    step_count?: number;
    steps?: {
        step_index: number;
        step_type?: string;
        edge_id: number | null;
        edge_ids?: number[];
        floor_id: number | null;
        floor_name: string;
        is_outdoor: boolean;
        display_distance?: string | null;
        instruction: string;
    }[];
    blocking_links?: {
        edge_id: number;
        from_label: string;
        to_label: string;
        edge_type: string;
        blocking_reason: string;
    }[];
}

export interface AdminRouteTestResult {
    map_version_id: number;
    standard: AdminRouteSideResult;
    accessible: AdminRouteSideResult;
}

export interface VersionPermissions {
    role: string | null;
    can_edit_drafts: boolean;
    can_publish: boolean;
}

export interface MapVersionStatePayload {
    version: MapVersionRecord;
    permissions?: VersionPermissions;
    buildings: BuildingRecord[];
    floors: FloorRecord[];
    rooms: RoomRecord[];
    nav_nodes: NavNodeRecord[];
    nav_edges: NavEdgeRecord[];
    floor_connectors: FloorConnectorRecord[];
    kiosks: KioskRecord[];
    readiness: ReadinessSummary;
    validation?: ValidationReport;
}

export type EditorToolMode =
    | 'select'
    | 'calibrate'
    | 'add_node'
    | 'connect_edge'
    | 'draw_polygon';

export type SelectedEntity =
    | { type: 'room'; id: number }
    | { type: 'nav_node'; id: number }
    | { type: 'nav_edge'; id: number }
    | { type: 'kiosk'; id: number }
    | null;

export interface ViewerLayerVisibility {
    rooms: boolean;
    nodes: boolean;
    edges: boolean;
    kiosks: boolean;
    labels: boolean;
    unverifiedHighlight: boolean;
}

export const NODE_TYPE_OPTIONS: { value: NodeType; label: string; short: string; color: string }[] = [
    { value: 'hallway', label: 'Hallway', short: 'H', color: '#2563eb' },
    { value: 'room_entry', label: 'Room Entry', short: 'R', color: '#0891b2' },
    { value: 'door', label: 'Door', short: 'D', color: '#7c3aed' },
    { value: 'stairs', label: 'Stairs', short: 'ST', color: '#ea580c' },
    { value: 'elevator', label: 'Elevator', short: 'EL', color: '#16a34a' },
    { value: 'ramp', label: 'Ramp', short: 'RP', color: '#0d9488' },
    { value: 'building_entrance', label: 'Building Entrance', short: 'EN', color: '#059669' },
    { value: 'outdoor_walkway', label: 'Outdoor Walkway', short: 'OD', color: '#65a30d' },
    { value: 'kiosk', label: 'Kiosk Anchor', short: 'K', color: '#db2777' },
    { value: 'landmark', label: 'Landmark', short: 'LM', color: '#ca8a04' },
];

export const EDGE_TYPE_OPTIONS: { value: EdgeType; label: string }[] = [
    { value: 'hallway', label: 'Hallway' },
    { value: 'door', label: 'Doorway' },
    { value: 'stairs', label: 'Stairs' },
    { value: 'elevator', label: 'Elevator' },
    { value: 'ramp', label: 'Ramp' },
    { value: 'outdoor', label: 'Outdoor Walkway' },
];

export const CONNECTOR_TYPE_OPTIONS: { value: ConnectorType; label: string }[] = [
    { value: 'stairs', label: 'Stairway' },
    { value: 'elevator', label: 'Elevator' },
    { value: 'ramp', label: 'Ramp' },
];

export function toNumber(value: number | string | null | undefined, fallback = 0): number {
    if (value === null || value === undefined || value === '') {
        return fallback;
    }
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : fallback;
}
