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

use Flarum\Foundation\ValidationException;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Upload\File;
use FoF\Upload\Processors\ImageProcessor;
use FoF\Upload\Tests\BuildsGifs;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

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

    private function process(string $contents, string $mimeType = 'image/gif'): File
    {
        file_put_contents($this->path, $contents);

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $factory = $this->createStub(Factory::class);
        $factory->method('disk')->willReturn($this->createStub(Filesystem::class));

        $file = new File();
        (new ImageProcessor($settings, ImageManager::gd(), $factory, new NullLogger()))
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
