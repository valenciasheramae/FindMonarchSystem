<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Floor;
use App\Models\Kiosk;
use App\Models\MapVersion;
use App\Models\NavNode;
use App\Support\PublicMapResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Renders the default kiosk at (/), authenticated staff previews, and station Kiosk screen (/kiosk/{code}).
 */
class PublicPortalController extends Controller
{
    public function landing(Request $request): View|Response
    {
        return $this->kioskShow(
            $request,
            (string) config('findmonarchs.default_kiosk_code', 'KIOSK-ADMIN'),
        );
    }

    public function directoryPreview(Request $request): View
    {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolvePublishedOnly($request);

        return view('public.campus', [
            'isStaffPreview' => true,
            'bootstrap' => $this->buildPortalBootstrap($version, $isPreview, null, true),
        ]);
    }

    public function kioskIndex(Request $request): View
    {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolvePublishedOnly($request);

        return view('public.kiosk', [
            'isStaffPreview' => true,
            'bootstrap' => $this->buildPortalBootstrap($version, $isPreview, null, true),
        ]);
    }

    public function kioskPreview(Request $request, string $kioskCode): View|Response
    {
        $draftQuery = array_filter(
            $request->only(['preview_draft', 'draft_version_id']),
            fn ($value): bool => $value !== null && $value !== ''
        );

        return $this->renderKioskShow(
            $request,
            $kioskCode,
            isStaffPreview: true,
            staffPreviewBackUrl: route('admin.preview.kiosks', $draftQuery),
            staffPreviewBackLabel: '← Back to Choose Kiosk',
        );
    }

    public function kioskShow(Request $request, string $kioskCode): View|Response
    {
        return $this->renderKioskShow($request, $kioskCode, isStaffPreview: false);
    }

    private function renderKioskShow(
        Request $request,
        string $kioskCode,
        bool $isStaffPreview = false,
        ?string $staffPreviewBackUrl = null,
        ?string $staffPreviewBackLabel = null,
    ): View|Response {
        ['version' => $version, 'is_preview' => $isPreview] = PublicMapResolver::resolvePublishedOnly($request);

        if (! $version) {
            return view('public.kiosk', [
                'isStaffPreview' => $isStaffPreview,
                'staffPreviewBackUrl' => $staffPreviewBackUrl,
                'staffPreviewBackLabel' => $staffPreviewBackLabel,
                'bootstrap' => $this->buildPortalBootstrap(null, $isPreview, null, $isStaffPreview),
            ]);
        }

        $kiosk = Kiosk::query()
            ->with(['building:id,code,name', 'floor:id,display_name', 'assignedNode:id,label,x,y,floor_id,building_id,is_outdoor'])
            ->where('map_version_id', $version->id)
            ->where('code', strtoupper(trim($kioskCode)))
            ->where('is_active', true)
            ->first();

        if (! $kiosk || (! $isPreview && ! $kiosk->is_verified)) {
            return response()->view('public.kiosk-unavailable', [
                'kioskCode' => $kioskCode,
                'isStaffPreview' => $isStaffPreview,
                'staffPreviewBackUrl' => $staffPreviewBackUrl,
                'staffPreviewBackLabel' => $staffPreviewBackLabel,
            ], 404);
        }

        return view('public.kiosk', [
            'isStaffPreview' => $isStaffPreview,
            'staffPreviewBackUrl' => $staffPreviewBackUrl,
            'staffPreviewBackLabel' => $staffPreviewBackLabel,
            'bootstrap' => $this->buildPortalBootstrap($version, $isPreview, $kiosk, $isStaffPreview),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPortalBootstrap(?MapVersion $version, bool $isPreview, ?Kiosk $activeKiosk, bool $isStaffPreview = false): array
    {
        if (! $version) {
            return [
                'published' => false,
                'is_preview' => $isPreview,
                'is_staff_preview' => $isStaffPreview,
                'map_version' => null,
                'buildings' => [],
                'floors' => [],
                'kiosks' => [],
                'active_kiosk' => null,
            ];
        }

        $buildings = Building::query()
            ->where('map_version_id', $version->id)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'has_indoor_plans', 'overview_x', 'overview_y']);

        $floors = Floor::query()
            ->where('map_version_id', $version->id)
            ->orderBy('building_id')
            ->orderBy('level_order')
            ->get(['id', 'building_id', 'display_name', 'level_order', 'is_not_to_scale', 'scale_verified', 'scale_note']);

        $outdoorPinByBuilding = NavNode::query()
            ->where('map_version_id', $version->id)
            ->where('is_outdoor', true)
            ->whereNotNull('building_id')
            ->orderBy('id')
            ->get(['id', 'building_id'])
            ->keyBy('building_id');

        $kiosksQuery = Kiosk::query()
            ->with(['building:id,code,name', 'floor:id,display_name', 'assignedNode:id,label,is_outdoor'])
            ->where('map_version_id', $version->id)
            ->where('is_active', true);

        if (! $isPreview) {
            $kiosksQuery->where('is_verified', true);
        }

        $formatKiosk = function (Kiosk $k) use ($outdoorPinByBuilding): array {
            $overviewNodeId = $k->assignedNode?->is_outdoor
                ? (int) $k->assigned_node_id
                : ($k->building_id ? ($outdoorPinByBuilding->get($k->building_id)?->id !== null ? (int) $outdoorPinByBuilding->get($k->building_id)->id : null) : null);

            return [
                'id' => (int) $k->id,
                'code' => $k->code,
                'name' => $k->name,
                'assigned_node_id' => (int) $k->assigned_node_id,
                'assigned_node_label' => $k->assignedNode?->label ?? $k->name,
                'overview_node_id' => $overviewNodeId,
                'building_id' => $k->building_id !== null ? (int) $k->building_id : null,
                'building_code' => $k->building?->code,
                'building_name' => $k->building?->name ?? 'Campus',
                'floor_id' => $k->floor_id !== null ? (int) $k->floor_id : null,
                'floor_name' => $k->floor?->display_name ?? 'Campus Outdoors',
            ];
        };

        $kiosks = $kiosksQuery->orderBy('code')->get()->map($formatKiosk)->values()->all();

        $activeKioskPayload = $activeKiosk ? $formatKiosk($activeKiosk) : null;

        return [
            'published' => ! $isPreview,
            'is_preview' => $isPreview,
            'is_staff_preview' => $isStaffPreview,
            'map_version' => [
                'id' => (int) $version->id,
                'version_number' => (int) $version->version_number,
                'label' => $version->label,
                'status' => $version->status->value,
                'floors_count' => $floors->count(),
            ],
            'buildings' => $buildings->map(fn (Building $b): array => [
                'id' => (int) $b->id,
                'code' => $b->code,
                'name' => $b->name,
                'has_indoor_plans' => (bool) $b->has_indoor_plans,
                'overview_x' => $b->overview_x !== null ? (float) $b->overview_x : null,
                'overview_y' => $b->overview_y !== null ? (float) $b->overview_y : null,
            ])->values()->all(),
            'floors' => $floors->map(fn (Floor $f): array => [
                'id' => (int) $f->id,
                'building_id' => (int) $f->building_id,
                'display_name' => $f->display_name,
                'level_order' => (int) $f->level_order,
                'is_not_to_scale' => (bool) $f->is_not_to_scale,
                'scale_verified' => (bool) $f->scale_verified,
                'scale_note' => $f->scale_note,
            ])->values()->all(),
            'kiosks' => $kiosks,
            'active_kiosk' => $activeKioskPayload,
        ];
    }
}
