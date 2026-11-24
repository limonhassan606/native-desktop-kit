<?php

namespace Limon\NativeDesktopKit\Branding;

/**
 * Where the app's identity comes from. Bind your own implementation to change the window icon and title when the
 * company name or logo changes; the default uses config('app.name') and no logo.
 */
interface BrandingSource
{
    /** Shown as the title of the main window. */
    public function name(): string;

    /** The logo as image bytes (png, jpg, webp or gif), or null when there is none (the default icon is used). */
    public function logoContents(): ?string;
}
