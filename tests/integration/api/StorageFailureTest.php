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
use FoF\Upload\Commands\UploadHandler;
use FoF\Upload\File;
use FoF\Upload\Tests\EnhancedTestCase;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Factory;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

class StorageFailureTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use UploadFileTrait;
    use FakeS3Storage;

    private TestHandler $log;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');
        $this->addType('^image\/.*', 'aws-s3', 'image-preview');
        $this->useFakeS3();
    }

    private function upload(array $files, array $body = []): ResponseInterface
    {
        $this->app();
        $this->log = new TestHandler();
        resolve(LoggerInterface::class)->pushHandler($this->log);

        return $this->send(
            $this->request('POST', '/api/fof/upload', ['authenticatedAs' => 1, 'json' => $body] + ($files ? ['multipart' => $files] : []))
        );
    }

    #[Test]
    public function a_file_the_storage_refuses_is_logged_and_reported_as_a_storage_failure(): void
    {
        $this->s3Fails = fn (string $command) => $command === 'PutObject';

        $response = $this->upload([$this->uploadFile($this->fixtures('MilkyWay.jpg'))]);
        $error = json_decode($response->getBody()->getContents(), true)['errors'][0];

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('fof-upload.storage_failed', $error['code']);
        $this->assertStringNotContainsString('Simulated S3 failure', $error['detail']);
        $this->assertTrue($this->log->hasErrorThatContains('Simulated S3 failure'));
        $this->assertSame(0, File::query()->count());
    }

    #[Test]
    public function a_private_shared_file_that_cannot_be_written_is_logged_too(): void
    {
        $disk = $this->createStub(Cloud::class);
        $disk->method('put')->willReturn(false);
        $disks = $this->createStub(Factory::class);
        $disks->method('disk')->willReturn($disk);
        $this->app()->getContainer()->when(UploadHandler::class)->needs(Factory::class)->give(fn () => $disks);

        $response = $this->upload(
            [$this->uploadFile($this->fixtures('MilkyWay.jpg'))],
            ['options' => ['shared' => true, 'hidden' => true]]
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertTrue($this->log->hasErrorThatContains('to private storage'));
    }

    #[Test]
    public function a_refused_thumbnail_is_logged_and_the_file_is_kept(): void
    {
        $this->s3Fails = fn (string $command, ?string $key) => $command === 'PutObject' && str_contains($key, '-thumb.');

        $response = $this->upload([$this->uploadFile($this->fixtures('MilkyWay.jpg'))]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->log->hasErrorThatContains('Simulated S3 failure'));
        $this->assertNull(File::query()->sole()->thumbnail_path);
    }

    #[Test]
    public function a_request_without_files_still_reports_the_size_limit(): void
    {
        // What PHP leaves of a request larger than post_max_size.
        $response = $this->upload([]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            'fof-upload.no_files_made_it_to_upload',
            json_decode($response->getBody()->getContents(), true)['errors'][0]['code']
        );
    }
}
