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

namespace FoF\Upload\Tests\unit\Adapters;

use Aws\CommandInterface;
use Aws\Result;
use Flarum\Foundation\Paths;
use Flarum\Foundation\ValidationException;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Upload\Adapters\Manager;
use FoF\Upload\Driver\Config;
use FoF\Upload\File;
use FoF\Upload\Helpers\Util;
use GuzzleHttp\Promise\Create;
use Illuminate\Contracts\Events\Dispatcher;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class ManagerTest extends TestCase
{
    protected $manager;
    protected $events;
    protected $paths;
    protected $util;
    protected $settings;
    protected $url;
    protected $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->events = m::mock(Dispatcher::class);
        $this->paths = m::mock(Paths::class);
        $this->util = m::mock(Util::class);
        $this->settings = m::mock(SettingsRepositoryInterface::class);
        $this->url = m::mock(UrlGenerator::class);
        $this->config = m::mock(Config::class);

        $this->settings->shouldReceive('get')->with('fof-upload.imgurClientId')->andReturn(null)->byDefault();

        $this->manager = new Manager(
            $this->events,
            $this->paths,
            $this->util,
            $this->settings,
            $this->url,
            $this->config
        );
    }

    protected function tearDown(): void
    {
        m::close();
        parent::tearDown();
    }

    #[Test]
    public function adapters_returns_collection_with_aws_s3_when_s3client_available()
    {
        $this->events->shouldReceive('dispatch')->once();

        $adapters = $this->manager->adapters();

        $this->assertTrue($adapters->get('aws-s3'));
    }

    #[Test]
    public function adapters_always_includes_local()
    {
        $this->events->shouldReceive('dispatch')->once();

        $this->assertTrue($this->manager->adapters()->get('local'));
    }

    /**
     * Imgur no longer issues API client IDs, so a forum without one can never use
     * the adapter. It stays available only where a client ID is already configured.
     */
    #[Test]
    public function adapters_excludes_imgur_without_a_client_id()
    {
        $this->events->shouldReceive('dispatch')->once();

        $this->assertFalse($this->manager->adapters()->get('imgur'));
    }

    #[Test]
    public function adapters_includes_imgur_when_a_client_id_is_configured()
    {
        $this->settings->shouldReceive('get')->with('fof-upload.imgurClientId')->andReturn('abc123');
        $this->events->shouldReceive('dispatch')->once();

        $this->assertTrue($this->manager->adapters()->get('imgur'));
    }

    #[Test]
    public function instantiate_throws_exception_for_unconfigured_adapter()
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('No adapter configured for nonexistent');

        $this->events->shouldReceive('dispatch')->once();

        $this->manager->instantiate('nonexistent');
    }

    #[Test]
    public function instantiate_works_with_aws_s3_hyphenated_name()
    {
        // Mock the Collecting event dispatch
        $this->events->shouldReceive('dispatch')->once();

        // Mock the Instantiate event dispatch - should return null so Manager uses its own method
        $this->events->shouldReceive('until')->once()->andReturn(null);

        // Mock the config to return valid S3 configuration
        $this->config->shouldReceive('getS3Config')->once()->andReturn([
            'region'                  => 'us-east-1',
            'version'                 => 'latest',
            'endpoint'                => null,
            'use_path_style_endpoint' => false,
            'credentials'             => [
                'key'    => 'test-key',
                'secret' => 'test-secret',
            ],
            'bucket' => 'test-bucket',
        ]);

        // Mock settings for AwsS3 adapter constructor
        $this->settings->shouldReceive('get')->andReturn(null);
        $this->url->shouldReceive('to')->andReturnSelf();
        $this->url->shouldReceive('route')->andReturn('http://example.com');

        // This should work with the standard hyphenated name
        $adapter = $this->manager->instantiate('aws-s3');

        $this->assertInstanceOf(\FoF\Upload\Adapters\AwsS3::class, $adapter);
    }

    #[Test]
    public function instantiate_works_with_local_adapter()
    {
        // Mock the Collecting event dispatch
        $this->events->shouldReceive('dispatch')->once();

        // Mock the Instantiate event dispatch - should return null so Manager uses its own method
        $this->events->shouldReceive('until')->once()->andReturn(null);

        // Use a temporary directory for testing
        $tempDir = sys_get_temp_dir().'/fof-upload-test-'.uniqid();
        mkdir($tempDir, 0777, true);
        $this->paths->public = $tempDir;

        // Mock settings and url for Local adapter constructor
        $this->settings->shouldReceive('get')->andReturn(null);
        $this->url->shouldReceive('to')->andReturnSelf();
        $this->url->shouldReceive('route')->andReturn('http://example.com');

        $adapter = $this->manager->instantiate('local');

        $this->assertInstanceOf(\FoF\Upload\Adapters\Local::class, $adapter);

        // Clean up
        if (is_dir($tempDir.'/assets/files')) {
            rmdir($tempDir.'/assets/files');
        }
        if (is_dir($tempDir.'/assets')) {
            rmdir($tempDir.'/assets');
        }
        if (is_dir($tempDir)) {
            rmdir($tempDir);
        }
    }

    #[Test]
    public function instantiate_stamps_adapter_key_on_local_adapter()
    {
        $this->events->shouldReceive('dispatch')->once();
        $this->events->shouldReceive('until')->once()->andReturn(null);

        $tempDir = sys_get_temp_dir().'/fof-upload-test-'.uniqid();
        mkdir($tempDir, 0777, true);
        $this->paths->public = $tempDir;

        $this->settings->shouldReceive('get')->andReturn(null);
        $this->url->shouldReceive('to')->andReturnSelf();
        $this->url->shouldReceive('route')->andReturn('http://example.com');

        $adapter = $this->manager->instantiate('local');

        $this->assertSame('local', $adapter->adapterKey);

        // Clean up
        if (is_dir($tempDir.'/assets/files')) {
            rmdir($tempDir.'/assets/files');
        }
        if (is_dir($tempDir.'/assets')) {
            rmdir($tempDir.'/assets');
        }
        if (is_dir($tempDir)) {
            rmdir($tempDir);
        }
    }

    #[Test]
    public function instantiate_stamps_adapter_key_on_third_party_adapter_from_event()
    {
        // Simulate a third-party adapter registered under the key 'blomstra' that is
        // returned by a listener on the Instantiate event (not via a Manager method).
        $fsAdapter = m::mock(\League\Flysystem\FilesystemAdapter::class);
        $settings = m::mock(SettingsRepositoryInterface::class);
        $url = m::mock(UrlGenerator::class);

        $thirdPartyAdapter = new class($fsAdapter, $settings, $url) extends \FoF\Upload\Adapters\Flysystem {
            protected function generateUrl(\FoF\Upload\File $file): void
            {
            }
        };

        // Manager::adapters() fires Collecting — use andReturnUsing to add the 'blomstra' key.
        $this->events->shouldReceive('dispatch')->once()->andReturnUsing(function ($event) {
            if ($event instanceof \FoF\Upload\Events\Adapter\Collecting) {
                $event->adapters->put('blomstra', true);
            }
        });
        // Manager::instantiate() fires Instantiate — listener returns the third-party adapter.
        $this->events->shouldReceive('until')->once()->andReturn($thirdPartyAdapter);

        $adapter = $this->manager->instantiate('blomstra');

        $this->assertSame('blomstra', $adapter->adapterKey);
    }

    /**
     * @return array<string, array{?string, int, string, ?string}>
     */
    public static function s3Acls(): array
    {
        $multipart = 17 * 1024 * 1024;

        return [
            'no ACL'                  => [null, 10, 'PutObject', null],
            'no ACL, multipart'       => [null, $multipart, 'CreateMultipartUpload', null],
            'explicit ACL'            => ['private', 10, 'PutObject', 'private'],
            'explicit ACL, multipart' => ['public-read', $multipart, 'CreateMultipartUpload', 'public-read'],
        ];
    }

    #[Test]
    #[DataProvider('s3Acls')]
    public function s3_uploads_send_an_acl_only_when_one_is_configured(?string $acl, int $size, string $command, ?string $expected)
    {
        $this->events->shouldReceive('dispatch')->once();
        $this->events->shouldReceive('until')->once()->andReturn(null);
        $this->config->shouldReceive('getS3Config')->andReturn([
            'region'                  => 'us-east-1',
            'endpoint'                => null,
            'use_path_style_endpoint' => null,
            'credentials'             => ['key' => 'test-key', 'secret' => 'test-secret'],
            'bucket'                  => 'test-bucket',
            'acl'                     => $acl,
        ]);
        $this->config->shouldReceive('getS3Acl')->andReturn($acl);
        $this->config->shouldReceive('getS3CustomUrl')->andReturn('https://cdn.example.com');

        $adapter = $this->manager->instantiate('aws-s3');

        $league = (new \ReflectionProperty($adapter, 'adapter'))->getValue($adapter);
        $client = (new \ReflectionProperty($league, 'client'))->getValue($league);

        // Replaces only the transport, so the requests are the ones S3 would get.
        $requests = [];
        $client->getHandlerList()->setHandler(function (CommandInterface $command, RequestInterface $request) use (&$requests) {
            $requests[$command->getName()] = $request;

            return Create::promiseFor(new Result(['UploadId' => 'id', 'ETag' => 'etag']));
        });

        $file = new File();
        $file->base_name = 'file.txt';

        $this->assertSame($file, $adapter->upload($file, null, str_repeat('x', $size)));
        $this->assertArrayHasKey($command, $requests);
        $this->assertSame($expected !== null, $requests[$command]->hasHeader('x-amz-acl'));
        $this->assertSame((string) $expected, $requests[$command]->getHeaderLine('x-amz-acl'));
    }

    #[Test]
    public function s3_prefix_is_applied_once_to_objects_and_public_urls(): void
    {
        $this->events->shouldReceive('dispatch')->once();
        $this->events->shouldReceive('until')->once()->andReturn(null);
        $this->config->shouldReceive('getS3Config')->andReturn([
            'region'                  => 'auto',
            'endpoint'                => 'https://storage.example.com',
            'use_path_style_endpoint' => true,
            'credentials'             => ['key' => 'test-key', 'secret' => 'test-secret'],
            'bucket'                  => 'test-bucket',
            'prefix'                  => 'forum/uploads',
            'acl'                     => null,
        ]);
        $this->config->shouldReceive('getS3Acl')->andReturn(null);
        $this->config->shouldReceive('getS3CustomUrl')->andReturn('https://cdn.example.com/');

        $adapter = $this->manager->instantiate('aws-s3');
        $league = (new \ReflectionProperty($adapter, 'adapter'))->getValue($adapter);
        $client = (new \ReflectionProperty($league, 'client'))->getValue($league);

        $keys = [];
        $client->getHandlerList()->setHandler(function (CommandInterface $command, RequestInterface $request) use (&$keys) {
            $keys[$command->getName()][] = $command['Key'];
            $this->assertFalse($request->hasHeader('x-amz-acl'));

            return Create::promiseFor(new Result(['Body' => \GuzzleHttp\Psr7\Utils::streamFor('image')]));
        });

        $file = new File();
        $file->base_name = 'photo.jpg';
        $file->thumbnailContent = 'thumbnail';
        $this->assertSame($file, $adapter->upload($file, null, 'image'));
        $this->assertMatchesRegularExpression('~^\d{4}-\d{2}-\d{2}/[^/]+-photo\.jpg$~', $file->path);
        $this->assertSame(substr($file->path, 0, -4).'-thumb.webp', $file->thumbnail_path);
        $original = 'forum/uploads/'.$file->path;
        $thumbnail = 'forum/uploads/'.$file->thumbnail_path;
        $this->assertSame([$original, $thumbnail], $keys['PutObject']);
        $this->assertSame('https://cdn.example.com/'.$original, $file->url);
        $this->assertSame('https://cdn.example.com/'.$thumbnail, $file->thumbnail_url);

        $this->assertSame('image', $adapter->read($file));
        $this->assertSame([$original], $keys['GetObject']);
        $this->assertSame($file, $adapter->delete($file));
        $this->assertSame([$original], $keys['DeleteObject']);
    }
}
