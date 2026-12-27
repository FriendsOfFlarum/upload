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
use Throwable;
use ValueError;

class ImageProcessor implements Processable
{
    public const PROCESSED_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

    protected \Illuminate\Contracts\Filesystem\Filesystem $assetsDir;

    /** @var array{path: string, contents: string}|null */
    private ?array $watermarkFile = null;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected ImageManager $imageManager,
        Factory $factory,
        protected LoggerInterface $logger
    ) {
        $this->assetsDir = $factory->disk('flarum-assets');
    }

    public function process(File $file, UploadedFile $upload, string $mimeType): void
    {
        if (!in_array($mimeType, self::PROCESSED_TYPES, true)) {
            return;
        }

        if ($mimeType === 'image/gif' && ($gif = GifHeader::fromPath($upload->getRealPath()))?->isTooLargeToDecode()) {
            // Stored as uploaded, without a thumbnail: posts then show the original, still animated.
            $file->image_width = $gif->width;
            $file->image_height = $gif->height;

            $this->logger->info('[FoF Upload] Animated GIF stored without processing: it is too large to decode safely.', [
                'width'  => $gif->width,
                'height' => $gif->height,
                'frames' => $gif->frames,
            ]);

            return;
        }

        try {
            $image = $this->imageManager->read($upload->getRealPath());
        } catch (RuntimeException|ValueError $e) {
            // A ValueError is how intervention/gif rejects values it doesn't
            // know, such as a frame disposal method GIF89a reserves (#528).
            throw new ValidationException(['upload' => 'Corrupted image']);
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
     * Prepare a thumbnail for a stored image that is about to be written to an
     * adapter again, such as a shared image made public. Unreadable contents
     * leave the file without one, as a thumbnail is optional.
     */
    public function generateThumbnailFromContents(File $file, string $contents): void
    {
        if (!in_array($file->type, self::PROCESSED_TYPES, true) || !$this->settings->get('fof-upload.generateThumbnails')) {
            return;
        }

        if ($file->type === 'image/gif' && GifHeader::fromString($contents)?->isTooLargeToDecode()) {
            return;
        }

        try {
            $image = $this->imageManager->read($contents, BinaryImageDecoder::class);
        } catch (Throwable) {
            // Broad on purpose: the decoders also throw ValueError (#528), and
            // an optional thumbnail must never stop the file being stored.
            return;
        }

        $this->generateThumbnail($file, $image, $file->type);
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

            $thumbEncoded = $useWebp
                ? $thumb->toWebp(quality: $quality)
                : match ($mimeType) {
                    'image/jpeg' => $thumb->toJpeg(quality: $quality),
                    // GIF and PNG are lossless formats; the quality setting does
                    // not apply to them.
                    'image/gif'  => $thumb->toGif(),
                    default      => $thumb->toPng(),
                };

            $file->thumbnailContent = $thumbEncoded->toString();
            $file->thumbnailExtension = $useWebp ? 'webp' : match ($mimeType) {
                'image/jpeg' => 'jpg',
                'image/gif'  => 'gif',
                default      => 'png',
            };
        }
    }

    protected function resize(ImageInterface $image): void
    {
        $maxSize = $this->settings->get('fof-upload.resizeMaxWidth', Util::DEFAULT_MAX_IMAGE_WIDTH);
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
