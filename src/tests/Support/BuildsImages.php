<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Picture bytes for the media tests, made with GD and a few hand-written headers. The committed files
 * under `tests/Fixture/images/` were written by these methods (each test says which call).
 *
 * The upright test picture has four solid quadrants, so a wrong rotation or mirroring shows in the
 * corners.
 */
trait BuildsImages
{
    /** top-left, top-right, bottom-left, bottom-right */
    private const array CORNERS = [[220, 20, 20], [20, 200, 20], [20, 20, 220], [230, 230, 20]];

    private static function canvas(int $width, int $height): \GdImage
    {
        if ($width < 1 || $height < 1) {
            throw new \LogicException('Empty picture.');
        }
        $image = imagecreatetruecolor($width, $height);
        if (false === $image) {
            throw new \RuntimeException('GD failed.');
        }

        return $image;
    }

    private static function colour(\GdImage $image, int $r, int $g, int $b): int
    {
        /** @var int<0, 255> $r */
        /** @var int<0, 255> $g */
        /** @var int<0, 255> $b */
        $colour = imagecolorallocate($image, $r, $g, $b);
        if (false === $colour) {
            throw new \RuntimeException('GD failed.');
        }

        return $colour;
    }

    private static function encodedAs(\GdImage $image, string $format): string
    {
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 95),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 95),
            'gif' => imagegif($image),
            default => throw new \LogicException($format),
        };

        return (string) ob_get_clean();
    }

    private static function plain(int $width, int $height, string $format = 'jpeg'): string
    {
        $image = self::canvas($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, self::colour($image, 120, 90, 60));

        return self::encodedAs($image, $format);
    }

    /**
     * The pixels a camera would STORE for a picture that is upright after applying `$orientation`,
     * written from the EXIF definition: for the stored pixel (column c, row r) of a W×H frame, its
     * place on screen is 1:(c,r) 2:(W-1-c,r) 3:(W-1-c,H-1-r) 4:(c,H-1-r) 5:(r,c) 6:(H-1-r,c)
     * 7:(H-1-r,W-1-c) 8:(r,W-1-c). Stored 80×40; on screen 80×40 (1–4) or 40×80 (5–8).
     */
    private static function storedPixels(int $orientation): \GdImage
    {
        [$w, $h] = [80, 40];
        [$screenW, $screenH] = $orientation >= 5 ? [$h, $w] : [$w, $h];
        $image = self::canvas($w, $h);
        $colours = array_map(static fn (array $rgb): int => self::colour($image, ...$rgb), self::CORNERS);
        for ($r = 0; $r < $h; ++$r) {
            for ($c = 0; $c < $w; ++$c) {
                [$x, $y] = match ($orientation) {
                    2 => [$w - 1 - $c, $r],
                    3 => [$w - 1 - $c, $h - 1 - $r],
                    4 => [$c, $h - 1 - $r],
                    5 => [$r, $c],
                    6 => [$h - 1 - $r, $c],
                    7 => [$h - 1 - $r, $w - 1 - $c],
                    8 => [$r, $w - 1 - $c],
                    default => [$c, $r],
                };
                imagesetpixel($image, $c, $r, $colours[($x >= $screenW / 2 ? 1 : 0) + ($y >= $screenH / 2 ? 2 : 0)]);
            }
        }

        return $image;
    }

    /** A little-endian TIFF block: IFD0 with Orientation and, optionally, a marker string and a GPS IFD. */
    private static function tiff(int $orientation, string $marker = ''): string
    {
        $count = '' === $marker ? 1 : 3;
        $dataAt = 8 + 2 + 12 * $count + 4;
        $entry = static fn (int $tag, int $type, int $n, string $value): string => pack('vvV', $tag, $type, $n).str_pad($value, 4, "\0");
        $ifd = pack('v', $count);
        $data = '';
        if ('' !== $marker) {
            $ascii = $marker."\0";
            $ifd .= $entry(0x010E, 2, \strlen($ascii), pack('V', $dataAt));
            $data = $ascii.(1 === \strlen($ascii) % 2 ? "\0" : '');
        }
        $ifd .= $entry(0x0112, 3, 1, pack('v', $orientation));
        if ('' !== $marker) {
            $gpsAt = $dataAt + \strlen($data);
            $ifd .= $entry(0x8825, 4, 1, pack('V', $gpsAt));
            // GPSLatitudeRef "N", GPSLatitude 57° 42' 0".
            $data .= pack('v', 2).$entry(0x0001, 2, 2, "N\0").$entry(0x0002, 5, 3, pack('V', $gpsAt + 2 + 24 + 4)).pack('V', 0).pack('V6', 57, 1, 42, 1, 0, 1);
        }

        return "II*\0".pack('V', 8).$ifd.pack('V', 0).$data;
    }

    /** Puts a marker segment (APPn or COM) right after the JPEG's start-of-image. */
    private static function withSegment(string $jpeg, int $marker, string $payload): string
    {
        return substr($jpeg, 0, 2)."\xFF".\chr($marker).pack('n', \strlen($payload) + 2).$payload.substr($jpeg, 2);
    }

    private static function orientedJpeg(int $orientation): string
    {
        return self::withSegment(self::encodedAs(self::storedPixels($orientation), 'jpeg'), 0xE1, "Exif\0\0".self::tiff($orientation));
    }

    private static function chunk(string $name, string $data): string
    {
        return $name.pack('V', \strlen($data)).$data.(1 === \strlen($data) % 2 ? "\0" : '');
    }

    private static function riff(string ...$chunks): string
    {
        $body = 'WEBP'.implode('', $chunks);

        return 'RIFF'.pack('V', \strlen($body)).$body;
    }

    private static function vp8x(int $flags, int $width, int $height): string
    {
        return self::chunk('VP8X', \chr($flags)."\0\0\0".substr(pack('V', $width - 1), 0, 3).substr(pack('V', $height - 1), 0, 3));
    }

    /** The image chunk(s) of a simple WebP from GD, without the RIFF header. */
    private static function webpFrame(\GdImage $image): string
    {
        return substr(self::encodedAs($image, 'webp'), 12);
    }

    /** An extended WebP (VP8X, image, EXIF) whose pixels are stored for `$orientation`. */
    private static function orientedWebp(int $orientation, bool $prefixed): string
    {
        return self::riff(
            self::vp8x(0x08, 80, 40),
            self::webpFrame(self::storedPixels($orientation)),
            self::chunk('EXIF', ($prefixed ? "Exif\0\0" : '').self::tiff($orientation)),
        );
    }

    /** Two frames: VP8X with the animation flag, ANIM, two ANMF. */
    private static function animatedWebp(): string
    {
        $frame = static fn (int $o): string => self::chunk('ANMF', "\0\0\0\0\0\0".substr(pack('V', 79), 0, 3).substr(pack('V', 39), 0, 3)."\x64\0\0\0".self::webpFrame(self::storedPixels($o)));

        return self::riff(self::vp8x(0x02, 80, 40), self::chunk('ANIM', pack('Vv', 0, 0)), $frame(1), $frame(3));
    }

    /** A JPEG with GPS EXIF carrying `$marker`, plus XMP and ICC segments. */
    private static function gpsJpeg(string $marker): string
    {
        $jpeg = self::plain(120, 80);
        $jpeg = self::withSegment($jpeg, 0xE2, "ICC_PROFILE\0\x01\x01".$marker);
        $jpeg = self::withSegment($jpeg, 0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">".$marker.'</x:xmpmeta>');

        return self::withSegment($jpeg, 0xE1, "Exif\0\0".self::tiff(1, $marker));
    }

    /** A PNG that only CLAIMS its size: signature, IHDR, IEND, no pixel data. */
    private static function pngClaiming(int $width, int $height): string
    {
        $chunk = static fn (string $name, string $data): string => pack('N', \strlen($data)).$name.$data.pack('N', crc32($name.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IEND', '');
    }
}
