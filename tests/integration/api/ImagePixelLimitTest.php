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

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use FoF\Upload\File;
use FoF\Upload\Tests\BuildsLargeImages;
use FoF\Upload\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ImagePixelLimitTest extends EnhancedTestCase
{
    use BuildsLargeImages;
    use RetrievesAuthorizedUsers;
    use UploadFileTrait;

    private string $path;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');

        $this->path = sys_get_temp_dir().'/'.uniqid('fof-upload-').'.png';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    private function upload(string $contents): ResponseInterface
    {
        file_put_contents($this->path, $contents);

        return $this->send($this->request('POST', '/api/fof/upload', [
            'authenticatedAs' => 1,
            'multipart'       => [$this->uploadFile($this->path)],
        ]));
    }

    #[Test]
    public function an_image_over_the_default_limit_is_refused_with_the_reason(): void
    {
        $response = $this->upload($this->pngHeader(12000, 9000));

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            'This image has too many pixels (12000 × 9000). Images can have up to 64 megapixels.',
            json_decode((string) $response->getBody(), true)['errors'][0]['detail']
        );
        $this->assertSame(0, File::query()->count());
    }

    #[Test]
    public function an_image_with_a_canvas_over_the_limit_is_refused_with_the_reason(): void
    {
        $response = $this->upload($this->pngWithCanvas(200, 100, 12000, 9000));

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            'This image has too many pixels. Images can have up to 64 megapixels.',
            json_decode((string) $response->getBody(), true)['errors'][0]['detail']
        );
    }

    #[Test]
    public function the_limit_can_be_changed(): void
    {
        $this->setting('fof-upload.maxImageMegapixels', '2');

        $response = $this->upload($this->pngHeader(2000, 2000));

        $this->assertStringContainsString('up to 2 megapixels', json_decode((string) $response->getBody(), true)['errors'][0]['detail']);
    }
}
