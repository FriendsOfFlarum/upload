<?php

/*
 * This file is part of fof/upload.
 *
 * Copyright (c) FriendsOfFlarum.
 * Copyright (c) Flagrow.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Upload\Processors;

/**
 * What a GIF costs to decode, read from its block structure without decoding it.
 *
 * Every frame decodes to a full bitmap, all held at once, so a GIF of 1 MB can
 * need gigabytes. The PHP worker is then killed, which nothing can catch.
 */
class GifHeader
{
    /**
     * Pixels across all frames. A decoded pixel takes 4 bytes with GD and 8 with
     * Imagick (Q16), so this is about 200 or 400 MB per decoded copy.
     */
    public const MAX_ANIMATION_PIXELS = 50_000_000;

    private function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly int $frames,
        public readonly int $pixels
    ) {
    }

    /**
     * Null when the file can't be opened or isn't a GIF with a usable header.
     */
    public static function fromPath(string $path): ?self
    {
        $stream = @fopen($path, 'rb');

        return $stream ? self::fromStream($stream) : null;
    }

    public static function fromString(string $contents): ?self
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $contents);
        rewind($stream);

        return self::fromStream($stream);
    }

    public function isTooLargeToDecode(): bool
    {
        return $this->frames > 1 && $this->pixels > self::MAX_ANIMATION_PIXELS;
    }

    /**
     * Closes the stream.
     *
     * @param resource $stream
     */
    private static function fromStream($stream): ?self
    {
        try {
            $header = (string) fread($stream, 13);

            if (strlen($header) < 13 || !in_array(substr($header, 0, 6), ['GIF87a', 'GIF89a'], true)) {
                return null;
            }

            ['width' => $width, 'height' => $height, 'flags' => $flags] = unpack('vwidth/vheight/Cflags', $header, 6);

            if ($width === 0 || $height === 0) {
                return null;
            }

            self::skipColorTable($stream, $flags);

            $frames = $pixels = 0;

            // Anything but an extension or a frame is the trailer, the end of the
            // file or corrupt data. The decoder deals with the last.
            while (in_array($block = fread($stream, 1), ["\x21", "\x2c"], true)) {
                if ($block === "\x21") {
                    fseek($stream, 1, SEEK_CUR); // extension label
                } else {
                    $descriptor = (string) fread($stream, 9);

                    if (strlen($descriptor) < 9) {
                        break;
                    }

                    $frame = unpack('vwidth/vheight/Cflags', $descriptor, 4);

                    $frames++;
                    // A frame is drawn on the whole canvas, whatever part it updates.
                    $pixels += max($width * $height, $frame['width'] * $frame['height']);

                    self::skipColorTable($stream, $frame['flags']);
                    fseek($stream, 1, SEEK_CUR); // LZW minimum code size
                }

                self::skipSubBlocks($stream);
            }

            return new self($width, $height, $frames, $pixels);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     */
    private static function skipColorTable($stream, int $flags): void
    {
        if ($flags & 0x80) {
            fseek($stream, 3 * 2 ** (($flags & 0x07) + 1), SEEK_CUR);
        }
    }

    /**
     * @param resource $stream
     */
    private static function skipSubBlocks($stream): void
    {
        while (($size = ord((string) fread($stream, 1))) > 0) {
            fseek($stream, $size, SEEK_CUR);
        }
    }
}
