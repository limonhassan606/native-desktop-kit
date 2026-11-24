<?php

namespace Limon\NativeDesktopKit\Console;

use Illuminate\Console\Command;

/** One-time setup of a project that uses the kit. Safe to run again. */
class InstallCommand extends Command
{
    protected $signature = 'desktop:install {--force : Overwrite the published config and provider}';

    protected $description = 'Set up native-desktop-kit in this project (config, NativeAppServiceProvider, composer hook, Electron patches)';

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        $this->call('vendor:publish', ['--tag' => 'native-desktop-kit-config', '--force' => $force]);

        if (! is_file(app_path('Providers/NativeAppServiceProvider.php')) || $force) {
            $this->call('vendor:publish', ['--tag' => 'native-desktop-kit-provider', '--force' => true]);
        } else {
            $this->line('app/Providers/NativeAppServiceProvider.php already exists; left as it is.');
        }

        $this->addComposerHook();
        $this->call('desktop:patch');

        $this->newLine();
        $this->info('native-desktop-kit is installed. Next:');
        $this->line('  1. php artisan native:install --publish      (publishes the Electron project; then run  php artisan desktop:patch)');
        $this->line('  2. php artisan desktop:doctor                (checks the PHP bundled with the desktop app against your dependencies)');
        $this->line('  3. Bind a BrandingSource to give the window your logo and name (see README).');
        $this->line('  4. For a web host: php vendor/bin/native-desktop-package   (full package)  |  ... update 3+   (live-host update)');

        return self::SUCCESS;
    }

    /** NativePHP re-mirrors nativephp/electron on `composer update`: re-apply the patches right after it. */
    private function addComposerHook(): void
    {
        $path = base_path('composer.json');
        $json = json_decode((string) file_get_contents($path), true);
        if (! is_array($json)) {
            $this->warn('composer.json could not be read; add "@php artisan desktop:patch" to scripts.post-update-cmd yourself.');

            return;
        }

        $hooks = $json['scripts']['post-update-cmd'] ?? [];
        $hooks = is_array($hooks) ? $hooks : [$hooks];
        if (in_array('@php artisan desktop:patch', $hooks, true)) {
            return;
        }

        // It must run after `native:install`, which is what re-mirrors the folder.
        $hooks[] = '@php artisan desktop:patch';
        $json['scripts']['post-update-cmd'] = $hooks;
        file_put_contents($path, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        $this->info('Added "@php artisan desktop:patch" to composer.json scripts.post-update-cmd.');
    }
}
