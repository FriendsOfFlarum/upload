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

namespace FoF\Upload\Tests\integration\console;

use Flarum\Foundation\Paths;
use Flarum\Testing\integration\ConsoleTestCase;
use FoF\Upload\File;
use Imagick;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;

/**
 * Photos can be in storage from before their metadata was removed.
 */
#[RequiresPhpExtension('imagick')]
class BackfillThumbnailMetadataTest extends ConsoleTestCase
{
    private const PHOTO = 'backfill-metadata.jpg';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');

        $this->prepareDatabase([
            'fof_upload_files' => [[
                'id'            => 1, 'base_name' => self::PHOTO, 'uuid' => 'photo', 'path' => self::PHOTO,
                'url'           => 'http://localhost/assets/files/'.self::PHOTO, 'type' => 'image/jpeg', 'size' => 1,
                'upload_method' => 'local', 'actor_id' => null, 'created_at' => '2024-01-01 00:00:00',
            ]],
        ]);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory().'/backfill-metadata*') ?: []);

        parent::tearDown();
    }

    private function directory(): string
    {
        return $this->app()->getContainer()->make(Paths::class)->public.'/assets/files';
    }

    #[Test]
    public function thumbnails_have_no_metadata(): void
    {
        $this->app()->getContainer()->instance('image', ImageManager::imagick());

        @mkdir($this->directory(), 0777, true);
        copy(__DIR__.'/../../fixtures/PhotoWithMetadata.jpg', $this->directory().'/'.self::PHOTO);

        $output = $this->runCommand(['command' => 'fof:upload:backfill-thumbnails']);

        $path = File::query()->findOrFail(1)->thumbnail_path;
        $this->assertNotNull($path, $output);

        $thumbnail = new Imagick($this->directory().'/'.$path);

        $this->assertSame(['icc'], array_keys($thumbnail->getImageProfiles('*')));
        $this->assertSame([], $thumbnail->getImageProperties('exif:*'));
    }
}
