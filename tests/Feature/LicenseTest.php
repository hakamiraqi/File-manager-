<?php

namespace Tests\Feature;

use App\Models\LicenseActivation;
use App\Models\Setting;
use App\Models\User;
use App\Services\License\LicenseServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LicenseTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = '86781236-23d0-4b3c-7dfa-c1c147e0dece';

    private function fakeEnvato(int $status = 200, string $item = '123'): void
    {
        config(['filenest.license.envato_token' => 'secret', 'filenest.license.envato_item_id' => '123']);
        Http::fake(['api.envato.com/*' => Http::response($status === 200 ? [
            'license' => 'Regular License',
            'supported_until' => '2027-06-01T00:00:00+10:00',
            'buyer' => 'buyer_one',
            'item' => ['id' => (int) $item, 'name' => 'Masmari'],
        ] : ['error' => 404], $status)]);
    }

    public function test_the_server_ties_a_code_to_one_live_domain(): void
    {
        $this->fakeEnvato();

        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => 'https://www.docs.example.com/'])
            ->assertOk()->assertJsonPath('data.buyer', 'buyer_one')->assertJsonPath('data.domain', 'docs.example.com');

        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => 'other.example.org'])
            ->assertStatus(409);

        // Local installs never use up the code.
        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => 'localhost'])->assertOk();
        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => '192.168.1.20'])->assertOk();

        $this->postJson('/api/license/deactivate', ['purchase_code' => self::CODE, 'domain' => 'docs.example.com'])->assertOk();
        $this->assertSame(0, LicenseActivation::count());

        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => 'other.example.org'])->assertOk();
    }

    public function test_the_server_rejects_bad_or_foreign_codes(): void
    {
        $this->fakeEnvato(404);
        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => 'a.example.com'])->assertNotFound();
        $this->postJson('/api/license/activate', ['purchase_code' => 'not-a-code', 'domain' => 'a.example.com'])->assertStatus(422);
    }

    public function test_the_server_rejects_codes_for_another_item(): void
    {
        $this->fakeEnvato(200, '999');
        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => 'a.example.com'])->assertNotFound();
    }

    public function test_the_server_endpoints_are_hidden_without_a_token(): void
    {
        config(['filenest.license.envato_token' => null]);
        $this->postJson('/api/license/activate', ['purchase_code' => self::CODE, 'domain' => 'a.example.com'])->assertNotFound();
    }

    public function test_an_admin_activates_and_removes_the_licence(): void
    {
        config(['filenest.license.server' => 'https://license.example.net']);
        Http::fake(['license.example.net/api/license/activate' => Http::response(['ok' => true, 'message' => 'Activated.', 'data' => [
            'buyer' => 'buyer_one', 'license_type' => 'Regular License', 'supported_until' => '2027-06-01T00:00:00+00:00', 'domain' => 'localhost',
        ]]), 'license.example.net/api/license/deactivate' => Http::response(['ok' => true, 'message' => 'Deactivated.'])]);

        $admin = User::factory()->create(['role' => 'admin', 'is_master_admin' => true]);

        $this->actingAs($admin)->get('/admin/license')->assertOk();
        $this->actingAs($admin)->post('/admin/license', ['purchase_code' => self::CODE])->assertSessionHasNoErrors();
        $this->assertSame(self::CODE, Setting::get('license_code'));
        $this->assertSame('buyer_one', Setting::get('license_buyer'));

        Http::assertSent(fn ($request) => $request['purchase_code'] === self::CODE && $request['domain'] === 'localhost');

        $this->actingAs($admin)->delete('/admin/license')->assertSessionHasNoErrors();
        $this->assertSame('', Setting::get('license_code'));
    }

    public function test_a_failed_activation_shows_the_servers_reason(): void
    {
        config(['filenest.license.server' => 'https://license.example.net']);
        Http::fake(['license.example.net/*' => Http::response(['ok' => false, 'message' => 'This purchase code was not found.'], 404)]);
        $admin = User::factory()->create(['role' => 'admin', 'is_master_admin' => true]);

        $this->actingAs($admin)->post('/admin/license', ['purchase_code' => self::CODE])->assertSessionHasErrors('purchase_code');
        $this->assertNull(Setting::get('license_code'));
    }

    public function test_domains_are_normalised(): void
    {
        $this->assertSame('docs.example.com', LicenseServer::normalizeDomain('HTTPS://www.Docs.Example.com:8443/path'));
        $this->assertTrue(LicenseServer::isLocal('masmari.test'));
        $this->assertTrue(LicenseServer::isLocal('10.0.0.5'));
        $this->assertFalse(LicenseServer::isLocal('84.12.156.172'));
    }
}
