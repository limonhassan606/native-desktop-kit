<?php

namespace Limon\NativeDesktopKit\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Limon\NativeDesktopKit\Branding\BrandingSource;
use Limon\NativeDesktopKit\Branding\ConfigBranding;
use Limon\NativeDesktopKit\Branding\NativeBranding;

/** The desktop window's icon and title follow the app's branding. */
class BrandingTest extends TestCase
{
    private string $defaultIcon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->defaultIcon = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ndk-default-icon.png';
        file_put_contents($this->defaultIcon, $this->png(64, 64));
        config(['native-desktop-kit.default_icon' => $this->defaultIcon]);
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 0, 150, 136));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function useBranding(string $name, ?string $logo): void
    {
        $this->app->bind(BrandingSource::class, fn () => new class($name, $logo) implements BrandingSource
        {
            public function __construct(private string $n, private ?string $l) {}

            public function name(): string
            {
                return $this->n;
            }

            public function logoContents(): ?string
            {
                return $this->l;
            }
        });
    }

    public function test_the_default_branding_is_the_app_name_without_a_logo(): void
    {
        $this->assertInstanceOf(ConfigBranding::class, $this->app->make(BrandingSource::class));
        $this->assertSame(config('app.name'), $this->app->make(BrandingSource::class)->name());
        $this->assertNull($this->app->make(BrandingSource::class)->logoContents());
    }

    public function test_an_app_can_replace_the_branding_source(): void
    {
        $this->useBranding('Acme Garage', null);

        $this->assertSame('Acme Garage', $this->app->make(BrandingSource::class)->name());
    }

    public function test_without_a_logo_the_configured_default_icon_is_used(): void
    {
        $this->useBranding('Acme', null);

        $this->assertSame($this->defaultIcon, NativeBranding::iconPath());
    }

    public function test_no_default_and_no_logo_means_no_icon_is_pushed(): void
    {
        config(['native-desktop-kit.default_icon' => null]);
        $this->useBranding('Acme', null);

        $this->assertNull(NativeBranding::iconPath());
    }

    public function test_a_wide_logo_becomes_a_centred_square_png_icon(): void
    {
        $this->useBranding('Acme', $this->png(400, 160));

        $path = NativeBranding::iconPath();

        $this->assertFileExists($path);
        $this->assertNotSame($this->defaultIcon, $path);
        [$w, $h, $type] = getimagesize($path);
        $this->assertSame([256, 256, IMAGETYPE_PNG], [$w, $h, $type]);

        // Letterboxed, not stretched: the corner is transparent padding, the middle is the logo colour.
        $img = imagecreatefrompng($path);
        $this->assertSame(127, (imagecolorat($img, 2, 2) >> 24) & 0x7F, 'corner is fully transparent');
        $this->assertSame(0, (imagecolorat($img, 128, 128) >> 24) & 0x7F, 'centre is opaque');
    }

    public function test_the_icon_size_is_configurable(): void
    {
        config(['native-desktop-kit.icon_size' => 128]);
        $this->useBranding('Acme', $this->png(300, 300));

        $this->assertSame([128, 128], array_slice(getimagesize(NativeBranding::iconPath()), 0, 2));
    }

    public function test_an_unreadable_logo_falls_back_to_the_default_icon(): void
    {
        $this->useBranding('Acme', 'not an image');

        $this->assertSame($this->defaultIcon, NativeBranding::iconPath());
    }

    public function test_sync_does_nothing_outside_the_desktop_app(): void
    {
        Http::fake();
        $this->useBranding('Acme', $this->png(100, 100));

        NativeBranding::sync();

        Http::assertNothingSent();
    }

    public function test_sync_pushes_icon_tray_icon_and_title_to_the_desktop_windows(): void
    {
        $this->asDesktopApp();
        $this->useBranding('Acme Garage', $this->png(100, 100));

        NativeBranding::sync();

        $this->assertShellCalled('window/icon', fn ($r) => is_file($r['path']));
        $this->assertShellCalled('desktop/refresh-tray');
        $this->assertShellCalled('window/title', fn ($r) => $r['id'] === 'main' && $r['title'] === 'Acme Garage');
    }

    public function test_the_window_id_is_configurable(): void
    {
        $this->asDesktopApp();
        config(['native-desktop-kit.window_id' => 'shell']);
        $this->useBranding('Acme', null);

        NativeBranding::sync();

        $this->assertShellCalled('window/title', fn ($r) => $r['id'] === 'shell');
    }

    public function test_an_unreachable_desktop_never_breaks_a_save(): void
    {
        $this->asDesktopApp();
        Http::fake(fn () => throw new ConnectionException('desktop gone'));
        $this->useBranding('Acme', null);

        NativeBranding::sync();

        $this->addToAssertionCount(1); // reached here without an exception
    }
}
