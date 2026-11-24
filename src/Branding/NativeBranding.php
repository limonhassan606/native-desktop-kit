<?php

namespace Limon\NativeDesktopKit\Branding;

use Illuminate\Support\Facades\Log;
use Limon\NativeDesktopKit\Desktop;
use Throwable;

/**
 * Keeps the desktop app's window chrome in step with the app's branding: the logo becomes the icon of every window
 * (title bar, taskbar, sub-windows opened by the page) and the name becomes the main window's title.
 * A no-op in a browser or web deployment. Needs the runtime /window/icon route that `desktop:patch` adds to the
 * published Electron project.
 */
final class NativeBranding
{
    /** Push the current logo and name to the open desktop windows. Never throws: branding must not break a save. */
    public static function sync(): void
    {
        if (! Desktop::running()) {
            return;
        }

        $source = app(BrandingSource::class);

        if ($icon = self::iconPath($source)) {
            Desktop::post('window/icon', ['path' => $icon]);
            Desktop::post('desktop/refresh-tray'); // the tray icon (when "keep running in the tray" is on) follows the logo too
        }
        Desktop::post('window/title', ['id' => config('native-desktop-kit.window_id', 'main'), 'title' => $source->name()]);
    }

    /** Absolute path of a square PNG for the window icon: the logo when there is one, else the configured default (or null). */
    public static function iconPath(?BrandingSource $source = null): ?string
    {
        $source ??= app(BrandingSource::class);
        $default = config('native-desktop-kit.default_icon');
        $default = is_string($default) && is_file($default) ? $default : null;

        $logo = $source->logoContents();
        if ($logo === null || $logo === '' || ! function_exists('imagecreatefromstring')) {
            return $default;
        }

        try {
            $size = max(16, (int) config('native-desktop-kit.icon_size', 256));
            $image = @imagecreatefromstring($logo);
            if ($image === false) {
                return $default;
            }

            $w = imagesx($image);
            $h = imagesy($image);
            $scale = min($size / $w, $size / $h);
            $dw = max(1, (int) round($w * $scale));
            $dh = max(1, (int) round($h * $scale));

            // Transparent square canvas with the logo centred, so wide or tall logos are not stretched.
            $canvas = imagecreatetruecolor($size, $size);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
            imagealphablending($canvas, true);
            imagecopyresampled($canvas, $image, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $w, $h);

            ob_start();
            imagepng($canvas);
            $png = (string) ob_get_clean();

            $dir = storage_path('app/native-desktop-kit');
            is_dir($dir) || @mkdir($dir, 0775, true);
            $path = $dir.DIRECTORY_SEPARATOR.'app-icon.png';
            file_put_contents($path, $png);

            return $path;
        } catch (Throwable $e) {
            Log::warning('Could not build the desktop icon from the logo: '.$e->getMessage());

            return $default;
        }
    }
}
