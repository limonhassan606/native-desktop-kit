<?php

namespace Limon\NativeDesktopKit;

use Illuminate\Support\Facades\Http;
use Native\Desktop\Facades\ChildProcess;
use Throwable;

/**
 * Remote access: publishes the app's network listener (see LanServer) on a public https address through a tunnel
 * program that runs next to the desktop app, so the app can be opened from outside the local network.
 *
 *  - cloudflare       "quick" tunnel: no account, random https://xxxx.trycloudflare.com address, changes on every start
 *  - cloudflare_token a named Cloudflare tunnel (token from the Zero Trust dashboard): a fixed address on your own domain
 *  - ngrok            ngrok agent (auth token required; a reserved domain is optional)
 *
 * The tunnel programs themselves (cloudflared / ngrok) are not bundled: install them once, or point the config at them.
 * Nothing here throws; an unavailable program or an unreachable shell is reported through status().
 */
final class Tunnel
{
    public const ALIAS = 'remote-tunnel';

    public const PROVIDERS = ['cloudflare', 'cloudflare_token', 'ngrok'];

    /** Program each provider needs. */
    private const PROGRAM = ['cloudflare' => 'cloudflared', 'cloudflare_token' => 'cloudflared', 'ngrok' => 'ngrok'];

    /** Where to get each program (shown when it is missing). */
    public const DOWNLOAD = [
        'cloudflared' => 'https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/',
        'ngrok' => 'https://ngrok.com/download',
    ];

    /**
     * @param  array{token?: ?string, domain?: ?string, public_url?: ?string}  $options
     *                                                                                  token  = Cloudflare tunnel token / ngrok auth token; domain = reserved ngrok domain;
     *                                                                                  public_url = the hostname configured for a named Cloudflare tunnel (it is not discoverable)
     * @return array{ok: bool, error: ?string}
     */
    public static function start(string $provider, int $port, array $options = []): array
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return self::failure("Unknown provider \"{$provider}\".");
        }
        if (! Desktop::running()) {
            return self::failure('Remote access only works inside the desktop app.');
        }

        $program = self::PROGRAM[$provider];
        $binary = self::binary($program);
        if ($binary === null) {
            return self::failure("{$program} is not installed (".self::DOWNLOAD[$program].').');
        }

        $token = trim((string) ($options['token'] ?? ''));
        if (in_array($provider, ['cloudflare_token', 'ngrok'], true) && $token === '') {
            return self::failure($provider === 'ngrok' ? 'An ngrok auth token is required.' : 'A Cloudflare tunnel token is required.');
        }

        [$cmd, $env] = self::command($provider, $binary, $port, $token, trim((string) ($options['domain'] ?? '')));

        self::stop();
        self::remember(['provider' => $provider, 'public_url' => trim((string) ($options['public_url'] ?? ''))]);
        Desktop::guard(fn () => ChildProcess::start($cmd, self::ALIAS, env: $env, persistent: true));

        return ['ok' => true, 'error' => null];
    }

    public static function stop(): void
    {
        Desktop::guard(fn () => ChildProcess::stop(self::ALIAS));
        @unlink(self::stateFile());
    }

    /**
     * @return array{provider: ?string, running: bool, url: ?string, installed: array<string, bool>}
     *                                                                                               running = the tunnel program answers; url = its public address once it has one (can take a few seconds)
     */
    public static function status(): array
    {
        $state = self::recall();
        $provider = $state['provider'] ?? null;
        $installed = ['cloudflared' => self::binary('cloudflared') !== null, 'ngrok' => self::binary('ngrok') !== null];

        if ($provider === null) {
            return ['provider' => null, 'running' => false, 'url' => null, 'installed' => $installed];
        }

        [$running, $url] = $provider === 'ngrok' ? self::askNgrok() : self::askCloudflared($provider, $state['public_url'] ?? '');

        return ['provider' => $provider, 'running' => $running, 'url' => $url, 'installed' => $installed];
    }

    /** Full path of a tunnel program: the configured path, else the first match on PATH or in a usual install folder. */
    public static function binary(string $program): ?string
    {
        $configured = config("native-desktop-kit.tunnel.binaries.{$program}");
        if (is_string($configured) && $configured !== '' && is_file($configured)) {
            return $configured;
        }

        $names = PHP_OS_FAMILY === 'Windows' ? ["{$program}.exe", "{$program}.cmd", "{$program}.bat"] : [$program];
        $dirs = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
        $dirs = array_merge($dirs, PHP_OS_FAMILY === 'Windows'
            ? [(string) getenv('ProgramFiles').'\\cloudflared', (string) getenv('ProgramFiles(x86)').'\\cloudflared', (string) getenv('LOCALAPPDATA').'\\Microsoft\\WinGet\\Links']
            : ['/usr/local/bin', '/opt/homebrew/bin', '/usr/bin']);

        foreach ($dirs as $dir) {
            foreach ($names as $name) {
                $path = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$name;
                if (is_file($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * @return array{0: list<string>, 1: array<string, string>} command line and environment. Secrets travel in the
     *                                                          environment, not on the command line (which any program on the computer can read).
     */
    public static function command(string $provider, string $binary, int $port, string $token = '', string $domain = ''): array
    {
        $target = 'http://127.0.0.1:'.$port;

        if ($provider === 'ngrok') {
            $cmd = [$binary, 'http', $target, '--log=false'];
            if ($domain !== '') {
                $cmd[] = '--url='.$domain;
            }

            return [$cmd, ['NGROK_AUTHTOKEN' => $token]];
        }

        $metrics = '127.0.0.1:'.self::metricsPort();
        $base = [$binary, 'tunnel', '--no-autoupdate', '--metrics', $metrics];

        return $provider === 'cloudflare_token'
            ? [[...$base, 'run'], ['TUNNEL_TOKEN' => $token]]
            : [[...$base, '--url', $target], []];
    }

    public static function metricsPort(): int
    {
        return (int) config('native-desktop-kit.tunnel.cloudflared_metrics_port', 49312);
    }

    public static function ngrokApi(): string
    {
        return rtrim((string) config('native-desktop-kit.tunnel.ngrok_api', 'http://127.0.0.1:4040'), '/');
    }

    /** @return array{0: bool, 1: ?string} */
    private static function askCloudflared(string $provider, string $publicUrl): array
    {
        $base = 'http://127.0.0.1:'.self::metricsPort();

        try {
            if ($provider === 'cloudflare') {
                $host = Http::timeout(2)->get($base.'/quicktunnel')->json('hostname');

                return [true, is_string($host) && $host !== '' ? 'https://'.$host : null];
            }

            $ready = Http::timeout(2)->get($base.'/ready');

            return [true, $ready->successful() && $publicUrl !== '' ? self::asUrl($publicUrl) : null];
        } catch (Throwable) {
            return [false, null];
        }
    }

    /** @return array{0: bool, 1: ?string} */
    private static function askNgrok(): array
    {
        try {
            $tunnels = Http::timeout(2)->get(self::ngrokApi().'/api/tunnels')->json('tunnels') ?? [];
            foreach ($tunnels as $t) {
                if (str_starts_with((string) ($t['public_url'] ?? ''), 'https://')) {
                    return [true, $t['public_url']];
                }
            }

            return [true, null];
        } catch (Throwable) {
            return [false, null];
        }
    }

    private static function asUrl(string $hostOrUrl): string
    {
        return preg_match('#^https?://#i', $hostOrUrl) ? $hostOrUrl : 'https://'.$hostOrUrl;
    }

    /** @return array{ok: false, error: string} */
    private static function failure(string $message): array
    {
        return ['ok' => false, 'error' => $message];
    }

    private static function stateFile(): string
    {
        return storage_path('app/native-desktop-kit/tunnel.json');
    }

    private static function remember(array $state): void
    {
        @mkdir(dirname(self::stateFile()), 0775, true);
        @file_put_contents(self::stateFile(), json_encode($state));
    }

    private static function recall(): array
    {
        $raw = @file_get_contents(self::stateFile());

        return is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }
}
