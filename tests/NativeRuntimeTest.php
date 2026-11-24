<?php

namespace Limon\NativeDesktopKit\Tests;

use Limon\NativeDesktopKit\NativeRuntime;
use Native\Desktop\NativeServiceProvider;

/**
 * NativePHP must not exist on a web server: when it is not running as the desktop app, its /_native/api/* endpoints
 * accept anonymous requests. It is loaded only for the desktop app and its own commands.
 */
class NativeRuntimeTest extends TestCase
{
    public function test_a_web_server_never_loads_the_package(): void
    {
        foreach (['fpm-fcgi', 'apache2handler', 'cgi-fcgi', 'litespeed', 'frankenphp'] as $sapi) {
            $this->assertFalse(NativeRuntime::shouldLoadPackage($sapi, null, ['index.php'], 'production'), "web SAPI {$sapi}");
            $this->assertFalse(NativeRuntime::shouldLoadPackage($sapi, 'false', [], 'production'), "web SAPI {$sapi}, flag off");
            $this->assertFalse(NativeRuntime::shouldLoadPackage($sapi, '', [], 'production'), "web SAPI {$sapi}, empty flag");
            $this->assertFalse(NativeRuntime::shouldLoadPackage($sapi, null, ['artisan', 'native:run'], 'production'), "a web request cannot pose as a native command ({$sapi})");
        }
    }

    public function test_the_desktop_apps_own_servers_load_it(): void
    {
        // The shell runs php -S (cli-server) for the window and the network listener, and artisan for the queue worker, with the flag set.
        $this->assertTrue(NativeRuntime::shouldLoadPackage('cli-server', 'true', [], 'production'));
        $this->assertTrue(NativeRuntime::shouldLoadPackage('cli-server', true, [], 'production'));
        $this->assertTrue(NativeRuntime::shouldLoadPackage('cli-server', '1', [], 'production'));
        $this->assertTrue(NativeRuntime::shouldLoadPackage('cli', 'true', ['artisan', 'queue:work'], 'production'));
        $this->assertFalse(NativeRuntime::shouldLoadPackage('cli-server', null, [], 'production'), 'a plain php -S dev server is a web server');
    }

    public function test_only_the_native_commands_load_it_on_the_command_line(): void
    {
        foreach (['native:run', 'native:build', 'native:install', 'native:migrate', 'list', 'help'] as $command) {
            $this->assertTrue(NativeRuntime::shouldLoadPackage('cli', null, ['artisan', $command], 'local'), $command);
        }
    }

    public function test_deploy_commands_never_bake_the_native_routes_into_a_cache(): void
    {
        // `php artisan route:cache` runs in the CLI: if it saw the package, its anonymous /_native routes would be cached
        // and served by the web server even though the package is not loaded there.
        foreach (['route:cache', 'config:cache', 'view:cache', 'event:cache', 'optimize', 'migrate', 'queue:work', 'schedule:run', 'package:discover', 'about'] as $command) {
            $this->assertFalse(NativeRuntime::shouldLoadPackage('cli', null, ['artisan', $command], 'production'), $command);
        }
        $this->assertFalse(NativeRuntime::shouldLoadPackage('cli', null, ['artisan'], 'production'));
    }

    public function test_test_suites_load_it_so_desktop_features_can_be_tested(): void
    {
        $this->assertTrue(NativeRuntime::shouldLoadPackage('cli', null, ['vendor/bin/phpunit'], 'testing'));
    }

    public function test_the_kit_registers_the_package_itself_and_tells_laravel_not_to_discover_it(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertContains('nativephp/desktop', $composer['extra']['laravel']['dont-discover']);

        // In this (testing) process the kit loads it.
        $this->assertTrue($this->app->providerIsLoaded(NativeServiceProvider::class));
    }
}
