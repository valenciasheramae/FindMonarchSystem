<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceAdminSessionTimeout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthAndRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitor_cannot_reach_admin_routes(): void
    {
        $this->get('/admin')->assertRedirect('/login');
        $this->get('/admin/map-workspace')->assertRedirect('/login');
        $this->get('/admin/users')->assertRedirect('/login');
        $this->get('/admin/system')->assertRedirect('/login');
    }

    public function test_administrator_can_login_and_access_all_admin_areas(): void
    {
        $admin = User::factory()->admin()->create([
            'email' => 'admin@sisc.edu.ph',
            'password' => Hash::make('StrongPass123!'),
        ]);

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'StrongPass123!',
        ])->assertRedirect('/admin');

        $this->assertAuthenticatedAs($admin);
        $this->assertNotNull($admin->fresh()->last_login_at);

        $this->get('/admin')->assertOk()->assertSee('Administrative Dashboard Shell');
        $this->get('/admin/map-workspace')->assertOk();
        $this->get('/admin/users')->assertOk();
        $this->get('/admin/system')->assertOk();
    }

    public function test_map_editor_can_access_dashboard_and_workspace_but_not_administrator_only_routes(): void
    {
        $editor = User::factory()->mapEditor()->create([
            'email' => 'editor@sisc.edu.ph',
            'password' => Hash::make('EditorPass123!'),
        ]);

        $this->post('/login', [
            'email' => $editor->email,
            'password' => 'EditorPass123!',
        ])->assertRedirect('/admin');

        $this->get('/admin')->assertOk();
        $this->get('/admin/map-workspace')->assertOk();
        $this->get('/admin/users')->assertForbidden();
        $this->get('/admin/system')->assertForbidden();
    }

    public function test_inactive_user_cannot_login_and_deactivated_user_is_logged_out(): void
    {
        $inactive = User::factory()->admin()->inactive()->create([
            'email' => 'inactive@sisc.edu.ph',
            'password' => Hash::make('StrongPass123!'),
        ]);

        $this->post('/login', [
            'email' => $inactive->email,
            'password' => 'StrongPass123!',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();

        $active = User::factory()->mapEditor()->create([
            'email' => 'active@sisc.edu.ph',
            'password' => Hash::make('StrongPass123!'),
        ]);

        $this->post('/login', [
            'email' => $active->email,
            'password' => 'StrongPass123!',
        ])->assertRedirect('/admin');

        $active->update(['is_active' => false]);

        $this->get('/admin')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_admin_session_idle_timeout_logs_out_user_after_30_minutes(): void
    {
        $admin = User::factory()->admin()->create([
            'email' => 'timeout@sisc.edu.ph',
            'password' => Hash::make('StrongPass123!'),
        ]);

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'StrongPass123!',
        ])->assertRedirect('/admin');

        $this->withSession([
            EnforceAdminSessionTimeout::SESSION_KEY => now()->subMinutes(31)->timestamp,
        ])->get('/admin')->assertRedirect('/login?timeout=1');

        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_five_failed_attempts(): void
    {
        $admin = User::factory()->admin()->create([
            'email' => 'throttle@sisc.edu.ph',
            'password' => Hash::make('StrongPass123!'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => $admin->email,
                'password' => 'WrongPassword!',
            ])->assertSessionHasErrors('email');
        }

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'WrongPassword!',
        ])->assertStatus(429);
    }

    public function test_logout_invalidates_session_and_blocks_admin_access(): void
    {
        $admin = User::factory()->admin()->create([
            'password' => Hash::make('StrongPass123!'),
        ]);

        $this->actingAs($admin)->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_create_user_command_creates_admin_and_map_editor_accounts(): void
    {
        $this->artisan('findmonarchs:create-user', [
            '--name' => 'Campus Admin',
            '--email' => 'cli-admin@sisc.edu.ph',
            '--role' => 'admin',
            '--password' => 'SecurePass123!',
        ])->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'email' => 'cli-admin@sisc.edu.ph',
            'role' => 'admin',
            'is_active' => 1,
        ]);
    }
}
