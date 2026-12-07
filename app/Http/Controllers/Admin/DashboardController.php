<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Renders the empty protected dashboard shell for Administrators and Map Editors.
 */
class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        return view('admin.dashboard', [
            'user' => $request->user(),
            'idleTimeoutMinutes' => config('findmonarchs.admin_idle_timeout_minutes', 30),
        ]);
    }
}
