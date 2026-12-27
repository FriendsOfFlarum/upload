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

trait BuildsGifs
{
    /**
     * A GIF whose frames are 1x1 on a canvas of the given size: tiny on disk,
     * but every frame decodes to the whole canvas.
     *
     * @param string $data    The sub-blocks holding the pixels of each frame.
     * @param string $between Bytes between the frames, where only blocks belong.
     */
    protected function gif(
        int $width,
        int $height,
        int $frames,
        string $version = '89a',
        int $controlSize = 4,
        int $disposal = 1,
        bool $control = true,
        string $data = "\x02\x44\x01",
        string $start = '',
        string $between = '',
        string $end = ''
    ): string {
        $frame = ($control ? "\x21\xf9".chr($controlSize).chr($disposal << 2)."\x05\0\0\0" : '')
            ."\x2c".pack('vvvvC', 0, 0, 1, 1, 0)."\x02$data\0";

        return "GIF$version".pack('vvCCC', $width, $height, 0x80, 0, 0)."\0\0\0\xff\xff\xff"
            .$start.implode($between, array_fill(0, $frames, $frame)).$end.';';
    }
}
