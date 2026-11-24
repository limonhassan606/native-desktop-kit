<?php

namespace Limon\NativeDesktopKit;

use Illuminate\Support\ServiceProvider;
use Limon\NativeDesktopKit\Branding\BrandingSource;
use Limon\NativeDesktopKit\Branding\ConfigBranding;
use Limon\NativeDesktopKit\Console\DoctorCommand;
use Limon\NativeDesktopKit\Console\InstallCommand;
use Limon\NativeDesktopKit\Console\PatchCommand;
use Native\Desktop\NativeServiceProvider;

/**
 * Safe on a web server: it registers no routes and no middleware. Its main job is to load NativePHP only where it
 * belongs (see NativeRuntime), which is why composer.json tells Laravel not to auto-discover nativephp/desktop.
 */
class NativeDesktopKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/native-desktop-kit.php', 'native-desktop-kit');

        // Default identity; an app binds its own BrandingSource (it registers after this provider, so its binding wins).
        $this->app->bindIf(BrandingSource::class, ConfigBranding::class);

        if (NativeRuntime::shouldLoadPackage()) {
            $this->app->register(NativeServiceProvider::class);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, PatchCommand::class, DoctorCommand::class]);

            $this->publishes([__DIR__.'/../config/native-desktop-kit.php' => config_path('native-desktop-kit.php')], 'native-desktop-kit-config');
            $this->publishes([__DIR__.'/../stubs/NativeAppServiceProvider.stub' => app_path('Providers/NativeAppServiceProvider.php')], 'native-desktop-kit-provider');
        }
    }
}
