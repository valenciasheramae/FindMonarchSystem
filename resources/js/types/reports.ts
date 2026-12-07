export type ActivityScope = 'real' | 'test' | 'all';
export type DaysScope = '7' | '30' | '90' | '365' | 'all';

export interface OverviewBucket {
    searches: number;
    routes: number;
    qr_generated: number;
    qr_sessions: number;
}

export interface PopularSearchItem {
    query_normalized: string;
    display_query: string;
    search_count: number;
    avg_result_count: number;
    kiosk_count: number;
    portal_count: number;
    matched_room: {
        id: number;
        name: string;
        room_number: string | null;
        building_code: string;
        building_name: string;
        floor_name: string;
    } | null;
    last_searched_at: string | null;
}

export interface FailedSearchItem {
    query_normalized: string;
    display_query: string;
    failed_count: number;
    share_percent: number;
    kiosk_count: number;
    portal_count: number;
    last_searched_at: string | null;
}

export interface PopularRouteItem {
    origin_node_id: number | null;
    origin_label: string;
    origin_context: string;
    destination_room_id: number | null;
    destination_room_name: string;
    destination_label: string;
    total_requests: number;
    route_found_count: number;
    route_blocked_count: number;
    standard_count: number;
    accessible_count: number;
    qr_generated_count: number;
    multi_stop_count: number;
    last_requested_at: string | null;
}

export interface AccessibleUsageSummary {
    total_route_requests: number;
    standard_count: number;
    accessible_count: number;
    accessible_share_percent: number;
    accessible_found_count: number;
    accessible_blocked_count: number;
    standard_found_count: number;
    standard_blocked_count: number;
    accessible_qr_count: number;
    standard_qr_count: number;
    qr_sessions: {
        total: number;
        standard_count: number;
        accessible_count: number;
        accessible_share_percent: number;
    };
}

export interface KioskHourBucket {
    hour: number;
    hour_label: string;
    searches: number;
    routes: number;
    qr_sessions: number;
    total_events: number;
}

export interface KioskTotalItem {
    kiosk_id: number;
    code: string;
    name: string;
    location_label: string;
    searches: number;
    routes: number;
    qr_sessions: number;
    total_events: number;
}

export interface QrReasonCounts {
    user_ended: number;
    expired: number;
    active: number;
    completed: number;
    other: number;
}

export interface QrSessionEndReasonReport {
    total: number;
    counts: QrReasonCounts;
    shares: Record<keyof QrReasonCounts, number>;
    avg_confirmed_steps: number;
    by_mode: {
        standard: QrReasonCounts;
        accessible: QrReasonCounts;
    };
    real_vs_test: {
        real: QrReasonCounts;
        test: QrReasonCounts;
    };
}

export interface ReportVersionOption {
    id: number;
    version_number: number;
    label: string;
    status: string;
}

export interface AnalyticsReportPayload {
    privacy: {
        aggregated_only: boolean;
        contains_personal_or_location_data: boolean;
    };
    filters: {
        activity: ActivityScope;
        days: DaysScope;
        map_version_id: number | null;
        cutoff_at: string | null;
        generated_at: string;
    };
    overview: {
        real: OverviewBucket;
        test: OverviewBucket;
    };
    popular_searches: PopularSearchItem[];
    failed_searches: FailedSearchItem[];
    popular_routes: PopularRouteItem[];
    accessible_usage: AccessibleUsageSummary;
    kiosk_usage_by_hour: KioskHourBucket[];
    kiosk_totals: KioskTotalItem[];
    non_kiosk_portal_counts: {
        searches: number;
        routes: number;
        qr_sessions: number;
        total_events: number;
    };
    qr_sessions_by_end_reason: QrSessionEndReasonReport;
    versions: ReportVersionOption[];
}
