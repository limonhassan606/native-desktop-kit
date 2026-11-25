<?php

namespace Limon\NativeDesktopKit;

use Native\Desktop\Facades\ChildProcess;

/**
 * A second PHP listener bound to the network, running the same app against the same database and storage, so
 * phones, tablets and other PCs on the same network can use the desktop app in a browser.
 * (NativePHP's own embedded server is localhost-only and uses a random port.)
 */
final class LanServer
{
    public const ALIAS = 'lan-server';

    /** @param  string  $host  "0.0.0.0" = reachable from the network; "127.0.0.1" = this computer only (e.g. just for a tunnel) */
    public static function start(?int $port = null, string $host = '0.0.0.0'): void
    {
        $port ??= (int) config('native-desktop-kit.lan.port', 8800);

        Desktop::guard(fn () => ChildProcess::php(
            ['-S', $host.':'.$port, '-t', public_path(), self::router()],
            alias: self::ALIAS,
            persistent: true,
        ));
    }

    public static function stop(): void
    {
        Desktop::guard(fn () => ChildProcess::stop(self::ALIAS));
    }

    /** The router script: NativePHP's bundled app when packaged, else this package's (static files + front controller). */
    public static function router(): string
    {
        $bundle = base_path('build/__nativephp_app_bundle');

        return is_file($bundle) ? $bundle : dirname(__DIR__).'/resources/lan-router.php';
    }

    /** Whether something is already listening on the port (so a new listener could not start there). */
    public static function portInUse(int $port): bool
    {
        // Connecting is the reliable test: on Windows a second bind to a taken port can wrongly succeed (address reuse).
        $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
        if (is_resource($probe)) {
            fclose($probe);

            return true;
        }

        $server = @stream_socket_server('tcp://0.0.0.0:'.$port, $errno, $errstr);
        if ($server === false) {
            return true;
        }
        fclose($server);

        return false;
    }

    /** This computer's private IPv4 addresses, the ones other devices on the same network can reach. */
    public static function addresses(): array
    {
        $found = [];
        foreach ((function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : []) as $name => $iface) {
            if (preg_match('/loopback|virtual|vmware|vbox|vethernet|docker|tailscale|hyper-v|wsl/i', (string) $name)) {
                continue;
            }
            foreach ($iface['unicast'] ?? [] as $addr) {
                $ip = $addr['address'] ?? '';
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && self::isPrivate($ip) && ! str_starts_with($ip, '169.254.')) {
                    $found[] = $ip;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<string> */
    public static function urls(?int $port = null): array
    {
        $port ??= (int) config('native-desktop-kit.lan.port', 8800);

        return array_map(fn ($ip) => "http://{$ip}:{$port}", self::addresses());
    }

    public static function isPrivate(string $ip): bool
    {
        return (bool) preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $ip);
    }
}
