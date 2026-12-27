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

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Upload\Listeners\AddImageProcessor;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class WatermarkUploadTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    public function tearDown(): void
    {
        foreach ($this->storedWatermarks() as $path) {
            $this->assets()->delete($path);
        }

        parent::tearDown();
    }

    private function assets(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('flarum-assets');
    }

    private function watermarkPath(): ?string
    {
        return $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get('fof-watermark_path');
    }

    /** @return string[] */
    private function storedWatermarks(): array
    {
        return array_values(array_filter($this->assets()->files(), fn (string $path) => str_contains($path, 'watermark')));
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(40, 20);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 0, 0, 64));

        ob_start();
        imagepng($im);

        return ob_get_clean();
    }

    private function upload(string $contents, string $filename, string $type = 'image/png', int $userId = 1): ResponseInterface
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fof-watermark');
        file_put_contents($tmp, $contents);

        try {
            return $this->send(
                $this->request('POST', '/api/fof/watermark', ['authenticatedAs' => $userId])
                    ->withUploadedFiles(['fof-watermark' => new UploadedFile($tmp, strlen($contents), UPLOAD_ERR_OK, $filename, $type)])
            );
        } finally {
            @unlink($tmp);
        }
    }

    #[Test]
    public function an_image_is_stored_as_a_png_under_a_generated_name(): void
    {
        $response = $this->upload($this->png(), 'logo.png');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^fof-watermark-[a-z0-9]{8}\.png$/', $this->watermarkPath());

        $stored = $this->assets()->get($this->watermarkPath());
        $info = getimagesizefromstring($stored);
        $this->assertSame([40, 20, IMAGETYPE_PNG], [$info[0], $info[1], $info[2]]);

        $alpha = (imagecolorat(imagecreatefromstring($stored), 0, 0) >> 24) & 127;
        $this->assertEqualsWithDelta(64, $alpha, 1);
    }

    #[Test]
    public function data_appended_to_an_image_is_not_stored(): void
    {
        $response = $this->upload($this->png().'trailing data', 'logo.png');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringNotContainsString('trailing data', $this->assets()->get($this->watermarkPath()));
    }

    #[Test]
    #[DataProvider('invalidFiles')]
    public function a_file_that_is_not_an_image_is_refused(string $contents, string $filename, string $type): void
    {
        $response = $this->upload($contents, $filename, $type);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertSame('', $this->watermarkPath());
        $this->assertSame([], $this->storedWatermarks());
    }

    public static function invalidFiles(): array
    {
        return [
            'text'                  => ['plain text', 'logo.txt', 'text/plain'],
            'text sent as an image' => ['plain text', 'logo.png', 'image/png'],
            'html'                  => ['<p>hello</p>', 'logo.html', 'text/html'],
            'svg'                   => ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'logo.svg', 'image/svg+xml'],
        ];
    }

    #[Test]
    public function the_stored_extension_does_not_come_from_the_client(): void
    {
        $this->assertEquals(200, $this->upload($this->png(), 'logo.html')->getStatusCode());

        $this->assertStringEndsWith('.png', $this->watermarkPath());
    }

    #[Test]
    public function a_new_watermark_replaces_the_previous_file(): void
    {
        $this->assertEquals(200, $this->upload($this->png(), 'first.png')->getStatusCode());
        $first = $this->watermarkPath();

        $this->assertEquals(200, $this->upload($this->png(), 'second.png')->getStatusCode());

        $this->assertNotSame($first, $this->watermarkPath());
        $this->assertSame([$this->watermarkPath()], $this->storedWatermarks());
    }

    #[Test]
    public function a_large_jpeg_is_scaled_down_and_converted_to_png(): void
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(2500, 1000));
        $response = $this->upload(ob_get_clean(), 'logo.jpg', 'image/jpeg');

        $this->assertEquals(200, $response->getStatusCode());

        $info = getimagesizefromstring($this->assets()->get($this->watermarkPath()));
        $this->assertSame([2000, 800, IMAGETYPE_PNG], [$info[0], $info[1], $info[2]]);
    }

    #[Test]
    public function the_images_of_an_upload_share_one_processor(): void
    {
        $container = $this->app()->getContainer();

        $this->assertSame(
            $container->make(AddImageProcessor::class)->processor,
            $container->make(AddImageProcessor::class)->processor
        );
    }

    #[Test]
    public function a_request_without_a_file_is_refused(): void
    {
        $response = $this->send($this->request('POST', '/api/fof/watermark', ['authenticatedAs' => 1]));

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function a_member_cannot_upload_a_watermark(): void
    {
        $this->assertEquals(403, $this->upload($this->png(), 'logo.png', userId: 2)->getStatusCode());
        $this->assertSame([], $this->storedWatermarks());
    }
}
