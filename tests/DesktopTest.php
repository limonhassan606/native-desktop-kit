<?php

namespace Limon\NativeDesktopKit\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Limon\NativeDesktopKit\Desktop;

class DesktopTest extends TestCase
{
    public function test_nothing_is_sent_outside_the_desktop_app(): void
    {
        Http::fake();

        $this->assertFalse(Desktop::running());
        $this->assertFalse(Desktop::post('window/title', ['id' => 'main', 'title' => 'x']));
        $this->assertFalse(Desktop::syncTray(true));
        Desktop::openAtLogin(true);
        Desktop::relaunch();

        Http::assertNothingSent();
    }

    public function test_the_tray_is_switched_on_and_off_through_the_shell(): void
    {
        $this->asDesktopApp();

        $this->assertTrue(Desktop::syncTray(true, 'Open Acme', 'Quit', 'Acme'));
        $this->assertShellCalled('desktop/behaviour', fn (Request $r) => $r['closeToTray'] === true && $r['openLabel'] === 'Open Acme' && $r['tooltip'] === 'Acme');

        Desktop::syncTray(false);
        $this->assertShellCalled('desktop/behaviour', fn (Request $r) => $r['closeToTray'] === false && $r['tooltip'] === config('app.name'));
    }

    public function test_a_login_item_is_only_registered_by_an_installed_build(): void
    {
        $this->asDesktopApp();

        $this->assertFalse(Desktop::packaged(), 'tests run as "testing", not "production"');
        Desktop::openAtLogin(true);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'open-at-login'));
    }

    public function test_an_installed_build_registers_the_login_item(): void
    {
        $this->asDesktopApp();
        $this->app['env'] = 'production';

        Desktop::openAtLogin(true);

        $this->assertShellCalled('app/open-at-login', fn (Request $r) => $r['open'] === true);
    }

    public function test_relaunch_goes_through_the_shell(): void
    {
        $this->asDesktopApp();

        Desktop::relaunch();

        $this->assertShellCalled('app/relaunch');
    }
}
