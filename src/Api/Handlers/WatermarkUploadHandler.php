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

namespace FoF\Upload\Api\Handlers;

use Flarum\Api\Controller\UploadImageController;
use FoF\Upload\Validators\WatermarkValidator;
use Intervention\Image\Interfaces\EncodedImageInterface;
use Psr\Http\Message\UploadedFileInterface;

class WatermarkUploadHandler extends UploadImageController
{
    /** Every watermarked upload decodes the whole file, so its size is bounded. */
    private const MAX_DIMENSION = 2000;

    protected string $filePathSettingKey = 'fof-watermark_path';
    protected string $filenamePrefix = 'fof-watermark';
    protected string $fileExtension = 'png';
    protected ?string $validator = WatermarkValidator::class;

    protected function makeImage(UploadedFileInterface $file): EncodedImageInterface
    {
        return $this->imageManager->read($file->getStream()->getMetadata('uri'))
            ->scaleDown(width: self::MAX_DIMENSION, height: self::MAX_DIMENSION)
            ->toPng();
    }
}
