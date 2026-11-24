<?php

namespace Limon\NativeDesktopKit\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Compares the PHP extensions your production dependencies require with the ones in the PHP that NativePHP Desktop
 * bundles. A missing one breaks only the feature that needs it, at runtime, on someone else's computer (for example
 * xlsx export needs xmlwriter, which the bundled PHP does not include).
 */
class DoctorCommand extends Command
{
    protected $signature = 'desktop:doctor {--php= : PHP binary to check (default: the one NativePHP unpacks to vendor/nativephp/desktop/resources/build/php)}';

    protected $description = 'Check the PHP bundled with the desktop app against the extensions your dependencies require';

    public function handle(): int
    {
        $php = $this->option('php') ?: $this->bundledPhp();
        if ($php === null || ! is_file($php)) {
            $this->warn('The bundled PHP was not found. Run  php artisan native:run  once (it unpacks PHP), or pass --php=<path>.');

            return self::FAILURE;
        }

        $process = new Process([$php, '-m']);
        $process->run();
        if (! $process->isSuccessful()) {
            $this->error('Could not run '.$php.': '.trim($process->getErrorOutput()));

            return self::FAILURE;
        }
        $bundled = self::parseModules($process->getOutput());
        $required = self::requiredExtensions(base_path('composer.lock'), base_path('composer.json'));

        $missing = array_diff_key($required, array_flip($bundled));
        ksort($missing);

        $version = new Process([$php, '-r', 'echo PHP_VERSION;']);
        $version->run();
        $this->line('Bundled PHP: '.(trim($version->getOutput()) ?: '?').' with '.count($bundled).' extensions.');
        if ($missing === []) {
            $this->info('All '.count($required).' extensions your dependencies require are present.');

            return self::SUCCESS;
        }

        $this->warn(count($missing).' required extension(s) are missing from the desktop app\'s PHP:');
        $this->table(['Extension', 'Needed by'], array_map(fn ($ext, $by) => [$ext, implode(', ', array_slice($by, 0, 4)).(count($by) > 4 ? ' …' : '')], array_keys($missing), $missing));
        $this->line('Features that use them will fail in the desktop app. Provide a fallback (e.g. CSV instead of xlsx, the kit\'s Qr class instead of BaconQrCode\'s SVG back end) or avoid the dependency.');

        return self::FAILURE;
    }

    /** @return list<string> lower-case module names from `php -m` */
    public static function parseModules(string $output): array
    {
        $modules = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && ! str_starts_with($line, '[')) {
                $modules[] = strtolower($line);
            }
        }

        return array_values(array_unique($modules));
    }

    /**
     * Extensions required by the app and its production (non-dev) packages: extension => [who needs it].
     *
     * @return array<string, list<string>>
     */
    public static function requiredExtensions(string $lockFile, string $composerJson): array
    {
        $out = [];
        $add = function (array $require, string $by) use (&$out): void {
            foreach (array_keys($require) as $name) {
                if (str_starts_with($name, 'ext-')) {
                    $out[strtolower(substr($name, 4))][] = $by;
                }
            }
        };

        if (is_file($composerJson)) {
            $add((json_decode((string) file_get_contents($composerJson), true) ?: [])['require'] ?? [], 'your app');
        }
        if (is_file($lockFile)) {
            foreach ((json_decode((string) file_get_contents($lockFile), true) ?: [])['packages'] ?? [] as $package) {
                $add($package['require'] ?? [], (string) ($package['name'] ?? '?'));
            }
        }

        return array_map('array_values', array_map('array_unique', $out));
    }

    private function bundledPhp(): ?string
    {
        $dir = base_path('vendor/nativephp/desktop/resources/build/php');

        foreach (['php.exe', 'php'] as $name) {
            if (is_file("$dir/$name")) {
                return "$dir/$name";
            }
        }

        return null;
    }
}
