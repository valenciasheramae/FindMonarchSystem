import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { ReportsDashboardApp } from './components/admin/ReportsDashboardApp';
import { KioskPortalApp } from './components/kiosk/KioskPortalApp';
import { MapEditorWorkspace } from './components/MapEditorWorkspace';
import { MobileSessionApp } from './components/mobile/MobileSessionApp';
import { PublicCampusSearchApp } from './components/public/PublicCampusSearchApp';
import type { MobileNavBootstrap, PublicPortalBootstrap } from './lib/publicApi';
import type { AnalyticsReportPayload } from './types/reports';

function parseBootstrap<T>(el: HTMLElement): T {
    try {
        return JSON.parse(el.dataset.bootstrap || '{}') as T;
    } catch {
        return {} as T;
    }
}

const mapEditorEl = document.getElementById('map-editor-root');
if (mapEditorEl) {
    createRoot(mapEditorEl).render(
        <StrictMode>
            <MapEditorWorkspace />
        </StrictMode>,
    );
}

const publicCampusEl = document.getElementById('public-campus-root');
if (publicCampusEl) {
    createRoot(publicCampusEl).render(
        <StrictMode>
            <PublicCampusSearchApp bootstrap={parseBootstrap<PublicPortalBootstrap>(publicCampusEl)} />
        </StrictMode>,
    );
}

const kioskEl = document.getElementById('kiosk-root');
if (kioskEl) {
    createRoot(kioskEl).render(
        <StrictMode>
            <KioskPortalApp bootstrap={parseBootstrap<PublicPortalBootstrap>(kioskEl)} />
        </StrictMode>,
    );
}

const mobileNavEl = document.getElementById('mobile-nav-root');
if (mobileNavEl) {
    createRoot(mobileNavEl).render(
        <StrictMode>
            <MobileSessionApp bootstrap={parseBootstrap<MobileNavBootstrap>(mobileNavEl)} />
        </StrictMode>,
    );
}

const adminReportsEl = document.getElementById('admin-reports-root');
if (adminReportsEl) {
    createRoot(adminReportsEl).render(
        <StrictMode>
            <ReportsDashboardApp bootstrap={parseBootstrap<AnalyticsReportPayload>(adminReportsEl)} />
        </StrictMode>,
    );
}
