import axios from 'axios';
import type { FloorRecord, NavEdgeRecord, NavNodeRecord, RoomRecord } from '../types/campusMap';

function getCsrfToken(): string {
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    return meta?.content ?? '';
}

const publicHttp = axios.create({
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
});

publicHttp.interceptors.request.use((config) => {
    const token = getCsrfToken();
    if (token) {
        config.headers['X-CSRF-TOKEN'] = token;
    }
    return config;
});

export interface PublicBuildingSummary {
    id: number;
    code: string;
    name: string;
    has_indoor_plans: boolean;
    overview_x?: number | null;
    overview_y?: number | null;
}

export interface PublicFloorSummary {
    id: number;
    building_id: number;
    display_name: string;
    level_order: number;
    is_not_to_scale: boolean;
    scale_verified: boolean;
    scale_note: string | null;
}

export interface PublicKioskSummary {
    id: number;
    code: string;
    name: string;
    assigned_node_id: number;
    assigned_node_label: string;
    overview_node_id?: number | null;
    building_id?: number | null;
    building_code: string | null;
    building_name: string;
    floor_id: number | null;
    floor_name: string;
}

export interface PublicPortalBootstrap {
    published: boolean;
    is_preview: boolean;
    is_staff_preview?: boolean;
    map_version: {
        id: number;
        version_number: number;
        label: string;
        status: string;
        floors_count: number;
    } | null;
    buildings: PublicBuildingSummary[];
    floors?: PublicFloorSummary[];
    kiosks: PublicKioskSummary[];
    active_kiosk: PublicKioskSummary | null;
}

export interface PublicRoomResult {
    id: number;
    name: string;
    room_number: string | null;
    category: string;
    building_id: number;
    building_code: string;
    building_name: string;
    floor_id: number | null;
    floor_name: string;
    floor_level_order: number;
    has_indoor_plans: boolean;
    primary_node_id: number | null;
    can_route: boolean;
    aliases_json: string[];
    area_sqm: number | null;
    hotspot_x?: number | null;
    hotspot_y?: number | null;
    hotspot_polygon_json?: [number, number][] | null;
}

export interface PublicOriginOption {
    kind: 'kiosk' | 'entrance' | 'landmark';
    kiosk_id: number | null;
    kiosk_code: string | null;
    node_id: number;
    label: string;
    building_code: string;
    building_name: string;
    floor_name: string;
}

export interface PublicRouteStep {
    step_index: number;
    leg_index: number;
    step_type?: 'START' | 'WALK' | 'ENTER_BUILDING' | 'EXIT_BUILDING' | 'OUTDOOR_WALK' | 'CHANGE_FLOOR' | 'ARRIVE';
    edge_id: number | null;
    edge_ids?: number[];
    from_node_id: number;
    to_node_id: number;
    edge_type: string;
    is_accessible: boolean;
    is_verified_accessible: boolean;
    distance: number;
    distance_is_verified: boolean;
    distance_status?: 'VERIFIED' | 'ESTIMATED' | 'OMITTED';
    display_distance?: string | null;
    instruction: string;
    from_floor_name?: string | null;
    to_floor_name?: string | null;
    connector_name?: string | null;
    is_connector_transition: boolean;
    highlight_room_id: number | null;
    canvas_key: string;
    canvas_title: string;
    building_code: string;
    building_name: string;
    floor_id: number | null;
    floor_name: string;
    is_outdoor: boolean;
    is_not_to_scale: boolean;
    image_url: string;
    image_width_px: number;
    image_height_px: number;
}

export interface BlockingLinkInfo {
    edge_id: number;
    from_node_id: number;
    from_label: string;
    to_node_id: number;
    to_label: string;
    edge_type: string;
    is_accessible: boolean;
    is_verified_accessible: boolean;
    is_closed: boolean;
    one_way: boolean;
    blocking_reason: string;
    source_reference: string;
}

export interface MultiDestinationSummary {
    stop_count: number;
    user_order: {
        room_ids: number[];
        room_names: string[];
        total_meters: number;
        total_weight: number;
        distance_status: string;
    };
    nearest_first_recommendation: {
        room_ids: number[];
        room_names: string[];
        total_meters: number;
        total_weight: number;
        distance_status: string;
        differs_from_user_order: boolean;
        estimated_savings_meters: number;
        note: string;
    };
}

export interface PublicRouteResult {
    route_found: boolean;
    error_code?: 'NO_ROUTE' | 'NO_VERIFIED_ACCESSIBLE_ROUTE';
    error_reason?: string;
    accessible_alternative_hint?: boolean;
    blocking_links?: BlockingLinkInfo[];
    map_version_id: number;
    version_number: number;
    version_label: string;
    route_mode: 'standard' | 'accessible';
    origin?: {
        id: number;
        label: string;
        building_code: string;
        building_name: string;
        floor_id: number | null;
        floor_name: string;
        is_outdoor: boolean;
    };
    destinations?: {
        id: number;
        name: string;
        room_number: string | null;
        category: string;
        building_code: string;
        building_name: string;
        floor_id: number | null;
        floor_name: string;
        primary_node_id: number;
    }[];
    total_estimated_meters?: number;
    distance_status?: 'VERIFIED' | 'ESTIMATED' | 'OMITTED';
    display_total_distance?: string | null;
    all_distances_estimated?: boolean;
    multi_destination?: MultiDestinationSummary;
    step_count?: number;
    steps?: PublicRouteStep[];
    segments?: PublicRouteSegment[];
}

export interface PublicMapCanvasResponse {
    is_overview: boolean;
    building_name?: string;
    building_code?: string;
    image_url: string;
    floor_record: FloorRecord;
    nodes: NavNodeRecord[];
    edges: NavEdgeRecord[];
    rooms: RoomRecord[];
}

export interface PublicRouteSegment {
    segment_index: number;
    canvas_key: string;
    canvas_title: string;
    building_name: string;
    floor_name: string;
    is_outdoor: boolean;
    image_url: string;
    floor_record: FloorRecord;
    step_indices: number[];
    highlighted_edge_ids: number[];
    highlighted_node_ids: number[];
    highlighted_room_ids: number[];
    nodes: NavNodeRecord[];
    edges: NavEdgeRecord[];
    rooms: RoomRecord[];
}

export interface RelocateLocationOption {
    id: number;
    label: string;
    node_type: string;
    building_id: number | null;
    building_code: string;
    building_name: string;
    floor_id: number | null;
    floor_name: string;
    floor_level_order: number;
    is_outdoor: boolean;
}

export interface QrSessionCreateResponse {
    token: string;
    share_url: string;
    expires_at: string;
    expires_in_hours: number;
    map_version_id: number;
    is_preview: boolean;
}

export interface MobileNavBootstrap {
    state: 'active' | 'expired' | 'invalid';
    message?: string;
    end_reason?: string;
    expired_at?: string;
    token?: string;
    map_version_id?: number;
    route_mode?: 'standard' | 'accessible';
    current_step_index?: number;
    confirmed_steps?: number[];
    destination_room_ids?: number[];
    expires_at?: string;
    route?: PublicRouteResult;
}

export interface PublicApiFailure {
    message: string;
    error_code?: 'NO_ROUTE' | 'NO_VERIFIED_ACCESSIBLE_ROUTE';
    accessible_alternative_hint?: boolean;
    blocking_links?: BlockingLinkInfo[];
}

export function extractPublicApiError(err: unknown): string {
    if (axios.isAxiosError(err)) {
        const data = err.response?.data as { error_reason?: string; message?: string } | undefined;
        return data?.error_reason || data?.message || err.message || 'Request failed.';
    }
    return err instanceof Error ? err.message : 'Unexpected error.';
}

export function extractPublicApiFailure(err: unknown): PublicApiFailure {
    if (axios.isAxiosError(err)) {
        const data = err.response?.data as
            | {
                  error_reason?: string;
                  message?: string;
                  error_code?: 'NO_ROUTE' | 'NO_VERIFIED_ACCESSIBLE_ROUTE';
                  accessible_alternative_hint?: boolean;
                  blocking_links?: BlockingLinkInfo[];
              }
            | undefined;

        return {
            message: data?.error_reason || data?.message || err.message || 'Request failed.',
            error_code: data?.error_code,
            accessible_alternative_hint: Boolean(data?.accessible_alternative_hint),
            blocking_links: data?.blocking_links ?? [],
        };
    }

    return {
        message: err instanceof Error ? err.message : 'Unexpected error.',
        blocking_links: [],
    };
}

export const publicApi = {
    async searchRooms(params: {
        q?: string;
        building?: string;
        kiosk_id?: number | null;
        preview_draft?: boolean;
        draft_version_id?: number | null;
        session?: string | null;
        log?: boolean;
    }): Promise<PublicRoomResult[]> {
        const res = await publicHttp.get<{ rooms: PublicRoomResult[] }>('/api/public/rooms', {
            params: {
                q: params.q ?? '',
                building: params.building || undefined,
                kiosk_id: params.kiosk_id ?? undefined,
                preview_draft: params.preview_draft ? 1 : undefined,
                draft_version_id: params.draft_version_id ?? undefined,
                session: params.session ?? undefined,
                log: params.log === false ? 0 : 1,
            },
        });
        return res.data.rooms;
    },

    async getOrigins(params: {
        preview_draft?: boolean;
        draft_version_id?: number | null;
    }): Promise<PublicOriginOption[]> {
        const res = await publicHttp.get<{ origins: PublicOriginOption[] }>('/api/public/origins', {
            params: {
                preview_draft: params.preview_draft ? 1 : undefined,
                draft_version_id: params.draft_version_id ?? undefined,
            },
        });
        return res.data.origins;
    },

    async getMapCanvas(params: {
        floor_id?: number | null;
        scope?: 'overview' | 'floor';
        preview_draft?: boolean;
        draft_version_id?: number | null;
    }): Promise<PublicMapCanvasResponse> {
        const res = await publicHttp.get<PublicMapCanvasResponse>('/api/public/map-canvas', {
            params: {
                floor_id: params.floor_id ?? undefined,
                scope: params.scope ?? (params.floor_id ? 'floor' : 'overview'),
                preview_draft: params.preview_draft ? 1 : undefined,
                draft_version_id: params.draft_version_id ?? undefined,
            },
        });
        return res.data;
    },

    async calculateRoute(payload: {
        origin_node_id: number;
        destination_room_ids: number[];
        route_mode: 'standard' | 'accessible';
        kiosk_id?: number | null;
        preview_draft?: boolean;
        draft_version_id?: number | null;
    }): Promise<PublicRouteResult> {
        const res = await publicHttp.post<PublicRouteResult>(
            '/api/public/routes',
            {
                origin_node_id: payload.origin_node_id,
                destination_room_ids: payload.destination_room_ids,
                route_mode: payload.route_mode,
                kiosk_id: payload.kiosk_id ?? null,
            },
            {
                params: {
                    preview_draft: payload.preview_draft ? 1 : undefined,
                    draft_version_id: payload.draft_version_id ?? undefined,
                },
            },
        );
        return res.data;
    },

    async createQrSession(payload: {
        origin_node_id: number;
        destination_room_ids: number[];
        route_mode: 'standard' | 'accessible';
        kiosk_id?: number | null;
        preview_draft?: boolean;
        draft_version_id?: number | null;
    }): Promise<QrSessionCreateResponse> {
        const res = await publicHttp.post<QrSessionCreateResponse>(
            '/api/public/navigation-sessions',
            {
                origin_node_id: payload.origin_node_id,
                destination_room_ids: payload.destination_room_ids,
                route_mode: payload.route_mode,
                kiosk_id: payload.kiosk_id ?? null,
            },
            {
                params: {
                    preview_draft: payload.preview_draft ? 1 : undefined,
                    draft_version_id: payload.draft_version_id ?? undefined,
                },
            },
        );
        return res.data;
    },

    async updateSessionProgress(
        token: string,
        payload:
            | { action: 'confirm_step'; step_index: number }
            | { action: 'set_step'; step_index: number }
            | { action: 'add_destination'; destination_room_id: number; route_mode?: 'standard' | 'accessible' }
            | { action: 'relocate'; current_node_id: number; route_mode?: 'standard' | 'accessible' }
            | { action: 'end_session' },
    ): Promise<MobileNavBootstrap> {
        const res = await publicHttp.patch<MobileNavBootstrap>(
            `/api/public/navigation-sessions/${encodeURIComponent(token)}/progress`,
            payload,
        );
        return res.data;
    },

    async getSessionState(token: string): Promise<MobileNavBootstrap> {
        const res = await publicHttp.get<MobileNavBootstrap>(
            `/api/public/navigation-sessions/${encodeURIComponent(token)}`,
        );
        return res.data;
    },

    async getRelocateLocations(token: string): Promise<RelocateLocationOption[]> {
        const res = await publicHttp.get<{ locations: RelocateLocationOption[] }>(
            `/api/public/navigation-sessions/${encodeURIComponent(token)}/locations`,
        );
        return res.data.locations;
    },
};
