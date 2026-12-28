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

use Exception;
use Flarum\Foundation\ValidationException;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Upload\File;
use FoF\Upload\Processors\ImageProcessor;
use FoF\Upload\Tests\BuildsGifs;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * intervention/gif, which only the GD driver uses, fails on GIFs that every
 * browser plays. They must not be refused for that.
 */
#[CoversClass(ImageProcessor::class)]
class ImageProcessorUndecodableGifTest extends TestCase
{
    use BuildsGifs;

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

    private function process(string $contents, string $mimeType = 'image/gif', ?ImageManager $manager = null): File
    {
        file_put_contents($this->path, $contents);

        $values = [
            'fof-upload.mustResize'         => true,
            'fof-upload.resizeMaxWidth'     => 5,
            'fof-upload.generateThumbnails' => true,
            'fof-upload.thumbnailMaxWidth'  => 5,
            'fof-upload.thumbnailQuality'   => 80,
        ];
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(fn (string $key, $default = null) => $values[$key] ?? $default);
        $factory = $this->createStub(Factory::class);
        $factory->method('disk')->willReturn($this->createStub(Filesystem::class));

        $file = new File();
        (new ImageProcessor($settings, $manager ?? ImageManager::gd(), $factory, new NullLogger(), $this->createStub(TranslatorInterface::class)))
            ->process($file, new UploadedFile($this->path, 'a', $mimeType, null, true), $mimeType);

        return $file;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function playableGifs(): array
    {
        return [
            'no graphic control blocks'      => [['control' => false]],
            'reserved disposal method'       => [['disposal' => 5]],
            'application data after a frame' => [['end' => "\x21\xff\x0bXMP DataXMP\x01x\0"]],
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[Test]
    #[DataProvider('playableGifs')]
    public function gif_the_decoder_fails_on_is_stored_as_uploaded(array $options): void
    {
        $gif = $this->gif(...['width' => 20, 'height' => 10, 'frames' => 3] + $options);

        $file = $this->process($gif);

        $this->assertSame($gif, file_get_contents($this->path));
        $this->assertSame(20, $file->image_width);
        $this->assertSame(10, $file->image_height);
        $this->assertNull($file->thumbnailContent);
    }

    #[Test]
    public function complete_gif_with_damaged_pixel_data_is_stored_as_uploaded(): void
    {
        // 13 bits is more than the pixel data of a GIF can start with.
        $gif = str_replace("\x02\x02\x44\x01\0", "\x0d\x02\x44\x01\0", $this->gif(20, 10, 3), $damaged);
        $this->assertSame(3, $damaged);

        // intervention/gif lets GD's warnings through.
        $file = @$this->process($gif);

        $this->assertSame($gif, file_get_contents($this->path));
        $this->assertNull($file->thumbnailContent);
    }

    #[Test]
    public function gif_is_stored_when_the_driver_throws_its_own_exception(): void
    {
        // Such as an ImagickException, which is not a RuntimeException.
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('handleInput')->willThrowException(new Exception('cache resources exhausted'));
        $gif = $this->gif(20, 10, 3);

        $this->process($gif, manager: new ImageManager($driver));

        $this->assertSame($gif, file_get_contents($this->path));
    }

    #[Test]
    public function gif_that_is_cut_off_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->process(substr($this->gif(20, 10, 3, control: false), 0, -4));
    }

    #[Test]
    public function other_images_that_cannot_be_decoded_are_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->process("\x89PNG\r\n\x1a\nnot an image", 'image/png');
    }
}
