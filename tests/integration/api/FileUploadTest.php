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
use Flarum\User\User;
use FoF\Upload\File;
use FoF\Upload\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\Test;

class FileUploadTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use UploadFileTrait;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);

        // Use default mime types (image/* with local adapter) - no need to set explicitly
    }

    protected function setMaxUploadSize(int $max)
    {
        $this->setting('fof-upload.maxFileSize', $max);
    }

    #[Test]
    public function user_with_permission_can_upload_a_file()
    {
        $this->giveNormalUserUploadPermission();

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
            ])
        );

        $body = $response->getBody()->getContents();
        $this->assertEquals(200, $response->getStatusCode(), 'Upload failed: '.$body);

        $json = json_decode($body, true);

        $this->assertCount(1, $json['data']);

        $fileInfo = $json['data'][0];
        $this->assertArrayHasKey('attributes', $fileInfo);

        $this->assertEquals('milkyway.jpg', $fileInfo['attributes']['baseName']);
        $this->assertEquals('image/jpeg', $fileInfo['attributes']['type']);
        $this->assertEquals('image-preview', $fileInfo['attributes']['tag']);
        $this->assertFalse($fileInfo['attributes']['shared']);

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNotNull($file);

        $this->assertEquals('milkyway.jpg', $file->base_name);
        $this->assertEquals(2, $file->actor_id);
        $this->assertEquals('local', $file->upload_method);
        $this->assertFalse($file->shared);
    }

    #[Test]
    public function user_without_permission_cannot_upload_a_file()
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_with_permission_cannot_upload_an_unconfigured_file_type()
    {
        $this->giveNormalUserUploadPermission();

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('Plain.txt')),
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('errors', $json);
        $this->assertEquals('validation_error', $json['errors'][0]['code']);
        $this->assertEquals('/data/attributes/upload', $json['errors'][0]['source']['pointer']);
    }

    /**
     * The GD decoder fails on some GIFs browsers display fine. This one uses a
     * disposal method GIF89a reserves (5), see #528.
     */
    #[Test]
    public function a_gif_the_decoder_fails_on_is_stored_as_uploaded()
    {
        $this->giveNormalUserUploadPermission();

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('ReservedDisposalMethod.gif')),
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $file = File::query()->sole();
        $stored = $this->app()->getContainer()->make(Paths::class)->public.'/assets/files/'.$file->path;

        $this->assertFileEquals($this->fixtures('ReservedDisposalMethod.gif'), $stored);
        $this->assertNull($file->thumbnail_url);

        @unlink($stored);
    }

    #[Test]
    public function an_image_that_cannot_be_decoded_is_rejected_as_corrupted()
    {
        $path = sys_get_temp_dir().'/'.uniqid('fof-upload-').'.gif';
        file_put_contents($path, substr(file_get_contents($this->fixtures('ReservedDisposalMethod.gif')), 0, -1));

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 1,
                'multipart'       => [
                    $this->uploadFile($path),
                ],
            ])
        );

        @unlink($path);

        $this->assertEquals(422, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertEquals('validation_error', $json['errors'][0]['code']);
        $this->assertEquals('/data/attributes/upload', $json['errors'][0]['source']['pointer']);
        $this->assertEquals('Corrupted image', $json['errors'][0]['detail']);
    }

    #[Test]
    public function user_with_permission_can_upload_a_configured_type()
    {
        $this->addType('text\/plain', 'local', 'text-preview');
        $this->giveNormalUserUploadPermission();

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('Plain.txt')),
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function user_with_permission_cannot_upload_a_file_that_is_too_large()
    {
        $this->setMaxUploadSize(10);
        $this->giveNormalUserUploadPermission();

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('LargeFile.jpg')),
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('errors', $json);
        $this->assertEquals('validation_error', $json['errors'][0]['code']);
        $this->assertEquals('/data/attributes/file', $json['errors'][0]['source']['pointer']);
    }

    #[Test]
    public function admin_can_upload_a_file_and_then_delete_it()
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 1,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNotNull($file);

        $response = $this->send(
            $this->request('DELETE', '/api/fof/upload/delete/'.$file->uuid, [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNull($file);
    }

    #[Test]
    public function user_can_upload_zip_file_when_configured()
    {
        $this->addType('application\/zip');
        $this->giveNormalUserUploadPermission();

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('Example.zip')),
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function user_can_upload_apk_file_when_configured()
    {
        $this->addType('application\/vnd.android.package-archive');
        $this->giveNormalUserUploadPermission();

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 2,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('Example.apk')),
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }
}
