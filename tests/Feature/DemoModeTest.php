<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_login_page_shows_the_demo_account_only_on_the_demo(): void
    {
        $this->get('/login')->assertInertia(fn ($page) => $page->where('demo', null));

        config(['filenest.demo.enabled' => true, 'filenest.demo.email' => 'admin@demo.test', 'filenest.demo.password' => 'demo1234']);
        $this->get('/login')->assertInertia(fn ($page) => $page->where('demo.email', 'admin@demo.test'));
    }

    public function test_the_demo_blocks_settings_that_could_lock_visitors_out(): void
    {
        config(['filenest.demo.enabled' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_master_admin' => true]);
        Setting::setMany(['site_name' => 'Before']);

        $this->actingAs($admin)->from('/admin/settings')
            ->post('/admin/settings', ['site_name' => 'Hacked'])
            ->assertRedirect('/admin/settings')
            ->assertSessionHas('error');
        $this->assertSame('Before', Setting::get('site_name'));

        $this->actingAs($admin)->from('/profile')
            ->put('/password', ['current_password' => 'password', 'password' => 'x', 'password_confirmation' => 'x'])
            ->assertSessionHas('error');

        // Ordinary work still goes through.
        $this->actingAs($admin)->post('/folders', ['name' => 'Try me'])->assertSessionMissing('error');
    }

    public function test_the_demo_reset_refuses_to_run_outside_the_demo(): void
    {
        $this->artisan('masmari:demo-reset', ['--force' => true])->assertFailed();
    }
}
