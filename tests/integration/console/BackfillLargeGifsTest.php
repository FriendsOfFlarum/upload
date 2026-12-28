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
use FoF\Upload\Tests\BuildsGifs;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\Test;

/**
 * One GIF too large to decode must not get the backfill commands killed: they
 * would never get past it.
 */
class BackfillLargeGifsTest extends ConsoleTestCase
{
    use BuildsGifs;

    private const DIRECTORY = 'backfill-large-gifs';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');
        $this->setting('fof-upload.thumbnailMaxWidth', '600');

        $this->prepareDatabase([
            'fof_upload_files' => [
                $this->row(1, 'large'),
                $this->row(2, 'large-with-thumbnail', 'http://localhost/assets/files/large-thumb.webp'),
                $this->row(3, 'broken'),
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
            'id'            => $id, 'base_name' => "$name.gif", 'uuid' => $name, 'path' => self::DIRECTORY."/$name.gif",
            'url'           => "http://localhost/assets/files/$name.gif", 'type' => 'image/gif', 'size' => 1,
            'upload_method' => 'local', 'actor_id' => null, 'thumbnail_url' => $thumbnail, 'created_at' => '2024-01-01 00:00:00',
        ];
    }

    private function directory(): string
    {
        return $this->app()->getContainer()->make(Paths::class)->public.'/assets/files/'.self::DIRECTORY;
    }

    private function forbidDecoding(): void
    {
        $driver = $this->createMock(DriverInterface::class);
        $driver->expects($this->never())->method('handleInput');
        $this->app()->getContainer()->instance('image', new ImageManager($driver));
    }

    private function backfill(string $what): string
    {
        @mkdir($this->directory(), 0777, true);
        file_put_contents($this->directory().'/large.gif', $this->gif(1880, 912, 142));
        file_put_contents($this->directory().'/large-with-thumbnail.gif', $this->gif(1880, 912, 142));
        file_put_contents($this->directory().'/broken.gif', $this->gif(0, 0, 142));
        file_put_contents($this->directory().'/small.gif', $this->gif(100, 60, 3));
        file_put_contents($this->directory().'/undecodable.gif', $this->gif(100, 60, 3, control: false));

        return $this->runCommand(['command' => "fof:upload:backfill-$what"]);
    }

    #[Test]
    public function dimensions_come_from_the_header(): void
    {
        $this->forbidDecoding();

        $output = $this->backfill('dimensions');

        $this->assertSame(1880, File::find(1)->image_width);
        $this->assertSame(912, File::find(1)->image_height);
        $this->assertNull(File::find(3)->image_width);
        $this->assertStringContainsString('Skipped broken.gif', $output);
        $this->assertStringContainsString('Updated: 2, Skipped: 1', $output);
    }

    #[Test]
    public function large_animations_get_no_thumbnail(): void
    {
        $this->forbidDecoding();

        $output = $this->backfill('thumbnails');

        $this->assertNull(File::find(1)->thumbnail_url);
        $this->assertNull(File::find(1)->thumbnail_width);
        $this->assertMatchesRegularExpression('/Skipped large\.gif .*too large to decode/', $output);
        $this->assertMatchesRegularExpression('/Skipped broken\.gif .*no size/', $output);
    }

    #[Test]
    public function an_existing_thumbnail_still_gets_its_dimensions(): void
    {
        $this->forbidDecoding();

        $output = $this->backfill('thumbnails');

        $this->assertSame(600, File::find(2)->thumbnail_width);
        $this->assertSame(291, File::find(2)->thumbnail_height);
        $this->assertStringContainsString('Dimensions backfilled: 1, Skipped: 2', $output);
    }

    #[Test]
    public function small_animations_still_get_a_thumbnail(): void
    {
        $this->prepareDatabase(['fof_upload_files' => [$this->row(4, 'small')]]);

        $output = $this->backfill('thumbnails');

        $this->assertNotNull(File::find(4)->thumbnail_url);
        $this->assertStringContainsString('Thumbnails generated: 1, Dimensions backfilled: 1, Skipped: 2', $output);
    }

    #[Test]
    public function a_gif_the_decoder_fails_on_is_skipped_without_a_php_error(): void
    {
        $this->prepareDatabase(['fof_upload_files' => [$this->row(4, 'undecodable')]]);

        $output = $this->backfill('thumbnails');

        $this->assertNull(File::find(4)->thumbnail_url);
        $this->assertMatchesRegularExpression('/Skipped undecodable\.gif .*could not decode the GIF, so posts show the original/', $output);
        $this->assertStringNotContainsString('getDisposalMethod', $output);
    }
}
