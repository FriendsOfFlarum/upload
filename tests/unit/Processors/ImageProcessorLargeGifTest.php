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

namespace FoF\Upload\Tests\unit\Processors;

use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Upload\File;
use FoF\Upload\Processors\GifHeader;
use FoF\Upload\Processors\ImageProcessor;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Decoding every frame of a large animation can get the PHP worker killed,
 * which nothing can catch, so such GIFs must never reach the decoder.
 */
#[CoversClass(ImageProcessor::class)]
#[CoversClass(GifHeader::class)]
class ImageProcessorLargeGifTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'fof-upload-gif-');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    /**
     * A valid GIF whose frames are 1x1 on a canvas of the given size: tiny on
     * disk, but every frame decodes to the whole canvas.
     */
    private function gif(int $width, int $height, int $frames): string
    {
        $gif = 'GIF89a'.pack('vvCCC', $width, $height, 0x80, 0, 0)."\0\0\0\xff\xff\xff";
        // A comment holding a frame separator and a trailer, which are data here.
        $gif .= "\x21\xfe\x02\x2c\x3b\0";

        for ($i = 0; $i < $frames; $i++) {
            $gif .= "\x21\xf9\x04\x04\x05\0\0\0";
            // Every other frame has its own colour table, which must be skipped.
            $local = $i % 2 === 1;
            $gif .= "\x2c".pack('vvvvC', 0, 0, 1, 1, $local ? 0x80 : 0).($local ? "\x2c\x2c\x2c\x3b\x3b\x3b" : '');
            $gif .= "\x02\x02\x44\x01\0";
        }

        return $gif.';';
    }

    private function processor(ImageManager $manager): ImageProcessor
    {
        $settings = [
            'fof-upload.generateThumbnails' => true,
            'fof-upload.thumbnailWebp'      => true,
            'fof-upload.thumbnailMaxWidth'  => 50,
            'fof-upload.thumbnailQuality'   => 80,
        ];
        $repo = $this->createStub(SettingsRepositoryInterface::class);
        $repo->method('get')->willReturnCallback(fn (string $key, $default = null) => $settings[$key] ?? $default);

        $factory = $this->createStub(Factory::class);
        $factory->method('disk')->willReturn($this->createStub(Filesystem::class));

        return new ImageProcessor($repo, $manager, $factory, new NullLogger());
    }

    private function managerThatMustNotDecode(): ImageManager
    {
        // ImageManager is final; it decodes through its driver.
        $driver = $this->createMock(DriverInterface::class);
        $driver->expects($this->never())->method('handleInput');

        return new ImageManager($driver);
    }

    #[Test]
    public function large_animation_is_stored_untouched_without_decoding(): void
    {
        $gif = $this->gif(1880, 912, 142);
        file_put_contents($this->path, $gif);

        $manager = $this->managerThatMustNotDecode();

        $file = new File();
        $this->processor($manager)->process($file, new UploadedFile($this->path, 'a.gif', 'image/gif', null, true), 'image/gif');

        $this->assertSame($gif, file_get_contents($this->path));
        $this->assertSame(1880, $file->image_width);
        $this->assertSame(912, $file->image_height);
        $this->assertNull($file->thumbnailContent);
    }

    #[Test]
    public function large_animation_made_public_gets_no_thumbnail_without_decoding(): void
    {
        $manager = $this->managerThatMustNotDecode();

        $file = new File();
        $file->type = 'image/gif';
        $this->processor($manager)->generateThumbnailFromContents($file, $this->gif(1880, 912, 142));

        $this->assertNull($file->thumbnailContent);
    }

    #[Test]
    public function small_animation_is_still_processed(): void
    {
        $manager = ImageManager::gd();
        $frame = $manager->create(100, 60)->fill('ff0000')->toPng()->toString();
        $gif = $manager->animate(function ($animation) use ($frame) {
            $animation->add($frame, .1);
            $animation->add($frame, .1);
        })->toGif()->toString();
        file_put_contents($this->path, $gif);

        $this->assertSame(2, GifHeader::fromString($gif)->frames);

        $file = new File();
        $this->processor($manager)->process($file, new UploadedFile($this->path, 'a.gif', 'image/gif', null, true), 'image/gif');

        $this->assertSame(100, $file->image_width);
        $this->assertSame(60, $file->image_height);
        $this->assertSame(50, $file->thumbnail_width);
        $this->assertNotNull($file->thumbnailContent);
    }

    #[Test]
    public function only_animations_over_the_budget_are_too_large(): void
    {
        // 5000 x 1000 is a tenth of the budget.
        $this->assertFalse(GifHeader::fromString($this->gif(5000, 1000, 10))->isTooLargeToDecode());
        $this->assertTrue(GifHeader::fromString($this->gif(5000, 1000, 11))->isTooLargeToDecode());
        // A still image costs what a JPEG or PNG of its size does.
        $this->assertFalse(GifHeader::fromString($this->gif(10000, 6000, 1))->isTooLargeToDecode());
    }

    #[Test]
    public function unreadable_headers_are_left_to_the_decoder(): void
    {
        $this->assertNull(GifHeader::fromString(''));
        $this->assertNull(GifHeader::fromString('GIF89a'));
        $this->assertNull(GifHeader::fromString("\x89PNG\r\n\x1a\n0000000000"));
        $this->assertFalse(GifHeader::fromString(substr($this->gif(100, 60, 3), 0, 45))->isTooLargeToDecode());
    }
}
