<?php

use App\Enums\UserRole;
use App\Http\Controllers\Admin\AdminPlaceholderController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\Editor\BuildingController;
use App\Http\Controllers\Admin\Editor\FloorConnectorController;
use App\Http\Controllers\Admin\Editor\FloorController;
use App\Http\Controllers\Admin\Editor\KioskController;
use App\Http\Controllers\Admin\Editor\MapVersionController;
use App\Http\Controllers\Admin\Editor\NavEdgeController;
use App\Http\Controllers\Admin\Editor\NavNodeController;
use App\Http\Controllers\Admin\Editor\RoomController;
use App\Http\Controllers\Admin\Editor\VerificationController;
use App\Http\Controllers\Admin\FloorCalibrationController;
use App\Http\Controllers\Admin\FloorImageController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Public\NavigationSessionController;
use App\Http\Controllers\Public\PublicMapAssetController;
use App\Http\Controllers\Public\PublicPortalController;
use App\Http\Controllers\Public\PublicRouteController;
use App\Http\Controllers\Public\PublicSearchController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PublicPortalController::class, 'landing'])->name('public.home');
Route::redirect('/kiosk', '/')->name('public.kiosk.redirect');
Route::get('/kiosk/{kioskCode}', [PublicPortalController::class, 'kioskShow'])->name('public.kiosk.show');
Route::get('/nav/{token}', [NavigationSessionController::class, 'showPage'])->name('public.nav.show');

Route::prefix('map-assets')->name('public.assets.')->group(function (): void {
    Route::get('/floors/{floor}', [PublicMapAssetController::class, 'floorImage'])->name('floor');
    Route::get('/overview/{mapVersion}', [PublicMapAssetController::class, 'overviewImage'])->name('overview');
});

Route::prefix('api/public')->name('api.public.')->group(function (): void {
    Route::middleware('throttle:public-api')->group(function (): void {
        Route::get('/rooms', [PublicSearchController::class, 'rooms'])->name('rooms');
        Route::get('/origins', [PublicSearchController::class, 'origins'])->name('origins');
        Route::get('/map-canvas', [PublicSearchController::class, 'canvas'])->name('map-canvas');
        Route::post('/routes', [PublicRouteController::class, 'calculate'])->name('routes');
    });

    Route::middleware('throttle:navigation-session')->group(function (): void {
        Route::post('/navigation-sessions', [NavigationSessionController::class, 'store'])->name('navigation-sessions.store');
        Route::get('/navigation-sessions/{token}', [NavigationSessionController::class, 'showState'])->name('navigation-sessions.show');
        Route::get('/navigation-sessions/{token}/locations', [NavigationSessionController::class, 'locations'])->name('navigation-sessions.locations');
        Route::patch('/navigation-sessions/{token}/progress', [NavigationSessionController::class, 'progress'])->name('navigation-sessions.progress');
    });
});

Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->name('login.submit');
Route::post('/logout', [LoginController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::prefix('admin')
    ->name('admin.')
    ->middleware(['auth', 'active_user', 'admin_session_timeout'])
    ->group(function (): void {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

        Route::prefix('preview')->name('preview.')->group(function (): void {
            Route::get('/directory', [PublicPortalController::class, 'directoryPreview'])->name('directory');
            Route::get('/kiosks', [PublicPortalController::class, 'kioskIndex'])->name('kiosks');
            Route::get('/kiosks/{kioskCode}', [PublicPortalController::class, 'kioskPreview'])->name('kiosk');
        });

        Route::middleware('role:'.UserRole::Admin->value.','.UserRole::MapEditor->value)->group(function (): void {
            Route::get('/map-workspace', [AdminPlaceholderController::class, 'mapWorkspace'])
                ->name('map-workspace');
            Route::get('/reports', [ReportsController::class, 'index'])
                ->name('reports');

            Route::prefix('api')->name('api.')->group(function (): void {
                Route::get('/reports', [ReportsController::class, 'data'])->name('reports');
                Route::get('/map-versions', [MapVersionController::class, 'index'])->name('map-versions.index');
                Route::post('/map-versions', [MapVersionController::class, 'store'])->name('map-versions.store');
                Route::post('/map-versions/{mapVersion}/clone', [MapVersionController::class, 'cloneVersion'])->name('map-versions.clone');
                Route::post('/map-versions/sample-data', [MapVersionController::class, 'createSampleData'])->name('map-versions.sample-data.store');
                Route::get('/map-versions/{mapVersion}', [MapVersionController::class, 'show'])->name('map-versions.show');
                Route::delete('/map-versions/{mapVersion}/sample-data', [MapVersionController::class, 'destroySampleData'])->name('map-versions.sample-data.destroy');
                Route::get('/map-versions/{mapVersion}/overview-image', [FloorImageController::class, 'overview'])->name('map-versions.overview-image');
                Route::get('/map-versions/{mapVersion}/unverified-summary', [VerificationController::class, 'summary'])->name('map-versions.unverified-summary');
                Route::get('/map-versions/{mapVersion}/validation', [VerificationController::class, 'validation'])->name('map-versions.validation');
                Route::post('/map-versions/{mapVersion}/validate-route', [VerificationController::class, 'validateRoute'])->name('map-versions.validate-route');
                Route::patch('/map-versions/{mapVersion}/verify', [VerificationController::class, 'verify'])->name('map-versions.verify');
                Route::patch('/map-versions/{mapVersion}/verify-scope', [VerificationController::class, 'verifyScope'])->name('map-versions.verify-scope');
                Route::post('/map-versions/{mapVersion}/publish', [MapVersionController::class, 'publish'])
                    ->middleware('role:'.UserRole::Admin->value)
                    ->name('map-versions.publish');
                Route::post('/map-versions/{mapVersion}/rollback', [MapVersionController::class, 'rollback'])
                    ->middleware('role:'.UserRole::Admin->value)
                    ->name('map-versions.rollback');

                Route::post('/map-versions/{mapVersion}/buildings', [BuildingController::class, 'store'])->name('buildings.store');
                Route::patch('/buildings/{building}', [BuildingController::class, 'update'])->name('buildings.update');
                Route::delete('/buildings/{building}', [BuildingController::class, 'destroy'])->name('buildings.destroy');

                Route::post('/buildings/{building}/floors', [FloorController::class, 'store'])->name('floors.store');
                Route::patch('/floors/{floor}', [FloorController::class, 'update'])->name('floors.update');
                Route::delete('/floors/{floor}', [FloorController::class, 'destroy'])->name('floors.destroy');
                Route::post('/floors/{floor}/image', [FloorImageController::class, 'upload'])->name('floors.image.upload');
                Route::get('/floors/{floor}/image', [FloorImageController::class, 'show'])->name('floors.image.show');
                Route::patch('/floors/{floor}/calibration', [FloorCalibrationController::class, 'update'])->name('floors.calibration.update');

                Route::post('/map-versions/{mapVersion}/nodes', [NavNodeController::class, 'store'])->name('nodes.store');
                Route::patch('/nodes/{navNode}', [NavNodeController::class, 'update'])->name('nodes.update');
                Route::delete('/nodes/{navNode}', [NavNodeController::class, 'destroy'])->name('nodes.destroy');

                Route::post('/map-versions/{mapVersion}/edges', [NavEdgeController::class, 'store'])->name('edges.store');
                Route::patch('/edges/{navEdge}', [NavEdgeController::class, 'update'])->name('edges.update');
                Route::delete('/edges/{navEdge}', [NavEdgeController::class, 'destroy'])->name('edges.destroy');

                Route::post('/map-versions/{mapVersion}/connectors', [FloorConnectorController::class, 'store'])->name('connectors.store');
                Route::patch('/connectors/{floorConnector}', [FloorConnectorController::class, 'update'])->name('connectors.update');
                Route::delete('/connectors/{floorConnector}', [FloorConnectorController::class, 'destroy'])->name('connectors.destroy');
                Route::post('/connectors/{floorConnector}/stops', [FloorConnectorController::class, 'addStop'])->name('connectors.stops.store');
                Route::delete('/connector-stops/{stop}', [FloorConnectorController::class, 'removeStop'])->name('connector-stops.destroy');

                Route::post('/map-versions/{mapVersion}/rooms', [RoomController::class, 'store'])->name('rooms.store');
                Route::patch('/rooms/{room}', [RoomController::class, 'update'])->name('rooms.update');
                Route::delete('/rooms/{room}', [RoomController::class, 'destroy'])->name('rooms.destroy');

                Route::post('/map-versions/{mapVersion}/kiosks', [KioskController::class, 'store'])->name('kiosks.store');
                Route::patch('/kiosks/{kiosk}', [KioskController::class, 'update'])->name('kiosks.update');
                Route::delete('/kiosks/{kiosk}', [KioskController::class, 'destroy'])->name('kiosks.destroy');
            });
        });

        Route::middleware('role:'.UserRole::Admin->value)->group(function (): void {
            Route::get('/users', [UserManagementController::class, 'index'])->name('users');
            Route::post('/users', [UserManagementController::class, 'store'])->name('users.store');
            Route::patch('/users/{targetUser}', [UserManagementController::class, 'update'])->name('users.update');
            Route::patch('/users/{targetUser}/toggle-active', [UserManagementController::class, 'toggleActive'])->name('users.toggle-active');
            Route::get('/system', [AdminPlaceholderController::class, 'system'])->name('system');
        });
    });
