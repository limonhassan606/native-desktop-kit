<?php

namespace Limon\NativeDesktopKit;

use Illuminate\Support\Facades\Log;
use Native\Desktop\Client\Client;
use Native\Desktop\Facades\App as NativeApp;
use Throwable;

/**
 * Thin, failure-proof wrappers around the desktop shell. Nothing here ever throws: a settings save must not fail
 * because the shell is unreachable (or because the code runs in a web request, where there is no shell at all).
 */
final class Desktop
{
    /** Running inside the desktop app (not a browser, a web deployment or a plain artisan command). */
    public static function running(): bool
    {
        return (bool) config('nativephp-internal.running');
    }

    /** The installed build, not `native:run`: a login item would otherwise register the bare development Electron. */
    public static function packaged(): bool
    {
        return app()->environment('production');
    }

    /** POST to the desktop shell's local API; false when not running as the desktop app or when the call failed. */
    public static function post(string $endpoint, array $data = []): bool
    {
        if (! self::running()) {
            return false;
        }

        try {
            app(Client::class)->post($endpoint, $data);

            return true;
        } catch (Throwable $e) {
            Log::warning("Desktop shell call {$endpoint} failed: ".$e->getMessage());

            return false;
        }
    }

    /** Closing the main window hides it and keeps the app running behind a tray icon (Open / Quit), or switches that off. */
    public static function syncTray(bool $keepRunning, string $openLabel = 'Open', string $quitLabel = 'Quit', string $tooltip = ''): bool
    {
        return self::post('desktop/behaviour', [
            'closeToTray' => $keepRunning,
            'openLabel' => $openLabel,
            'quitLabel' => $quitLabel,
            'tooltip' => $tooltip !== '' ? $tooltip : (string) config('app.name'),
        ]);
    }

    /** Start the app when the user signs in to the computer (installed builds only). */
    public static function openAtLogin(bool $open): void
    {
        if (self::running() && self::packaged()) {
            self::guard(fn () => NativeApp::openAtLogin($open));
        }
    }

    public static function relaunch(): void
    {
        if (self::running()) {
            self::guard(fn () => NativeApp::relaunch());
        }
    }

    public static function guard(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Log::warning('Desktop shell call failed: '.$e->getMessage());
        }
    }
}
