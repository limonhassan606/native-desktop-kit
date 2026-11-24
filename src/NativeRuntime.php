<?php

namespace Limon\NativeDesktopKit;

use Native\Desktop\NativeServiceProvider;

/**
 * Decides whether the NativePHP package is loaded at all.
 *
 * NativePHP is only needed by the desktop app (its window, tray and child-process plumbing) and by its own artisan
 * commands (`native:run`, `native:build`...). On a web server it must not exist: when it is not running as the desktop
 * app, its `/_native/api/events` and `/_native/api/booted` endpoints answer anyone, without a login.
 *
 * This package therefore tells Laravel not to auto-discover NativePHP (`dont-discover` in composer.json) and registers it
 * itself, only when this returns true. "Any artisan command" is deliberately not enough: `php artisan route:cache`, a
 * standard deploy step, would save NativePHP's routes into the route cache and the web server would then serve them.
 */
final class NativeRuntime
{
    /** artisan commands that may see NativePHP (everything else, e.g. route:cache, optimize, queue:work, never does). */
    private const CLI_COMMANDS = ['list', 'help'];

    /**
     * @param  string|null  $sapi  PHP SAPI; defaults to the current one ('cli' = artisan/cron, 'cli-server' = php -S, 'fpm-fcgi'/'apache2handler' = web)
     * @param  mixed  $running  NATIVEPHP_RUNNING (set by the desktop shell for its own PHP processes); defaults to the environment
     * @param  list<string>|null  $argv  the command line; defaults to the current one
     * @param  string|null  $appEnv  APP_ENV; defaults to the environment (test suites run as "testing")
     */
    public static function shouldLoadPackage(?string $sapi = null, mixed $running = null, ?array $argv = null, ?string $appEnv = null): bool
    {
        if (! class_exists(NativeServiceProvider::class)) {
            return false; // not installed (e.g. a server build without it)
        }

        if (filter_var($running ?? self::env('NATIVEPHP_RUNNING'), FILTER_VALIDATE_BOOLEAN)) {
            return true; // the desktop app's own PHP processes (window server, network listener, queue worker)
        }

        if (($sapi ?? PHP_SAPI) !== 'cli') {
            return false; // a web server
        }

        $command = (string) (($argv ?? $_SERVER['argv'] ?? [])[1] ?? '');

        return str_starts_with($command, 'native:')
            || in_array($command, self::CLI_COMMANDS, true)
            || ($appEnv ?? (string) self::env('APP_ENV')) === 'testing';
    }

    private static function env(string $key): mixed
    {
        return function_exists('env') ? env($key) : (getenv($key) === false ? null : getenv($key));
    }
}
