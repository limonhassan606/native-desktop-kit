<?php

namespace Limon\NativeDesktopKit\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Limon\NativeDesktopKit\NativeDesktopKitServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [NativeDesktopKitServiceProvider::class];
    }

    /** Pretend to be the desktop app: the shell's local API is faked and every call is recorded. */
    protected function asDesktopApp(): void
    {
        config(['nativephp-internal.running' => true, 'nativephp-internal.api_url' => 'http://native.test/api/']);
        Http::fake();
    }

    protected function assertShellCalled(string $endpoint, ?callable $where = null): void
    {
        Http::assertSent(fn (Request $r) => $r->url() === 'http://native.test/api/'.$endpoint && ($where === null || $where($r)));
    }
}
