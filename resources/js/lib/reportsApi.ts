import type { ActivityScope, AnalyticsReportPayload, DaysScope } from '../types/reports';
import { adminHttp, extractApiErrorMessage } from './mapApi';

export { extractApiErrorMessage };

export const reportsApi = {
    async fetchReport(params: {
        activity: ActivityScope;
        days: DaysScope;
        map_version_id: number | null;
    }): Promise<AnalyticsReportPayload> {
        const res = await adminHttp.get<AnalyticsReportPayload>('/admin/api/reports', {
            params: {
                activity: params.activity,
                days: params.days,
                ...(params.map_version_id !== null ? { map_version_id: params.map_version_id } : {}),
            },
        });

        return res.data;
    },
};
