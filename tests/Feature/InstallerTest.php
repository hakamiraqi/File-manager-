<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\Installer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstallerTest extends TestCase
{
    use RefreshDatabase;

    private bool $hadMarker;

    private ?string $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hadMarker = is_file(Installer::markerPath());
        // The installer writes .env; later tests must not see those values.
        $this->env = is_file(base_path('.env')) ? file_get_contents(base_path('.env')) : null;
    }

    protected function tearDown(): void
    {
        if (! $this->hadMarker) {
            @unlink(Installer::markerPath());
        }
        $this->env === null ? @unlink(base_path('.env')) : file_put_contents(base_path('.env'), $this->env);
        Installer::flush();
        parent::tearDown();
    }

    public function test_an_installed_site_hides_the_installer(): void
    {
        $this->get('/install')->assertNotFound();
    }

    public function test_before_installation_every_page_leads_to_the_installer(): void
    {
        Installer::flush(false);

        $this->get('/login')->assertRedirect('/install');
        $this->getJson('/api/v1/me')->assertStatus(503);
        $this->get('/install?lang=en')->assertOk()->assertSee('PHP '.Installer::MIN_PHP);
    }

    public function test_the_admin_step_needs_the_database_step_first(): void
    {
        Installer::flush(false);

        $this->get('/install/admin')->assertRedirect('/install/database');
    }

    public function test_finishing_creates_the_master_admin_and_marks_the_site_installed(): void
    {
        Installer::flush(false);
        @unlink(Installer::markerPath());

        $this->withSession(['install_database_ready' => true, 'install_locale' => 'en'])
            ->post('/install/admin', [
                'site_name' => 'Acme Archive',
                'name' => 'Jane Admin',
                'email' => 'jane@example.com',
                'password' => 'a-strong-pass-123',
                'password_confirmation' => 'a-strong-pass-123',
                'timezone' => 'Europe/Berlin',
                'currency' => 'EUR',
            ])
            ->assertOk()
            ->assertSee('jane@example.com');

        $admin = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertTrue($admin->is_master_admin);
        $this->assertSame('admin', $admin->role);
        $this->assertSame('Acme Archive', Setting::get('site_name'));
        $this->assertFileExists(Installer::markerPath());
        $this->assertStringContainsString('MASMARI_TIMEZONE=Europe/Berlin', file_get_contents(base_path('.env')));
    }

    public function test_env_values_are_written_and_quoted(): void
    {
        $path = base_path('.env');
        $original = is_file($path) ? file_get_contents($path) : null;

        try {
            Installer::writeEnv(['MASMARI_TEST_PLAIN' => 'abc', 'MASMARI_TEST_SPACE' => 'p@ss word$1']);
            $env = file_get_contents($path);
            $this->assertStringContainsString("MASMARI_TEST_PLAIN=abc\n", $env);
            $this->assertStringContainsString('MASMARI_TEST_SPACE="p@ss word\$1"', $env);

            Installer::writeEnv(['MASMARI_TEST_PLAIN' => 'xyz']);
            $this->assertStringContainsString("MASMARI_TEST_PLAIN=xyz\n", file_get_contents($path));
            $this->assertSame(1, substr_count(file_get_contents($path), 'MASMARI_TEST_PLAIN='));
        } finally {
            $original === null ? @unlink($path) : file_put_contents($path, $original);
        }
    }
}
