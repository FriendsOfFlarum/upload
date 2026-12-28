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
use FoF\Upload\Processors\ImageProcessor;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Imagick;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The fixtures hold GPS coordinates, a comment and a colour profile. The JPEG
 * is 40 x 20 pixels, to be shown rotated by 90 degrees.
 */
#[CoversClass(ImageProcessor::class)]
#[RequiresPhpExtension('imagick')]
class ImageProcessorMetadataTest extends TestCase
{
    private function processor(string $driver, bool $webp): ImageProcessor
    {
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(fn (string $key, $default = null) => [
            'fof-upload.generateThumbnails' => true,
            'fof-upload.thumbnailWebp'      => $webp,
            'fof-upload.thumbnailMaxWidth'  => 10,
            'fof-upload.thumbnailQuality'   => 80,
        ][$key] ?? $default);

        $factory = $this->createStub(Factory::class);
        $factory->method('disk')->willReturn($this->createStub(Filesystem::class));

        return new ImageProcessor($settings, ImageManager::$driver(), $factory, new NullLogger(), $this->createStub(TranslatorInterface::class));
    }

    private function fixture(string $extension): string
    {
        return (string) file_get_contents(__DIR__.'/../../fixtures/PhotoWithMetadata.'.$extension);
    }

    /**
     * @return array{string, File} The stored contents, and the file with its thumbnail.
     */
    private function process(string $driver, string $extension, string $mimeType, bool $webp, ?string $contents = null): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fof-upload-metadata');
        file_put_contents($path, $contents ?? $this->fixture($extension));

        $file = new File();

        try {
            $this->processor($driver, $webp)->process($file, new UploadedFile($path, "photo.$extension", $mimeType, null, true), $mimeType);

            return [(string) file_get_contents($path), $file];
        } finally {
            unlink($path);
        }
    }

    private function read(string $contents): Imagick
    {
        $image = new Imagick();
        $image->readImageBlob($contents);

        return $image;
    }

    private function assertNoMetadata(string $contents): void
    {
        $image = $this->read($contents);

        $this->assertSame([], array_diff(array_keys($image->getImageProfiles('*')), ['icc']));
        $this->assertSame([], $image->getImageProperties('exif:*'));
        $this->assertNotSame('secret-comment', $image->getImageProperty('comment'));
        $this->assertStringNotContainsString('secret', $contents);
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function photos(): array
    {
        $photos = [];

        foreach (['gd', 'imagick'] as $driver) {
            foreach (['jpg' => 'image/jpeg', 'png' => 'image/png'] as $extension => $mimeType) {
                $photos["$extension with $driver"] = [$driver, $extension, $mimeType, false];
                $photos["$extension with $driver and a WebP thumbnail"] = [$driver, $extension, $mimeType, true];
            }
        }

        return $photos;
    }

    #[Test]
    #[DataProvider('photos')]
    public function photos_are_stored_without_their_metadata(string $driver, string $extension, string $mimeType, bool $webp): void
    {
        $this->assertNotSame([], $this->read($this->fixture($extension))->getImageProperties('exif:GPS*'));

        [$contents, $file] = $this->process($driver, $extension, $mimeType, $webp);

        $this->assertNoMetadata($contents);
        $this->assertNoMetadata($file->thumbnailContent);
    }

    #[Test]
    #[DataProvider('photos')]
    public function thumbnails_made_later_have_no_metadata(string $driver, string $extension, string $mimeType, bool $webp): void
    {
        $file = new File();
        $file->type = $mimeType;

        $this->processor($driver, $webp)->generateThumbnailFromContents($file, $this->fixture($extension));

        $this->assertNoMetadata($file->thumbnailContent);
    }

    #[Test]
    #[DataProvider('photos')]
    public function photos_stay_upright(string $driver, string $extension, string $mimeType, bool $webp): void
    {
        if ($driver === 'gd' && $extension === 'jpg' && !extension_loaded('exif')) {
            $this->markTestSkipped('GD needs the exif extension to turn photos upright.');
        }

        [$contents, $file] = $this->process($driver, $extension, $mimeType, $webp);
        $image = $this->read($contents);

        $this->assertSame([20, 40], [$image->getImageWidth(), $image->getImageHeight()]);
        $this->assertSame([20, 40], [$file->image_width, $file->image_height]);
        $this->assertContains($image->getImageOrientation(), [Imagick::ORIENTATION_UNDEFINED, Imagick::ORIENTATION_TOPLEFT]);
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function photosWithImagick(): array
    {
        return array_filter(self::photos(), fn (array $photo) => $photo[0] === 'imagick');
    }

    #[Test]
    #[DataProvider('photosWithImagick')]
    public function photos_keep_their_colour_profile(string $driver, string $extension, string $mimeType, bool $webp): void
    {
        [$contents, $file] = $this->process($driver, $extension, $mimeType, $webp);

        $profile = $this->read($this->fixture($extension))->getImageProfiles('icc');

        $this->assertNotSame([], $profile);
        $this->assertSame($profile, $this->read($contents)->getImageProfiles('icc'));
        $this->assertSame($profile, $this->read($file->thumbnailContent)->getImageProfiles('icc'));
    }

    #[Test]
    public function a_photo_with_a_broken_colour_profile_is_stored_without_it(): void
    {
        $photo = str_replace('acsp', 'xxxx', $this->fixture('jpg'));

        [$contents, $file] = $this->process('imagick', 'jpg', 'image/jpeg', true, $photo);

        $this->assertNoMetadata($contents);
        $this->assertNoMetadata($file->thumbnailContent);
        $this->assertSame([], $this->read($contents)->getImageProfiles('*'));
    }
}
