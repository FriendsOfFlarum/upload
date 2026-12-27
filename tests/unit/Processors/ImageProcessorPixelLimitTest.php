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
use FoF\Upload\Tests\BuildsLargeImages;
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

#[CoversClass(ImageProcessor::class)]
class ImageProcessorPixelLimitTest extends TestCase
{
    use BuildsGifs;
    use BuildsLargeImages;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'fof-upload-image-');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function processor(mixed $limit, ?ImageManager $manager = null, array $settings = []): ImageProcessor
    {
        $settings += [
            'fof-upload.maxImageMegapixels' => $limit,
            'fof-upload.generateThumbnails' => true,
            'fof-upload.thumbnailMaxWidth'  => 50,
            'fof-upload.thumbnailQuality'   => 80,
        ];
        $repo = $this->createStub(SettingsRepositoryInterface::class);
        $repo->method('get')->willReturnCallback(fn (string $key, $default = null) => $settings[$key] ?? $default);

        $factory = $this->createStub(Factory::class);
        $factory->method('disk')->willReturn($this->createStub(Filesystem::class));

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn (string $id, array $parameters = []) => $id.' '.json_encode($parameters));

        return new ImageProcessor($repo, $manager ?? $this->managerThatMustNotDecode(), $factory, new NullLogger(), $translator);
    }

    private function managerThatMustNotDecode(): ImageManager
    {
        // ImageManager is final; it decodes through its driver.
        $driver = $this->createMock(DriverInterface::class);
        $driver->expects($this->never())->method('handleInput');

        return new ImageManager($driver);
    }

    private function upload(ImageProcessor $processor, string $contents, string $mime): File
    {
        file_put_contents($this->path, $contents);

        $file = new File();
        $processor->process($file, new UploadedFile($this->path, 'image', $mime, null, true), $mime);

        return $file;
    }

    /**
     * @return array<string, array{callable(self): string, string}>
     */
    public static function imagesOver64Megapixels(): array
    {
        return [
            'PNG'           => [fn (self $test) => $test->pngHeader(12000, 9000), 'image/png'],
            'JPEG'          => [fn (self $test) => $test->jpegHeader(12000, 9000), 'image/jpeg'],
            'still GIF'     => [fn (self $test) => $test->gif(12000, 9000, 1), 'image/gif'],
            'animated GIF'  => [fn (self $test) => $test->gif(12000, 9000, 2), 'image/gif'],
            'very long PNG' => [fn (self $test) => $test->pngHeader(1, 100_000_000), 'image/png'],
        ];
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function webpsTooLargeToDecode(): array
    {
        return [
            'still'    => [12000, 9000, 0],
            'animated' => [2000, 2000, 7],
        ];
    }

    #[Test]
    #[DataProvider('webpsTooLargeToDecode')]
    public function a_webp_with_too_many_pixels_is_stored_without_decoding(int $width, int $height, int $frames): void
    {
        $uint24 = fn (int $number) => substr(pack('V', $number), 0, 3);
        $chunk = fn (string $name, string $data) => $name.pack('V', strlen($data)).$data;
        $size = $uint24($width - 1).$uint24($height - 1);

        $body = 'WEBP'.$chunk('VP8X', ($frames ? "\x02" : "\0")."\0\0\0".$size);
        if ($frames) {
            $frame = $chunk('ANMF', $uint24(0).$uint24(0).$size.$uint24(100)."\0".$chunk('VP8L', "\x2f\0\0\0\0\0"));
            $body .= $chunk('ANIM', "\0\0\0\0\0\0").str_repeat($frame, $frames);
        }
        $contents = 'RIFF'.pack('V', strlen($body)).$body;

        $file = $this->upload($this->processor(64), $contents, 'image/webp');

        $this->assertNull($file->thumbnailContent);
        $this->assertSame($contents, file_get_contents($this->path));
    }

    /**
     * @param callable(self): string $contents
     */
    #[Test]
    #[DataProvider('imagesOver64Megapixels')]
    public function an_image_with_too_many_pixels_is_refused_without_decoding(callable $contents, string $mime): void
    {
        $contents = $contents($this);

        try {
            $this->upload($this->processor(64), $contents, $mime);
            $this->fail('The image was accepted.');
        } catch (ValidationException $e) {
            [$width, $height] = getimagesizefromstring($contents);
            $this->assertSame(
                'fof-upload.api.upload_errors.too_many_pixels '.json_encode(['width' => $width, 'height' => $height, 'max' => 64]),
                $e->getAttributes()['upload']
            );
        }
    }

    /**
     * @param callable(self): string $contents
     */
    #[Test]
    #[DataProvider('imagesOver64Megapixels')]
    public function a_stored_image_with_too_many_pixels_gets_no_thumbnail(callable $contents, string $mime): void
    {
        $file = new File();
        $file->type = $mime;
        $this->processor(64)->generateThumbnailFromContents($file, $contents($this));

        $this->assertNull($file->thumbnailContent);
    }

    /**
     * @return array<string, array{mixed, int, int, bool}>
     */
    public static function limits(): array
    {
        return [
            '48 MP photo at 48'            => [48, 8064, 6048, true],
            '50 MP photo at 48'            => [48, 8160, 6144, true],
            '64 MP photo at 64'            => [64, 9248, 6936, true],
            '200 MP photo at 200'          => ['200', 16320, 12240, true],
            '108 MP photo at 64'           => [64, 12000, 9000, false],
            'exactly the limit'            => [64, 8192, 8192, true],
            'one row over the limit'       => [64, 8192, 8193, false],
            'a fraction'                   => ['0.5', 1000, 1000, false],
            'never saved'                  => [null, 9248, 6936, true],
            'never saved, over default'    => [null, 12000, 9000, false],
            'emptied field, over default'  => ['', 12000, 9000, false],
            'emptied field, under default' => ['', 9248, 6936, true],
            'zero, over default'           => ['0', 12000, 9000, false],
            'negative, over default'       => ['-1', 12000, 9000, false],
        ];
    }

    #[Test]
    #[DataProvider('limits')]
    public function the_limit_is_in_megapixels(mixed $limit, int $width, int $height, bool $allowed): void
    {
        $this->assertSame($allowed, $this->processor($limit)->canDecode($this->pngHeader($width, $height), 'image/png'));
    }

    #[Test]
    public function resizing_does_not_lift_the_limit(): void
    {
        $processor = $this->processor(64, settings: ['fof-upload.mustResize' => true, 'fof-upload.resizeMaxWidth' => 100]);

        $this->expectExceptionMessage('too_many_pixels');

        $this->upload($processor, $this->pngHeader(12000, 9000), 'image/png');
    }

    #[Test]
    public function an_animation_over_a_lowered_limit_is_stored_as_uploaded(): void
    {
        $gif = $this->gif(1000, 1000, 20);

        $file = $this->upload($this->processor(2), $gif, 'image/gif');

        $this->assertSame($gif, file_get_contents($this->path));
        $this->assertSame(1000, $file->image_width);
        $this->assertNull($file->thumbnailContent);
    }

    #[Test]
    public function an_image_without_a_size_is_refused_as_corrupted(): void
    {
        $this->expectExceptionObject(new ValidationException(['upload' => 'Corrupted image']));

        $this->upload($this->processor(64), 'not an image', 'image/png');
    }

    #[Test]
    public function an_image_under_the_limit_is_processed(): void
    {
        $png = (string) ImageManager::gd()->create(100, 60)->toPng();

        $file = $this->upload($this->processor(64, ImageManager::gd()), $png, 'image/png');

        $this->assertSame(100, $file->image_width);
        $this->assertSame(50, $file->thumbnail_width);
    }
}
