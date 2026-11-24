<?php

namespace Limon\NativeDesktopKit;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * Inline SVG QR codes with no PHP extension requirement.
 *
 * BaconQrCode's own SVG back end needs the xmlwriter extension, which the PHP bundled with NativePHP Desktop does not
 * include, so invoices, labels and "scan to open" codes would fail in the desktop app. The SVG is drawn here instead,
 * straight from the QR matrix (one path, runs of dark modules merged).
 */
class Qr
{
    public static function svg(string $data, int $size = 110): string
    {
        $matrix = Encoder::encode($data, ErrorCorrectionLevel::L(), Encoder::DEFAULT_BYTE_MODE_ECODING)->getMatrix();
        $modules = $matrix->getWidth();
        $margin = 1; // quiet zone, in modules
        $dim = $modules + 2 * $margin;

        $path = '';
        for ($y = 0; $y < $modules; $y++) {
            $x = 0;
            while ($x < $modules) {
                if ($matrix->get($x, $y) !== 1) {
                    $x++;

                    continue;
                }
                $start = $x;
                while ($x < $modules && $matrix->get($x, $y) === 1) {
                    $x++;
                }
                $path .= 'M'.($start + $margin).' '.($y + $margin).'h'.($x - $start).'v1h-'.($x - $start).'z';
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'" viewBox="0 0 '.$dim.' '.$dim.'" shape-rendering="crispEdges">'
            .'<rect width="'.$dim.'" height="'.$dim.'" fill="#fff"/><path fill="#000" d="'.$path.'"/></svg>';
    }
}
