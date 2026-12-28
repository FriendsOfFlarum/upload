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

namespace FoF\Upload\Tests\integration\api;

use Flarum\Foundation\Paths;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use FoF\Upload\File;
use FoF\Upload\Tests\BuildsGifs;
use FoF\Upload\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class LargeGifUploadTest extends EnhancedTestCase
{
    use BuildsGifs;
    use RetrievesAuthorizedUsers;
    use UploadFileTrait;

    private string $path;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');
        $this->setting('fof-upload.generateThumbnails', '1');

        $this->path = sys_get_temp_dir().'/'.uniqid('fof-upload-').'.gif';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    private function upload(string $gif): ResponseInterface
    {
        file_put_contents($this->path, $gif);

        return $this->send($this->request('POST', '/api/fof/upload', [
            'authenticatedAs' => 1,
            'multipart'       => [$this->uploadFile($this->path)],
        ]));
    }

    #[Test]
    public function large_animation_is_stored_as_uploaded(): void
    {
        $gif = $this->gif(1880, 912, 142);

        $response = $this->upload($gif);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $file = File::query()->sole();
        $stored = $this->app()->getContainer()->make(Paths::class)->public.'/assets/files/'.$file->path;

        $this->assertSame($gif, file_get_contents($stored));
        $this->assertSame(1880, $file->image_width);
        $this->assertSame(912, $file->image_height);
        $this->assertNull($file->thumbnail_url);

        @unlink($stored);
    }

    #[Test]
    public function large_animation_that_is_cut_off_is_refused(): void
    {
        $response = $this->upload(substr($this->gif(1880, 912, 142), 0, -20));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Corrupted image', (string) $response->getBody());
        $this->assertSame(0, File::query()->count());
    }
}
