<?php

namespace Limon\NativeDesktopKit\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Limon\NativeDesktopKit\LanServer;

class LanServerTest extends TestCase
{
    public function test_it_starts_a_listener_on_all_interfaces_and_stops_it(): void
    {
        $this->asDesktopApp();

        LanServer::start(8899);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'child-process/start-php')
            && in_array('0.0.0.0:8899', (array) $r['cmd'], true)
            && $r['alias'] === 'lan-server'
            && $r['persistent'] === true);

        LanServer::stop();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'child-process/stop'));
    }

    public function test_the_default_port_comes_from_config(): void
    {
        $this->asDesktopApp();
        config(['native-desktop-kit.lan.port' => 8123]);

        LanServer::start();

        Http::assertSent(fn (Request $r) => in_array('0.0.0.0:8123', (array) $r['cmd'], true));
        $this->assertSame([], array_filter(LanServer::urls(), fn ($u) => ! str_ends_with($u, ':8123')));
    }

    public function test_the_router_is_a_real_file_that_serves_statics_and_the_front_controller(): void
    {
        $this->assertFileExists(LanServer::router());
        $router = (string) file_get_contents(LanServer::router());
        $this->assertStringContainsString('return false;', $router);       // static files
        $this->assertStringContainsString("'/index.php'", $router);        // front controller
        $this->assertStringContainsString('DOCUMENT_ROOT', $router);       // not tied to one project
    }

    public function test_a_port_in_use_is_detected_by_connecting_not_only_by_binding(): void
    {
        $taken = stream_socket_server('tcp://0.0.0.0:0', $errno, $errstr);
        $port = (int) substr(strrchr((string) stream_socket_get_name($taken, false), ':'), 1);
        try {
            $this->assertTrue(LanServer::portInUse($port));
        } finally {
            fclose($taken);
        }
    }

    public function test_only_private_ipv4_addresses_are_offered(): void
    {
        foreach (['10.0.0.5', '192.168.0.166', '172.16.4.2', '172.31.255.1'] as $ip) {
            $this->assertTrue(LanServer::isPrivate($ip), $ip);
        }
        foreach (['8.8.8.8', '172.32.0.1', '169.254.1.1', '127.0.0.1', '192.169.0.1'] as $ip) {
            $this->assertFalse(LanServer::isPrivate($ip), $ip);
        }
        foreach (LanServer::addresses() as $ip) {
            $this->assertTrue(LanServer::isPrivate($ip));
        }
    }
}
