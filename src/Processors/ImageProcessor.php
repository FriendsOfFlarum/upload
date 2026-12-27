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

use Flarum\Foundation\ValidationException;
use Flarum\Image\ImageResolution;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Upload\Contracts\Processable;
use FoF\Upload\File;
use FoF\Upload\Helpers\Util;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\FilesystemAdapter;
use Intervention\Image\Decoders\BinaryImageDecoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

class ImageProcessor implements Processable
{
    public const PROCESSED_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

    /** Not a round million: a "64 MP" camera takes photos of 9248 x 6936, 64.1 million pixels. */
    protected const PIXELS_PER_MEGAPIXEL = 1024 * 1024;

    /**
     * Types that get a thumbnail and recorded dimensions, but whose full-size
     * file is stored as uploaded. A re-encode could drop WebP animation, and
     * not every server's image driver can read or write these formats.
     */
    public const THUMBNAIL_ONLY_TYPES = ['image/webp', 'image/avif'];

    /**
     * Every type a thumbnail can be generated for.
     */
    public const THUMBNAIL_TYPES = [...self::PROCESSED_TYPES, ...self::THUMBNAIL_ONLY_TYPES];

    protected \Illuminate\Contracts\Filesystem\Filesystem $assetsDir;

    /** @var array{path: string, contents: string}|null */
    private ?array $watermarkFile = null;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected ImageManager $imageManager,
        Factory $factory,
        protected LoggerInterface $logger,
        protected TranslatorInterface $translator
    ) {
        $this->assetsDir = $factory->disk('flarum-assets');
    }

    public function process(File $file, UploadedFile $upload, string $mimeType): void
    {
        if (in_array($mimeType, self::THUMBNAIL_ONLY_TYPES, true)) {
            $this->processThumbnailOnly($file, $upload->getRealPath(), $mimeType);

            return;
        }

        if (!in_array($mimeType, self::PROCESSED_TYPES, true)) {
            return;
        }

        $this->assertAllowedSize(@getimagesize($upload->getRealPath()));

        if ($mimeType === 'image/gif') {
            $contents = (string) @file_get_contents($upload->getRealPath());

            if (!$this->canDecodeGif($contents)) {
                $this->keepGifAsUploaded($file, $contents, 'It is too large to decode safely.');

                return;
            }
        }

        try {
            $image = $this->imageManager->read($upload->getRealPath());
        } catch (Throwable $e) {
            if (isset($contents)) {
                // intervention/gif, which the GD driver uses, fails on GIFs that every
                // browser plays, often with a PHP error: ones with a reserved disposal
                // method (#528) or without graphic control blocks, for example.
                $this->keepGifAsUploaded($file, $contents, 'It could not be decoded.', $e);

                return;
            }

            if ($e instanceof RuntimeException) {
                throw new ValidationException(['upload' => 'Corrupted image']);
            }

            throw $e;
        }

        if ($this->settings->get('fof-upload.mustResize')) {
            $this->resize($image);
        }

        // Watermarks are not applied to GIFs — palette reduction causes quality degradation.
        if ($this->settings->get('fof-upload.addsWatermarks') && $mimeType !== 'image/gif') {
            $this->watermark($image);
        }

        $image->orient();

        $encoded = match ($mimeType) {
            'image/jpeg' => $image->toJpeg(quality: 90),
            'image/gif'  => $image->toGif(),
            default      => $image->toPng(),
        };

        // Store dimensions so the browser can reserve layout space before the image loads.
        $file->image_width = $image->width();
        $file->image_height = $image->height();

        // Generate a downscaled thumbnail for faster page loads.
        //
        // Scaled from the in-memory image, before the full-size encode is written
        // back below. Re-reading the encoded file instead would put the thumbnail
        // through two lossy passes — the full-size quality, then the thumbnail's —
        // which visibly softens detailed images. The in-memory copy has already
        // been resized, watermarked and oriented, so the thumbnail still reflects
        // everything the full-size image shows.
        $this->generateThumbnail($file, $image, $mimeType);

        // Written after the thumbnail is taken, so the thumbnail is scaled from
        // the decoded image rather than from this re-encoded file.
        @file_put_contents($upload->getRealPath(), $encoded->toString());
    }

    /**
     * @param array<int|string, mixed>|false $size From getimagesize().
     */
    protected function assertAllowedSize(array|false $size): void
    {
        [$width, $height] = $size ? [(int) $size[0], (int) $size[1]] : [0, 0];

        if ($width === 0 || $height === 0) {
            throw new ValidationException(['upload' => 'Corrupted image']);
        }

        if ($this->hasTooManyPixels($width, $height)) {
            throw new ValidationException([
                'upload' => $this->translator->trans('fof-upload.api.upload_errors.too_many_pixels', [
                    'width'  => $width,
                    'height' => $height,
                    'max'    => $this->getMaxMegapixels(),
                ]),
            ]);
        }
    }

    /**
     * Whether an image is small enough to decode. A decoded image takes memory for
     * every pixel, however small the file is, and running out of it can't be caught.
     */
    public function canDecode(string $contents, string $mimeType): bool
    {
        [$width, $height] = $this->imageSize($contents);

        if ($width === 0 || $height === 0 || $this->hasTooManyPixels($width, $height)) {
            return false;
        }

        // Both can be animated, and the limit for frames counts them the same way.
        return !in_array($mimeType, ['image/gif', 'image/webp'], true) || $this->canDecodeGif($contents);
    }

    protected function hasTooManyPixels(int $width, int $height): bool
    {
        return $width * $height > $this->getMaxPixels();
    }

    protected function getMaxPixels(): float
    {
        return $this->getMaxMegapixels() * self::PIXELS_PER_MEGAPIXEL;
    }

    protected function getMaxMegapixels(): float
    {
        $max = (float) $this->settings->get('fof-upload.maxImageMegapixels');

        return $max > 0 ? $max : Util::DEFAULT_MAX_IMAGE_MEGAPIXELS;
    }

    /**
     * Whether a GIF is small enough to decode. Every frame of an animation
     * becomes a full bitmap, so a file of 1 MB can need gigabytes. The PHP worker
     * is then killed, which nothing can catch.
     */
    public function canDecodeGif(string $contents): bool
    {
        $resolution = ImageResolution::of($contents);

        if ($resolution === null) {
            return false;
        }

        [$width, $height] = $this->imageSize($contents);

        // Not $resolution->frames: decoders can disagree on how many there are, and
        // it's the count of the reading with the most pixels, not the most frames.
        $isStill = $resolution->pixels === $width * $height;

        return $isStill || $resolution->pixels <= $this->getMaxAnimationPixels();
    }

    /**
     * The size in the header of an image, zeros when it has none.
     *
     * @return array{int, int}
     */
    public function imageSize(string $contents): array
    {
        $size = @getimagesizefromstring($contents);

        return $size ? [$size[0], $size[1]] : [0, 0];
    }

    /**
     * Over all frames. At most core's limit for its own images: decoding holds
     * two copies at once, about 200 MB with GD and 400 MB with Imagick.
     */
    protected function getMaxAnimationPixels(): int|float
    {
        return min(24_000_000, $this->getMaxPixels());
    }

    /**
     * Without a thumbnail, posts show the original, still animated.
     */
    protected function keepGifAsUploaded(File $file, string $contents, string $reason, ?Throwable $exception = null): void
    {
        [$width, $height] = $this->imageSize($contents);

        if ($width === 0 || $height === 0 || !$this->isCompleteGif($contents)) {
            throw new ValidationException(['upload' => 'Corrupted image']);
        }

        $file->image_width = $width;
        $file->image_height = $height;

        $this->logger->info("[FoF Upload] GIF stored as uploaded, without resizing or a thumbnail. $reason", [
            'width'     => $width,
            'height'    => $height,
            'exception' => $exception,
        ]);
    }

    /**
     * Whether a GIF is made of whole blocks up to its trailer, with data in every
     * frame. intervention/gif's decoder keeps an object for every block, which
     * takes up to 50 times the size of the file.
     */
    protected function isCompleteGif(string $gif): bool
    {
        $position = 13 + $this->gifColorTableLength($gif, 10);
        $hasFrames = false;

        while (true) {
            switch ($gif[$position] ?? null) {
                case '!':
                    $position = $this->afterGifSubBlocks($gif, $position + 2);
                    break;

                case ',':
                    $data = $position + 11 + $this->gifColorTableLength($gif, $position + 9);
                    $position = $this->afterGifSubBlocks($gif, $data);

                    if ($position === $data + 1) {
                        return false;
                    }

                    $hasFrames = true;
                    break;

                case ';':
                    return $hasFrames;

                default:
                    return false;
            }
        }
    }

    protected function gifColorTableLength(string $gif, int $flagsPosition): int
    {
        $flags = ord($gif[$flagsPosition] ?? "\0");

        return $flags & 0x80 ? 3 * (2 << ($flags & 0x07)) : 0;
    }

    protected function afterGifSubBlocks(string $gif, int $position): int
    {
        while (($size = ord($gif[$position] ?? "\0")) > 0) {
            $position += $size + 1;
        }

        return $position + 1;
    }

    /**
     * Prepare a thumbnail for a stored image that is about to be written to an
     * adapter again, such as a shared image made public. Unreadable contents
     * leave the file without one, as a thumbnail is optional.
     */
    public function generateThumbnailFromContents(File $file, string $contents): void
    {
        if (!in_array($file->type, self::THUMBNAIL_TYPES, true) || !$this->settings->get('fof-upload.generateThumbnails')) {
            return;
        }

        if (!$this->canDecode($contents, $file->type)) {
            return;
        }

        try {
            $image = $this->imageManager->read($contents, BinaryImageDecoder::class);
        } catch (Throwable) {
            // Broad on purpose: the decoders also throw ValueError (#528), and
            // an optional thumbnail must never stop the file being stored.
            return;
        }

        $this->generateOptionalThumbnail($file, $image, $file->type);
    }

    /**
     * Record the dimensions of a WebP or AVIF upload and prepare its thumbnail.
     * The upload itself is not changed. When the image driver cannot read or
     * encode the format, the file is stored without them, as it was before
     * these formats got thumbnails.
     */
    protected function processThumbnailOnly(File $file, string $path, string $mimeType): void
    {
        if (!$this->canDecode((string) @file_get_contents($path), $mimeType)) {
            return;
        }

        try {
            $image = $this->imageManager->read($path);
            $image->orient();
        } catch (Throwable) {
            return;
        }

        $file->image_width = $image->width();
        $file->image_height = $image->height();

        $this->generateOptionalThumbnail($file, $image, $mimeType);
    }

    /**
     * Generate a thumbnail, or leave the file without one when that fails. A
     * driver can decode a format it cannot encode, and an optional thumbnail
     * must never stop the file being stored.
     */
    protected function generateOptionalThumbnail(File $file, ImageInterface $image, string $mimeType): void
    {
        try {
            $this->generateThumbnail($file, $image, $mimeType);
        } catch (Throwable) {
            $file->thumbnail_width = null;
            $file->thumbnail_height = null;
            $file->thumbnailContent = null;
            $file->thumbnailExtension = null;
        }
    }

    /**
     * Sets the file's thumbnail content, extension and dimensions, which the
     * adapter's upload() writes alongside the file. A no-op with thumbnails off.
     */
    public function generateThumbnail(File $file, ImageInterface $image, string $mimeType): void
    {
        if ($this->settings->get('fof-upload.generateThumbnails')) {
            $maxWidth = max(1, (int) $this->settings->get('fof-upload.thumbnailMaxWidth'));
            $thumb = clone $image;
            $thumb->scaleDown(width: $maxWidth);

            // Store the thumbnail's own dimensions so the rendered <img> reserves the
            // correct layout space for the thumbnail it actually loads, rather than the
            // (larger) full-image dimensions.
            $file->thumbnail_width = $thumb->width();
            $file->thumbnail_height = $thumb->height();

            $useWebp = (bool) $this->settings->get('fof-upload.thumbnailWebp');
            $quality = max(1, min(100, (int) $this->settings->get('fof-upload.thumbnailQuality')));

            [$file->thumbnailContent, $file->thumbnailExtension] = self::encodeThumbnail($thumb, $mimeType, $useWebp, $quality);
        }
    }

    /**
     * Encode a scaled thumbnail. With WebP thumbnails off, it keeps the
     * source's format.
     *
     * @return array{string, string} The encoded bytes and the file extension.
     */
    public static function encodeThumbnail(ImageInterface $thumb, string $mimeType, bool $useWebp, int $quality): array
    {
        if ($useWebp) {
            return [$thumb->toWebp(quality: $quality)->toString(), 'webp'];
        }

        return match ($mimeType) {
            'image/jpeg' => [$thumb->toJpeg(quality: $quality)->toString(), 'jpg'],
            'image/webp' => [$thumb->toWebp(quality: $quality)->toString(), 'webp'],
            'image/avif' => [$thumb->toAvif(quality: $quality)->toString(), 'avif'],
            // GIF and PNG are lossless formats; the quality setting does
            // not apply to them.
            'image/gif'  => [$thumb->toGif()->toString(), 'gif'],
            default      => [$thumb->toPng()->toString(), 'png'],
        };
    }

    protected function resize(ImageInterface $image): void
    {
        $maxSize = (int) $this->settings->get('fof-upload.resizeMaxWidth', Util::DEFAULT_MAX_IMAGE_WIDTH);

        // The image library throws on these, which would refuse every upload.
        if ($maxSize < 1) {
            return;
        }

        $image->scaleDown(width: $maxSize, height: $maxSize);
    }

    protected function watermark(ImageInterface $image): void
    {
        $watermarkPath = $this->settings->get('fof-watermark_path');
        if (!$watermarkPath) {
            return;
        }

        try {
            $contents = $this->watermarkContents($watermarkPath);

            // Bytes only: the default decoders would also accept the contents as a local file path.
            $watermark = $this->imageManager->read($contents, BinaryImageDecoder::class);
        } catch (Throwable $e) {
            // A broken watermark must not fail every image upload.
            $this->logger->warning('[FoF Upload] Watermark skipped: it could not be read or decoded.', [
                'path'      => $watermarkPath,
                'exception' => $e,
            ]);

            return;
        }

        $position = $this->settings->get('fof-upload.watermarkPosition', 'bottom-right');
        $opacity = max(0, min(100, (int) $this->settings->get('fof-upload.watermarkOpacity', 100)));
        $sizePercent = max(1, min(100, (int) $this->settings->get('fof-upload.watermarkSizePercent', 25)));
        $padding = max(0, (int) $this->settings->get('fof-upload.watermarkPadding', 10));

        // Intervention rejects a width of 0, which rounding gives on very narrow images.
        $watermark->scale(width: max(1, (int) round($image->width() * $sizePercent / 100)));

        $image->place($watermark, $position, $padding, $padding, $opacity);
    }

    /**
     * Kept for the other images of the same upload, as a remote disk downloads
     * it each time. A new watermark always gets a new path.
     */
    private function watermarkContents(string $path): string
    {
        if ($this->watermarkFile === null || $this->watermarkFile['path'] !== $path) {
            // The contents, not path(): on a remote disk such as S3, path() is the object key, not a local file.
            // Laravel's get() returns null when a read fails, hiding the reason; its driver throws it.
            $contents = $this->assetsDir instanceof FilesystemAdapter
                ? $this->assetsDir->getDriver()->read($path)
                : $this->assetsDir->get($path);

            $this->watermarkFile = [
                'path'     => $path,
                'contents' => $contents ?? throw new RuntimeException('The watermark file is missing or unreadable.'),
            ];
        }

        return $this->watermarkFile['contents'];
    }
}
