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
use FoF\Upload\Tests\BuildsLargeImages;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\Test;

/**
 * Images over the pixel limit can be in storage from before there was one.
 */
class BackfillLargeImagesTest extends ConsoleTestCase
{
    use BuildsLargeImages;

    private const DIRECTORY = 'backfill-large-images';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');

        $this->prepareDatabase([
            'fof_upload_files' => [
                $this->row(1, 'large'),
                $this->row(2, 'large-with-thumbnail', 'http://localhost/assets/files/large-thumb.webp'),
                $this->row(3, 'large-canvas'),
                $this->row(4, 'ios'),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory().'/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->directory());

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id, string $name, ?string $thumbnail = null): array
    {
        return [
            'id'            => $id, 'base_name' => "$name.png", 'uuid' => $name, 'path' => self::DIRECTORY."/$name.png",
            'url'           => "http://localhost/assets/files/$name.png", 'type' => 'image/png', 'size' => 1,
            'upload_method' => 'local', 'actor_id' => null, 'thumbnail_url' => $thumbnail, 'created_at' => '2024-01-01 00:00:00',
        ];
    }

    private function directory(): string
    {
        return $this->app()->getContainer()->make(Paths::class)->public.'/assets/files/'.self::DIRECTORY;
    }

    private function backfill(string $what): string
    {
        $driver = $this->createMock(DriverInterface::class);
        $driver->expects($this->never())->method('handleInput');
        $this->app()->getContainer()->instance('image', new ImageManager($driver));

        @mkdir($this->directory(), 0777, true);
        file_put_contents($this->directory().'/large.png', $this->pngHeader(12000, 9000));
        file_put_contents($this->directory().'/large-with-thumbnail.png', $this->pngHeader(12000, 9000));
        file_put_contents($this->directory().'/large-canvas.png', $this->pngWithCanvas(200, 100, 12000, 9000));
        file_put_contents($this->directory().'/ios.png', $this->iosPng(200, 100));

        return $this->runCommand(['command' => "fof:upload:backfill-$what"]);
    }

    #[Test]
    public function images_over_the_limit_are_skipped_when_backfilling_dimensions(): void
    {
        $output = $this->backfill('dimensions');

        $this->assertNull(File::find(1)->image_width);
        $this->assertNull(File::find(3)->image_width);
        $this->assertMatchesRegularExpression('/Skipped ios\.png .*no size/', $output);
        $this->assertMatchesRegularExpression('/Skipped large-canvas\.png .*too large to decode/', $output);
        $this->assertMatchesRegularExpression('/Skipped large\.png .*too large to decode/', $output);
        $this->assertStringContainsString('Updated: 0, Skipped: 4', $output);
    }

    #[Test]
    public function images_over_the_limit_are_skipped_when_backfilling_thumbnails(): void
    {
        $output = $this->backfill('thumbnails');

        $this->assertNull(File::find(1)->thumbnail_url);
        $this->assertNull(File::find(2)->thumbnail_width);
        $this->assertMatchesRegularExpression('/Skipped ios\.png .*no size/', $output);
        $this->assertMatchesRegularExpression('/Skipped large-canvas\.png .*too large to decode/', $output);
        $this->assertMatchesRegularExpression('/Skipped large\.png .*too large to decode/', $output);
        $this->assertStringContainsString('Skipped: 4', $output);
    }
}
