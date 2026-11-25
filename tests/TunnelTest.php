<?php

namespace Limon\NativeDesktopKit\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Limon\NativeDesktopKit\LanServer;
use Limon\NativeDesktopKit\Tunnel;

class TunnelTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/ndk-tunnel-'.uniqid();
        mkdir($this->dir);
        config(['native-desktop-kit.tunnel.binaries' => ['cloudflared' => null, 'ngrok' => null], 'native-desktop-kit.tunnel.search_dirs' => []]);
        @unlink(storage_path('app/native-desktop-kit/tunnel.json'));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
        @unlink(storage_path('app/native-desktop-kit/tunnel.json'));
        parent::tearDown();
    }

    private function fakeProgram(string $name): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, '#!/bin/sh');
        config(["native-desktop-kit.tunnel.binaries.{$name}" => $path]);

        return $path;
    }

    /** Replace the catch-all fake of asDesktopApp(): the first matching stub wins, so a new one must start clean. */
    private function freshHttp(array|callable $stubs): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake($stubs);
    }

    public function test_it_refuses_to_start_when_the_program_is_not_installed(): void
    {
        $this->asDesktopApp();
        // Nothing configured and (on any sane CI) nothing on PATH.
        config(['native-desktop-kit.tunnel.binaries' => ['cloudflared' => '/nope/cloudflared', 'ngrok' => '/nope/ngrok']]);
        putenv('PATH='.$this->dir);

        $result = Tunnel::start('cloudflare', 8800);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('cloudflared is not installed', $result['error']);
        Http::assertNothingSent();
    }

    public function test_it_only_runs_inside_the_desktop_app(): void
    {
        $this->fakeProgram('cloudflared');

        $result = Tunnel::start('cloudflare', 8800);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('desktop app', $result['error']);
    }

    public function test_it_rejects_unknown_providers_and_missing_tokens(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');
        $this->fakeProgram('ngrok');

        $this->assertFalse(Tunnel::start('bogus', 8800)['ok']);
        $this->assertStringContainsString('token', Tunnel::start('cloudflare_token', 8800)['error']);
        $this->assertStringContainsString('auth token', Tunnel::start('ngrok', 8800)['error']);
        Http::assertNothingSent();
    }

    public function test_a_quick_cloudflare_tunnel_points_at_the_local_listener(): void
    {
        $this->asDesktopApp();
        $bin = $this->fakeProgram('cloudflared');

        $this->assertTrue(Tunnel::start('cloudflare', 8800)['ok']);

        $this->assertShellCalled('child-process/start', function (Request $r) use ($bin) {
            return $r['alias'] === 'remote-tunnel'
                && $r['persistent'] === true
                && $r['cmd'][0] === $bin
                && in_array('--url', $r['cmd'], true)
                && in_array('http://127.0.0.1:8800', $r['cmd'], true)
                && in_array('127.0.0.1:'.Tunnel::metricsPort(), $r['cmd'], true);
        });
    }

    public function test_secrets_travel_in_the_environment_not_on_the_command_line(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');
        $this->fakeProgram('ngrok');

        Tunnel::start('cloudflare_token', 8800, ['token' => 'cf-secret']);
        $this->assertShellCalled('child-process/start', fn (Request $r) => $r['env'] === ['TUNNEL_TOKEN' => 'cf-secret'] && ! str_contains(implode(' ', $r['cmd']), 'cf-secret'));

        Tunnel::start('ngrok', 8800, ['token' => 'ng-secret', 'domain' => 'my.ngrok.app']);
        $this->assertShellCalled('child-process/start', fn (Request $r) => $r['env'] === ['NGROK_AUTHTOKEN' => 'ng-secret']
            && in_array('--url=my.ngrok.app', $r['cmd'], true)
            && ! str_contains(implode(' ', $r['cmd']), 'ng-secret'));
    }

    public function test_starting_replaces_a_running_tunnel(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');

        Tunnel::start('cloudflare', 8800);

        $this->assertShellCalled('child-process/stop');
    }

    public function test_status_reads_the_quick_tunnel_address_from_cloudflared(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');
        Tunnel::start('cloudflare', 8800);
        $this->freshHttp(['127.0.0.1:'.Tunnel::metricsPort().'/quicktunnel' => Http::response(['hostname' => 'blue-sky.trycloudflare.com'])]);

        $status = Tunnel::status();

        $this->assertSame('cloudflare', $status['provider']);
        $this->assertTrue($status['running']);
        $this->assertSame('https://blue-sky.trycloudflare.com', $status['url']);
        $this->assertTrue($status['installed']['cloudflared']);
    }

    public function test_status_reads_the_ngrok_address_from_its_local_api(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('ngrok');
        Tunnel::start('ngrok', 8800, ['token' => 'x']);
        $this->freshHttp(['127.0.0.1:4040/api/tunnels' => Http::response(['tunnels' => [
            ['public_url' => 'http://abc.ngrok.app'], ['public_url' => 'https://abc.ngrok.app'],
        ]])]);

        $status = Tunnel::status();

        $this->assertTrue($status['running']);
        $this->assertSame('https://abc.ngrok.app', $status['url']);
    }

    public function test_a_named_cloudflare_tunnel_shows_the_hostname_you_configured_once_it_is_ready(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');
        Tunnel::start('cloudflare_token', 8800, ['token' => 't', 'public_url' => 'garage.example.com']);
        $this->freshHttp(['127.0.0.1:'.Tunnel::metricsPort().'/ready' => Http::response('', 200)]);

        $this->assertSame('https://garage.example.com', Tunnel::status()['url']);
    }

    public function test_status_says_not_running_when_the_program_does_not_answer(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');
        Tunnel::start('cloudflare', 8800);
        $this->freshHttp(fn () => throw new \Illuminate\Http\Client\ConnectionException('refused'));

        $status = Tunnel::status();

        $this->assertFalse($status['running']);
        $this->assertNull($status['url']);
    }

    public function test_stop_forgets_the_tunnel(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');
        Tunnel::start('cloudflare', 8800);

        Tunnel::stop();

        $this->assertNull(Tunnel::status()['provider']);
    }

    public function test_the_listener_can_be_kept_on_this_computer_only(): void
    {
        $this->asDesktopApp();

        LanServer::start(8801, '127.0.0.1');

        $this->assertShellCalled('child-process/start-php', fn (Request $r) => in_array('127.0.0.1:8801', (array) $r['cmd'], true));
    }
    private function installerFiles(): array
    {
        return array_map(fn ($f) => storage_path('app/native-desktop-kit/'.$f), ['installer.json', 'installer.exit', 'install-cloudflared.cmd', 'install-cloudflared.sh']);
    }

    private function cleanInstaller(): void
    {
        foreach ($this->installerFiles() as $f) {
            @unlink($f);
        }
    }

    /** A PATH that holds only the given fake programs. */
    private function pathWith(string ...$programs): void
    {
        foreach ($programs as $p) {
            file_put_contents($this->dir.'/'.$p, '#!/bin/sh');
        }
        putenv('PATH='.$this->dir);
    }

    public function test_windows_installs_through_winget_and_macos_through_brew(): void
    {
        $this->pathWith('winget', 'brew');
        config(['native-desktop-kit.tunnel.os' => 'Windows']);
        $plan = Tunnel::installPlan();
        $this->assertSame('winget', $plan['method']);
        $this->assertSame(['install', '--id', 'Cloudflare.cloudflared', '-e', '--silent', '--accept-source-agreements', '--accept-package-agreements'], array_slice($plan['cmd'], 1));

        config(['native-desktop-kit.tunnel.os' => 'Darwin']);
        $plan = Tunnel::installPlan();
        $this->assertSame('brew', $plan['method']);
        $this->assertSame(['install', 'cloudflared'], array_slice($plan['cmd'], 1));
    }

    public function test_without_the_package_manager_or_on_linux_the_command_is_given_to_copy(): void
    {
        $this->pathWith(); // nothing available
        config(['native-desktop-kit.tunnel.os' => 'Windows']);
        $this->assertSame(['manual', null, 'winget install Cloudflare.cloudflared'], array_values(Tunnel::installPlan()));

        config(['native-desktop-kit.tunnel.os' => 'Darwin']);
        $this->assertSame('brew install cloudflared', Tunnel::installPlan()['manual']);

        config(['native-desktop-kit.tunnel.os' => 'Linux']);
        $plan = Tunnel::installPlan();
        $this->assertSame('manual', $plan['method']);
        $this->assertNull($plan['cmd']);
        $this->assertMatchesRegularExpression('#^curl -L --output cloudflared\.deb https://github\.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-(amd64|arm64|arm|386)\.deb && sudo dpkg -i cloudflared\.deb$#', $plan['manual']);

        $this->assertSame('manual', Tunnel::installPlan('ngrok')['method']);
        $this->assertStringContainsString('ngrok.com', Tunnel::installPlan('ngrok')['manual']);
    }

    public function test_install_runs_the_package_manager_in_the_background_and_reports_progress(): void
    {
        $this->asDesktopApp();
        $this->cleanInstaller();
        $this->pathWith('winget');
        config(['native-desktop-kit.tunnel.os' => 'Windows']);

        $this->assertTrue(Tunnel::install()['ok']);

        $this->assertShellCalled('child-process/start', fn (Request $r) => $r['alias'] === 'tunnel-installer' && $r['persistent'] === false);
        $script = (string) file_get_contents(collect($this->installerFiles())->first(fn ($f) => str_contains($f, 'install-cloudflared') && is_file($f)));
        $this->assertStringContainsString('Cloudflare.cloudflared', $script);
        $this->assertSame('installing', Tunnel::status()['install']['state']);

        // A second click while it runs does not start another one.
        Http::fake();
        Tunnel::install();
        Http::assertNothingSent();
        $this->cleanInstaller();
    }

    public function test_a_failed_or_stuck_install_is_reported(): void
    {
        $this->pathWith();
        $this->cleanInstaller();
        @mkdir(storage_path('app/native-desktop-kit'), 0775, true);

        file_put_contents(storage_path('app/native-desktop-kit/installer.json'), json_encode(['started_at' => time()]));
        file_put_contents(storage_path('app/native-desktop-kit/installer.exit'), "1 \n");
        $state = Tunnel::installState();
        $this->assertSame('failed', $state['state']);
        $this->assertStringContainsString('code 1', $state['error']);

        file_put_contents(storage_path('app/native-desktop-kit/installer.exit'), '0');
        $this->assertStringContainsString('not found', Tunnel::installState()['error']);

        @unlink(storage_path('app/native-desktop-kit/installer.exit'));
        file_put_contents(storage_path('app/native-desktop-kit/installer.json'), json_encode(['started_at' => time() - 1000]));
        $this->assertSame('failed', Tunnel::installState()['state']);
        $this->cleanInstaller();
    }

    public function test_once_the_program_exists_the_install_state_is_cleared(): void
    {
        $this->cleanInstaller();
        file_put_contents(storage_path('app/native-desktop-kit/installer.json'), json_encode(['started_at' => time()]));
        $this->fakeProgram('cloudflared');

        $this->assertSame('idle', Tunnel::installState()['state']);
        $this->assertFileDoesNotExist(storage_path('app/native-desktop-kit/installer.json'));
    }

    public function test_install_does_nothing_when_installed_and_explains_when_it_cannot(): void
    {
        $this->asDesktopApp();
        $this->fakeProgram('cloudflared');
        $this->assertTrue(Tunnel::install()['ok']);
        Http::assertNothingSent();

        @unlink($this->dir.'/cloudflared'); // the fake program lives on the test PATH
        config(['native-desktop-kit.tunnel.binaries.cloudflared' => null, 'native-desktop-kit.tunnel.os' => 'Linux']);
        $this->pathWith();
        $result = Tunnel::install();
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('dpkg -i cloudflared.deb', $result['error']);
    }
}
