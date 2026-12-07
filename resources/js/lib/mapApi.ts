import axios, { AxiosError } from 'axios';
import type {
    AdminRouteTestResult,
    BuildingRecord,
    ConnectorType,
    EdgeType,
    FloorCalibrationData,
    FloorConnectorRecord,
    FloorRecord,
    KioskRecord,
    MapVersionRecord,
    MapVersionStatePayload,
    NavEdgeRecord,
    NavNodeRecord,
    NodeType,
    ReadinessSummary,
    RoomRecord,
    ValidationReport,
    VerifiableEntityType,
} from '../types/campusMap';

function getCsrfToken(): string {
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    return meta?.content ?? '';
}

export const adminHttp = axios.create({
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
});

const http = adminHttp;

http.interceptors.request.use((config) => {
    const token = getCsrfToken();
    if (token) {
        config.headers['X-CSRF-TOKEN'] = token;
    }
    return config;
});

export function extractApiErrorMessage(err: unknown): string {
    if (axios.isAxiosError(err)) {
        const axErr = err as AxiosError<{ message?: string; errors?: Record<string, string[]> }>;
        const validationErrors = axErr.response?.data?.errors;
        if (validationErrors) {
            const firstKey = Object.keys(validationErrors)[0];
            if (firstKey && validationErrors[firstKey]?.[0]) {
                return validationErrors[firstKey][0];
            }
        }
        if (axErr.response?.data?.message) {
            return axErr.response.data.message;
        }
        return axErr.message || 'Request failed';
    }
    if (err instanceof Error) {
        return err.message;
    }
    return 'Unexpected error occurred.';
}

export const mapApi = {
    async listVersions(): Promise<MapVersionRecord[]> {
        const res = await http.get<{ versions: MapVersionRecord[] }>('/admin/api/map-versions');
        return res.data.versions;
    },

    async createVersion(payload: { label: string; notes?: string | null }): Promise<MapVersionRecord> {
        const res = await http.post<{ version: MapVersionRecord }>('/admin/api/map-versions', payload);
        return res.data.version;
    },

    async cloneVersion(versionId: number, payload?: { label?: string | null; notes?: string | null }): Promise<MapVersionRecord> {
        const res = await http.post<{ version: MapVersionRecord }>(
            `/admin/api/map-versions/${versionId}/clone`,
            payload ?? {},
        );
        return res.data.version;
    },

    async createSampleData(): Promise<MapVersionRecord> {
        const res = await http.post<{ version: MapVersionRecord }>('/admin/api/map-versions/sample-data');
        return res.data.version;
    },

    async deleteSampleData(versionId: number): Promise<void> {
        await http.delete(`/admin/api/map-versions/${versionId}/sample-data`);
    },

    async getVersionState(versionId: number): Promise<MapVersionStatePayload> {
        const res = await http.get<MapVersionStatePayload>(`/admin/api/map-versions/${versionId}`);
        return res.data;
    },

    async getValidation(versionId: number): Promise<ValidationReport> {
        const res = await http.get<ValidationReport>(`/admin/api/map-versions/${versionId}/validation`);
        return res.data;
    },

    async validateRoute(
        versionId: number,
        payload: { origin_node_id: number; destination_room_ids: number[]; omit_unverified_distances?: boolean },
    ): Promise<AdminRouteTestResult> {
        const res = await http.post<AdminRouteTestResult>(
            `/admin/api/map-versions/${versionId}/validate-route`,
            payload,
        );
        return res.data;
    },

    async verifyEntity(
        versionId: number,
        payload: {
            entity_type: VerifiableEntityType;
            entity_id: number;
            is_verified: boolean;
            source_reference?: string;
            is_verified_accessible?: boolean;
        },
    ): Promise<{ entity_type: VerifiableEntityType; entity: unknown; readiness: ReadinessSummary }> {
        const res = await http.patch(`/admin/api/map-versions/${versionId}/verify`, payload);
        return res.data;
    },

    async verifyScope(
        versionId: number,
        payload: {
            scope: 'floor' | 'overview';
            floor_id?: number;
            source_reference?: string;
        },
    ): Promise<{ confirmed_count: number; readiness: ReadinessSummary }> {
        const res = await http.patch(`/admin/api/map-versions/${versionId}/verify-scope`, payload);
        return res.data;
    },

    async publishVersion(versionId: number): Promise<{ version: MapVersionRecord; readiness: ReadinessSummary }> {
        const res = await http.post(`/admin/api/map-versions/${versionId}/publish`);
        return res.data;
    },

    async rollbackVersion(
        versionId: number,
        payload?: { label?: string | null; notes?: string | null },
    ): Promise<{
        version: MapVersionRecord;
        rolled_back_from: MapVersionRecord;
        replaced_version: MapVersionRecord | null;
        readiness: ReadinessSummary;
    }> {
        const res = await http.post(`/admin/api/map-versions/${versionId}/rollback`, payload ?? {});
        return res.data;
    },

    async createBuilding(
        versionId: number,
        payload: { code: string; name: string; has_indoor_plans?: boolean; source_reference: string },
    ): Promise<BuildingRecord> {
        const res = await http.post<{ building: BuildingRecord }>(`/admin/api/map-versions/${versionId}/buildings`, payload);
        return res.data.building;
    },

    async deleteBuilding(buildingId: number): Promise<void> {
        await http.delete(`/admin/api/buildings/${buildingId}`);
    },

    async createFloor(
        buildingId: number,
        payload: {
            display_name: string;
            level_order: number;
            is_not_to_scale?: boolean;
            scale_note?: string | null;
            source_reference: string;
        },
    ): Promise<FloorRecord> {
        const res = await http.post<{ floor: FloorRecord }>(`/admin/api/buildings/${buildingId}/floors`, payload);
        return res.data.floor;
    },

    async deleteFloor(floorId: number): Promise<void> {
        await http.delete(`/admin/api/floors/${floorId}`);
    },

    async uploadFloorImage(floorId: number, file: File): Promise<FloorRecord> {
        const formData = new FormData();
        formData.append('image', file);
        const res = await http.post<{ floor: FloorRecord }>(`/admin/api/floors/${floorId}/image`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        return res.data.floor;
    },

    async calibrateFloor(
        floorId: number,
        payload: Required<Pick<FloorCalibrationData, 'point_a' | 'point_b' | 'reference_meters'>> & {
            is_not_to_scale: boolean;
            scale_verified: boolean;
            scale_note?: string | null;
            reestimate_unverified_edges?: boolean;
        },
    ): Promise<{ floor: FloorRecord; reestimated_edges_count: number }> {
        const res = await http.patch<{ floor: FloorRecord; reestimated_edges_count: number }>(
            `/admin/api/floors/${floorId}/calibration`,
            payload,
        );
        return res.data;
    },

    async createNode(
        versionId: number,
        payload: {
            building_id: number | null;
            floor_id: number | null;
            is_outdoor?: boolean;
            node_type: NodeType;
            label?: string | null;
            x: number;
            y: number;
            source_reference: string;
        },
    ): Promise<NavNodeRecord> {
        const res = await http.post<{ nav_node: NavNodeRecord }>(`/admin/api/map-versions/${versionId}/nodes`, payload);
        return res.data.nav_node;
    },

    async updateNode(
        nodeId: number,
        payload: Partial<{
            node_type: NodeType;
            label: string | null;
            x: number;
            y: number;
            source_reference: string;
        }>,
    ): Promise<NavNodeRecord> {
        const res = await http.patch<{ nav_node: NavNodeRecord }>(`/admin/api/nodes/${nodeId}`, payload);
        return res.data.nav_node;
    },

    async deleteNode(nodeId: number): Promise<void> {
        await http.delete(`/admin/api/nodes/${nodeId}`);
    },

    async createEdge(
        versionId: number,
        payload: {
            from_node_id: number;
            to_node_id: number;
            edge_type: EdgeType;
            is_accessible?: boolean;
            is_verified_accessible?: boolean;
            one_way?: boolean;
            is_closed?: boolean;
            distance?: number | null;
            distance_is_verified?: boolean;
            instruction_text: string;
            reverse_instruction_text?: string | null;
            source_reference: string;
        },
    ): Promise<NavEdgeRecord> {
        const res = await http.post<{ nav_edge: NavEdgeRecord }>(`/admin/api/map-versions/${versionId}/edges`, payload);
        return res.data.nav_edge;
    },

    async updateEdge(
        edgeId: number,
        payload: Partial<{
            edge_type: EdgeType;
            is_accessible: boolean;
            is_verified_accessible: boolean;
            one_way: boolean;
            is_closed: boolean;
            distance: number;
            distance_is_verified: boolean;
            instruction_text: string;
            reverse_instruction_text: string | null;
            source_reference: string;
        }>,
    ): Promise<NavEdgeRecord> {
        const res = await http.patch<{ nav_edge: NavEdgeRecord }>(`/admin/api/edges/${edgeId}`, payload);
        return res.data.nav_edge;
    },

    async deleteEdge(edgeId: number): Promise<void> {
        await http.delete(`/admin/api/edges/${edgeId}`);
    },

    async createRoom(
        versionId: number,
        payload: {
            building_id: number;
            floor_id: number | null;
            primary_node_id?: number | null;
            name: string;
            room_number?: string | null;
            category: string;
            aliases_json?: string[] | null;
            keywords_text?: string | null;
            area_sqm?: number | null;
            staff_only?: boolean;
            is_searchable?: boolean;
            hotspot_x?: number | null;
            hotspot_y?: number | null;
            hotspot_polygon_json?: [number, number][] | null;
            source_reference: string;
        },
    ): Promise<RoomRecord> {
        const res = await http.post<{ room: RoomRecord }>(`/admin/api/map-versions/${versionId}/rooms`, payload);
        return res.data.room;
    },

    async updateRoom(
        roomId: number,
        payload: Partial<{
            primary_node_id: number | null;
            name: string;
            room_number: string | null;
            category: string;
            aliases_json: string[] | null;
            keywords_text: string | null;
            area_sqm: number | null;
            staff_only: boolean;
            is_searchable: boolean;
            hotspot_x: number | null;
            hotspot_y: number | null;
            hotspot_polygon_json: [number, number][] | null;
            source_reference: string;
        }>,
    ): Promise<RoomRecord> {
        const res = await http.patch<{ room: RoomRecord }>(`/admin/api/rooms/${roomId}`, payload);
        return res.data.room;
    },

    async deleteRoom(roomId: number): Promise<void> {
        await http.delete(`/admin/api/rooms/${roomId}`);
    },

    async createConnector(
        versionId: number,
        payload: {
            building_id: number;
            name: string;
            connector_type: ConnectorType;
            is_accessible?: boolean;
            is_verified_accessible?: boolean;
            source_reference: string;
        },
    ): Promise<FloorConnectorRecord> {
        const res = await http.post<{ floor_connector: FloorConnectorRecord }>(
            `/admin/api/map-versions/${versionId}/connectors`,
            payload,
        );
        return res.data.floor_connector;
    },

    async deleteConnector(connectorId: number): Promise<void> {
        await http.delete(`/admin/api/connectors/${connectorId}`);
    },

    async addConnectorStop(
        connectorId: number,
        payload: {
            floor_id: number;
            nav_node_id: number;
            can_go_up?: boolean;
            can_go_down?: boolean;
        },
    ): Promise<{ floor_connector: FloorConnectorRecord }> {
        const res = await http.post<{ floor_connector: FloorConnectorRecord }>(
            `/admin/api/connectors/${connectorId}/stops`,
            payload,
        );
        return res.data;
    },

    async removeConnectorStop(stopId: number): Promise<void> {
        await http.delete(`/admin/api/connector-stops/${stopId}`);
    },

    async createKiosk(
        versionId: number,
        payload: {
            building_id?: number | null;
            floor_id?: number | null;
            assigned_node_id: number;
            code: string;
            name: string;
            is_active?: boolean;
            source_reference?: string;
        },
    ): Promise<KioskRecord> {
        const res = await http.post<{ kiosk: KioskRecord }>(`/admin/api/map-versions/${versionId}/kiosks`, payload);
        return res.data.kiosk;
    },

    async updateKiosk(
        kioskId: number,
        payload: Partial<{
            assigned_node_id: number;
            code: string;
            name: string;
            is_active: boolean;
            source_reference: string;
        }>,
    ): Promise<KioskRecord> {
        const res = await http.patch<{ kiosk: KioskRecord }>(`/admin/api/kiosks/${kioskId}`, payload);
        return res.data.kiosk;
    },

    async deleteKiosk(kioskId: number): Promise<void> {
        await http.delete(`/admin/api/kiosks/${kioskId}`);
    },
};
