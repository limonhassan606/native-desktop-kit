<?php

namespace Limon\NativeDesktopKit\Tests;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Limon\NativeDesktopKit\Qr;

/** QR codes must not depend on optional PHP extensions (the desktop app's bundled PHP has no xmlwriter). */
class QrTest extends TestCase
{
    public function test_it_draws_a_standalone_svg_with_the_requested_size(): void
    {
        $svg = Qr::svg('https://example.test/verify/abc-123', 120);

        $this->assertStringStartsWith('<svg ', $svg);
        $this->assertStringContainsString('width="120" height="120"', $svg);
        $this->assertStringContainsString('fill="#000"', $svg);
        $this->assertStringNotContainsString('<?xml', $svg);
        $this->assertNotFalse(simplexml_load_string($svg), 'valid XML');
    }

    public function test_the_drawn_modules_are_exactly_the_qr_matrix(): void
    {
        $data = 'http://192.168.0.166:8800/verify/invoice/3f9c1a-77';
        $matrix = Encoder::encode($data, ErrorCorrectionLevel::L(), Encoder::DEFAULT_BYTE_MODE_ECODING)->getMatrix();
        $n = $matrix->getWidth();

        $svg = Qr::svg($data, 100);
        preg_match('/viewBox="0 0 (\d+) (\d+)"/', $svg, $box);
        preg_match('/<path fill="#000" d="([^"]+)"/', $svg, $path);
        $this->assertSame((string) ($n + 2), $box[1]); // 1-module quiet zone on every side

        // Read the drawn rectangles back into dark modules ("M x y h<len> v1 h-<len> z").
        $drawn = [];
        preg_match_all('/M(\d+) (\d+)h(\d+)v1h-\3z/', $path[1], $runs, PREG_SET_ORDER);
        foreach ($runs as [, $x, $y, $len]) {
            for ($i = 0; $i < (int) $len; $i++) {
                $drawn[((int) $y - 1).','.((int) $x - 1 + $i)] = true;
            }
        }

        $expected = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $expected["$y,$x"] = true;
                }
            }
        }

        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $drawn);
    }

    public function test_different_content_gives_a_different_code(): void
    {
        $this->assertNotSame(Qr::svg('one'), Qr::svg('two'));
        $this->assertSame(Qr::svg('same'), Qr::svg('same'));
    }
}
