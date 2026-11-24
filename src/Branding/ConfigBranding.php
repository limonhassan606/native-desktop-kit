<?php

namespace Limon\NativeDesktopKit\Branding;

/** Default branding: the application name, no logo. */
final class ConfigBranding implements BrandingSource
{
    public function name(): string
    {
        return (string) config('app.name');
    }

    public function logoContents(): ?string
    {
        return null;
    }
}
