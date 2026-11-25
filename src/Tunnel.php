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
        $install = self::installState();

        if ($provider === null) {
            return ['provider' => null, 'running' => false, 'url' => null, 'installed' => $installed, 'install' => $install];
        }

        [$running, $url] = $provider === 'ngrok' ? self::askNgrok() : self::askCloudflared($provider, $state['public_url'] ?? '');

        return ['provider' => $provider, 'running' => $running, 'url' => $url, 'installed' => $installed, 'install' => $install];
    }

    /** Full path of a tunnel program: the configured path, else the first match on PATH or in a usual install folder. */
    public static function binary(string $program): ?string
    {
        $configured = config("native-desktop-kit.tunnel.binaries.{$program}");
        if (is_string($configured) && $configured !== '' && is_file($configured)) {
            return $configured;
        }

        // Usual install folders (a program installed while the app runs is not on its PATH yet); config can replace the list.
        $dirs = config('native-desktop-kit.tunnel.search_dirs');
        $dirs ??= PHP_OS_FAMILY === 'Windows'
            ? [(string) getenv('ProgramFiles').'\\cloudflared', (string) getenv('ProgramFiles(x86)').'\\cloudflared', (string) getenv('LOCALAPPDATA').'\\Microsoft\\WinGet\\Links']
            : ['/usr/local/bin', '/opt/homebrew/bin', '/usr/bin'];

        return self::find($program, $dirs);
    }

    /** First executable called $name on PATH or in $extraDirs. */
    private static function find(string $name, array $extraDirs = []): ?string
    {
        $dirs = array_merge(array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH'))), $extraDirs);

        foreach ($dirs as $dir) {
            foreach ([$name, "{$name}.exe", "{$name}.cmd", "{$name}.bat"] as $file) {
                $path = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$file;
                if (is_file($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * How the tunnel program can be installed on this computer.
     *  winget (Windows) and brew (macOS) are run for the user; Linux and ngrok are copy-and-run / download instructions
     *  because their official routes need sudo or an account.
     *
     * @return array{method: string, cmd: ?list<string>, manual: string} method = winget | brew | manual
     */
    public static function installPlan(string $program = 'cloudflared'): array
    {
        $os = (string) config('native-desktop-kit.tunnel.os', PHP_OS_FAMILY);

        if ($program !== 'cloudflared') {
            return ['method' => 'manual', 'cmd' => null, 'manual' => self::DOWNLOAD[$program] ?? ''];
        }

        if ($os === 'Windows') {
            $winget = self::find('winget');

            return [
                'method' => $winget ? 'winget' : 'manual',
                'cmd' => $winget ? [$winget, 'install', '--id', 'Cloudflare.cloudflared', '-e', '--silent', '--accept-source-agreements', '--accept-package-agreements'] : null,
                'manual' => 'winget install Cloudflare.cloudflared',
            ];
        }

        if ($os === 'Darwin') {
            $brew = self::find('brew', ['/opt/homebrew/bin', '/usr/local/bin']);

            return ['method' => $brew ? 'brew' : 'manual', 'cmd' => $brew ? [$brew, 'install', 'cloudflared'] : null, 'manual' => 'brew install cloudflared'];
        }

        $arch = match (strtolower(php_uname('m'))) {
            'aarch64', 'arm64' => 'arm64',
            'armv7l', 'armv6l', 'arm' => 'arm',
            'i386', 'i686' => '386',
            default => 'amd64',
        };

        return ['method' => 'manual', 'cmd' => null, 'manual' => "curl -L --output cloudflared.deb https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-{$arch}.deb && sudo dpkg -i cloudflared.deb"];
    }

    /**
     * Install cloudflared in the background (the package manager may show its own prompt, e.g. Windows' admin approval).
     * Follow it with status()['install'] and status()['installed']['cloudflared'].
     *
     * @return array{ok: bool, error: ?string}
     */
    public static function install(): array
    {
        if (! Desktop::running()) {
            return self::failure('Installing only works inside the desktop app.');
        }
        if (self::binary('cloudflared') !== null) {
            return ['ok' => true, 'error' => null];
        }
        if (self::installState()['state'] === 'installing') {
            return ['ok' => true, 'error' => null];
        }

        $plan = self::installPlan('cloudflared');
        if ($plan['cmd'] === null) {
            return self::failure('It cannot be installed from here. Run this in a terminal: '.$plan['manual']);
        }

        $dir = dirname(self::installFile());
        @mkdir($dir, 0775, true);
        $exit = self::installExitFile();
        @unlink($exit);

        // A small script keeps quoting simple and records the installer's exit code, so a failure can be reported.
        $windows = DIRECTORY_SEPARATOR === '\\';
        $script = $dir.'/install-cloudflared'.($windows ? '.cmd' : '.sh');
        if ($windows) {
            $line = 'call '.implode(' ', array_map(fn ($a) => '"'.$a.'"', $plan['cmd'])); // call: a .cmd shim must hand control back
            $body = "@echo off\r\n{$line}\r\nif errorlevel 1 (>\"{$exit}\" echo 1) else (>\"{$exit}\" echo 0)\r\n";
            $cmd = ['cmd', '/c', $script];
        } else {
            $line = implode(' ', array_map('escapeshellarg', $plan['cmd']));
            $body = "#!/bin/sh\n{$line}\necho \$? > ".escapeshellarg($exit)."\n";
            $cmd = ['sh', $script];
        }
        file_put_contents($script, $body);
        @file_put_contents(self::installFile(), json_encode(['started_at' => time()]));

        Desktop::guard(fn () => ChildProcess::start($cmd, 'tunnel-installer'));

        return ['ok' => true, 'error' => null];
    }

    /** @return array{state: string, error: ?string} state = idle | installing | failed */
    public static function installState(): array
    {
        if (self::binary('cloudflared') !== null) {
            @unlink(self::installFile());
            @unlink(self::installExitFile());

            return ['state' => 'idle', 'error' => null];
        }

        $started = json_decode((string) @file_get_contents(self::installFile()), true)['started_at'] ?? null;
        if ($started === null) {
            return ['state' => 'idle', 'error' => null];
        }

        $exit = @file_get_contents(self::installExitFile());
        if ($exit !== false) {
            $code = (int) trim($exit);

            return ['state' => 'failed', 'error' => $code === 0
                ? 'The installer finished but cloudflared was not found. Restart the app and try again.'
                : "The installer stopped with code {$code}."];
        }

        return time() - (int) $started > 900
            ? ['state' => 'failed', 'error' => 'The installer did not finish in time.']
            : ['state' => 'installing', 'error' => null];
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

    private static function installFile(): string
    {
        return storage_path('app/native-desktop-kit/installer.json');
    }

    private static function installExitFile(): string
    {
        return storage_path('app/native-desktop-kit/installer.exit');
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
