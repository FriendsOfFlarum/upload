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
use Intervention\Gif\Decoder as GifDecoder;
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
 * Decoding every frame of a large animation can get the PHP worker killed,
 * which nothing can catch, so such GIFs must never reach the decoder.
 */
#[CoversClass(ImageProcessor::class)]
class ImageProcessorLargeGifTest extends TestCase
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

        return new ImageProcessor($repo, $manager, $factory, new NullLogger(), $this->createStub(TranslatorInterface::class));
    }

    private function managerThatMustNotDecode(): ImageManager
    {
        // ImageManager is final; it decodes through its driver.
        $driver = $this->createMock(DriverInterface::class);
        $driver->expects($this->never())->method('handleInput');

        return new ImageManager($driver);
    }

    private function upload(ImageManager $manager, string $gif): File
    {
        file_put_contents($this->path, $gif);

        $file = new File();
        $this->processor($manager)->process($file, new UploadedFile($this->path, 'a.gif', 'image/gif', null, true), 'image/gif');

        return $file;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function largeAnimations(): array
    {
        return [
            'regular'                 => [['width' => 1880, 'height' => 912, 'frames' => 142]],
            'unusual version'         => [['width' => 1880, 'height' => 912, 'frames' => 142, 'version' => '88a']],
            'thousands of 1x1 frames' => [['width' => 1, 'height' => 1, 'frames' => 5000]],
            'application data at end' => [['width' => 1880, 'height' => 912, 'frames' => 142, 'end' => "\x21\xff\x0bXMP DataXMP\x01x\0"]],
        ];
    }

    /**
     * @param array<string, mixed> $gif
     */
    #[Test]
    #[DataProvider('largeAnimations')]
    public function large_animation_is_stored_untouched_without_decoding(array $gif): void
    {
        $contents = $this->gif(...$gif);

        $file = $this->upload($this->managerThatMustNotDecode(), $contents);

        $this->assertSame($contents, file_get_contents($this->path));
        $this->assertSame($gif['width'], $file->image_width);
        $this->assertSame($gif['height'], $file->image_height);
        $this->assertNull($file->thumbnailContent);
    }

    /**
     * @param array<string, mixed> $gif
     */
    #[Test]
    #[DataProvider('largeAnimations')]
    public function large_animation_made_public_gets_no_thumbnail_without_decoding(array $gif): void
    {
        $file = new File();
        $file->type = 'image/gif';
        $this->processor($this->managerThatMustNotDecode())->generateThumbnailFromContents($file, $this->gif(...$gif));

        $this->assertNull($file->thumbnailContent);
    }

    /**
     * @return array<string, array{callable(self): string}>
     */
    public static function corruptGifs(): array
    {
        return [
            'only headers, no trailer'  => [fn (self $test) => substr($test->gif(1880, 912, 142), 0, -1)],
            'text after the headers'    => [fn (self $test) => substr($test->gif(1880, 912, 142), 0, -1).'not an image'],
            'frames without data'       => [fn (self $test) => $test->gif(1880, 912, 142, data: '')],
            'irregular control blocks'  => [fn (self $test) => $test->gif(1880, 912, 142, controlSize: 3)],
            'stray byte between frames' => [fn (self $test) => $test->gif(1880, 912, 142, between: "\0")],
            'no canvas size'            => [fn (self $test) => $test->gif(0, 0, 142)],
        ];
    }

    /**
     * @param callable(self): string $gif
     */
    #[Test]
    #[DataProvider('corruptGifs')]
    public function corrupt_gif_is_refused_without_decoding(callable $gif): void
    {
        $manager = $this->managerThatMustNotDecode();

        $this->expectExceptionObject(new ValidationException(['upload' => 'Corrupted image']));

        $this->upload($manager, $gif($this));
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

        $file = $this->upload($manager, $gif);

        $this->assertSame(100, $file->image_width);
        $this->assertSame(60, $file->image_height);
        $this->assertSame(50, $file->thumbnail_width);
        $this->assertNotNull($file->thumbnailContent);
    }

    #[Test]
    public function only_animations_over_the_limit_are_kept_from_the_decoder(): void
    {
        $processor = $this->processor(ImageManager::gd());

        $this->assertTrue($processor->canDecodeGif($this->gif(4000, 1000, 6)));
        $this->assertFalse($processor->canDecodeGif($this->gif(4000, 1000, 7)));
        // A still image only has to be under the limit for every format.
        $this->assertTrue($processor->canDecodeGif($this->gif(10000, 6000, 1)));
    }

    /**
     * Followed as declared, the first control block leads to a single frame of
     * 65535x65535. The GD decoder assumes the usual size and finds them all.
     */
    #[Test]
    public function animation_that_can_pass_for_a_still_image_is_not_decoded(): void
    {
        $still = "\x2c".pack('vvvvC', 0, 0, 65535, 65535, 0)."\x02\x02\x44\x01\0;";
        $disguise = "\x21\xf9\xff\x04\x05\0\0\0"
            ."\x21\xfe\xf6".str_repeat("\0", 246).chr(strlen($still) + 1)."\0$still\0";
        $gif = $this->gif(1000, 1000, 60, start: $disguise);

        $this->assertCount(60, GifDecoder::decode($gif)->getFrames());
        $this->assertFalse($this->processor(ImageManager::gd())->canDecodeGif($gif));
    }

    #[Test]
    public function checking_a_large_animation_takes_little_memory(): void
    {
        $gif = $this->gif(5000, 5000, 2, data: str_repeat("\x01\x44", 500_000));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->upload($this->managerThatMustNotDecode(), $gif);

        $this->assertLessThan(3 * strlen($gif), memory_get_peak_usage() - $before);
    }
}
