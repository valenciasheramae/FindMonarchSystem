<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AnalyticsReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Serves privacy-preserving aggregated analytics reports for Administrators and Map Editors (CP-030).
 */
class ReportsController extends Controller
{
    public function index(Request $request, AnalyticsReportService $reports): View
    {
        $initialReport = $reports->generate($this->extractFilters($request));

        return view('admin.reports', [
            'user' => $request->user(),
            'initialReport' => $initialReport,
        ]);
    }

    public function data(Request $request, AnalyticsReportService $reports): JsonResponse
    {
        return response()
            ->json($reports->generate($this->extractFilters($request)))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * @return array{activity: string, days: string, map_version_id: int|null}
     */
    private function extractFilters(Request $request): array
    {
        $activity = (string) $request->query('activity', 'real');
        $days = (string) $request->query('days', 'all');
        $mapVersionId = $request->integer('map_version_id') ?: null;

        return [
            'activity' => in_array($activity, ['real', 'test', 'all'], true) ? $activity : 'real',
            'days' => in_array($days, ['7', '30', '90', '365', 'all'], true) ? $days : 'all',
            'map_version_id' => $mapVersionId,
        ];
    }
}
