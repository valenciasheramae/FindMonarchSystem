<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MapVersionStatus;
use App\Http\Controllers\Controller;
use App\Models\MapVersion;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Serves protected admin shell views and Administrator system/version history controls.
 */
class AdminPlaceholderController extends Controller
{
    public function mapWorkspace(Request $request): View
    {
        return view('admin.map-workspace', [
            'user' => $request->user(),
        ]);
    }

    public function users(Request $request): View
    {
        return view('admin.placeholder', [
            'user' => $request->user(),
            'sectionTitle' => 'User & Role Management',
            'sectionDescription' => 'Administrator-only placeholder shell. No user directory UI is built in Phase 2.',
            'requiredRoleLabel' => 'Administrator only',
        ]);
    }

    public function system(Request $request): View
    {
        $versions = MapVersion::historyQuery()->get();
        $publishedVersion = $versions->firstWhere('status', MapVersionStatus::Published);

        return view('admin.system', [
            'user' => $request->user(),
            'versions' => $versions,
            'publishedVersion' => $publishedVersion,
            'countsByStatus' => [
                'published' => $versions->where('status', MapVersionStatus::Published)->count(),
                'draft' => $versions->where('status', MapVersionStatus::Draft)->count(),
                'archived' => $versions->where('status', MapVersionStatus::Archived)->count(),
            ],
        ]);
    }
}
