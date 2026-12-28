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

namespace FoF\Upload\Tests;

/**
 * Images that are only a header with their size, so a test that decodes one
 * fails instead of taking the memory the size asks for.
 */
trait BuildsLargeImages
{
    protected function pngHeader(int $width, int $height): string
    {
        $header = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header));
    }

    /**
     * As ImageMagick writes a cropped PNG: with the size of the canvas it was cut from.
     */
    protected function pngWithCanvas(int $width, int $height, int $canvasWidth, int $canvasHeight): string
    {
        $canvas = 'caNv'.pack('N4', $canvasWidth, $canvasHeight, 0, 0);

        return $this->pngHeader($width, $height).pack('N', 16).$canvas.pack('N', crc32($canvas));
    }

    /**
     * As Xcode writes the PNGs of an iOS app: with a chunk of its own before the header.
     */
    protected function iosPng(int $width, int $height): string
    {
        $chunk = "CgBI\x50\x00\x20\x02";

        return substr_replace($this->pngHeader($width, $height), pack('N', 4).$chunk.pack('N', crc32($chunk)), 8, 0);
    }

    protected function jpegHeader(int $width, int $height): string
    {
        return "\xff\xd8"
            ."\xff\xe0".pack('n', 16)."JFIF\0\x01\x01\0\0\x01\0\x01\0\0"
            ."\xff\xc0".pack('nCnnC', 17, 8, $height, $width, 3)."\x01\x22\0\x02\x11\x01\x03\x11\x01";
    }
}
