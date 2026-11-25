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
        config(['native-desktop-kit.tunnel.binaries' => ['cloudflared' => null, 'ngrok' => null]]);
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
}
