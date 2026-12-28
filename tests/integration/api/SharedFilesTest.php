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
use Flarum\User\User;
use FoF\Upload\File;
use FoF\Upload\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SharedFilesTest extends EnhancedTestCase
{
    use UploadFileTrait;
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => true],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'fof-upload.upload-shared-files', 'group_id' => 4],
            ],
        ]);
    }

    #[Test]
    public function list_shared_files()
    {
        // FileResource index endpoint requires authentication
        $response = $this->send(
            $this->request('GET', '/api/fof/upload/shared-files', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    public static function userIdWithPermissionsProvider()
    {
        return [
            [1],
            [3],
        ];
    }

    #[Test]
    #[DataProvider('userIdWithPermissionsProvider')]
    public function user_with_permission_can_upload_a_shared_file_and_is_not_hidden_by_default(int $userId)
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => $userId,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
                'json' => [
                    'options' => [
                        'shared' => true,
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertCount(1, $json['data']);

        $fileInfo = $json['data'][0];
        $this->assertArrayHasKey('attributes', $fileInfo);

        $this->assertEquals('milkyway.jpg', $fileInfo['attributes']['baseName']);
        $this->assertEquals('image/jpeg', $fileInfo['attributes']['type']);
        $this->assertEquals('image-preview', $fileInfo['attributes']['tag']);
        $this->assertTrue($fileInfo['attributes']['shared'], 'File should be marked as shared');
        $this->assertFalse($fileInfo['attributes']['hidden']);

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNotNull($file);

        $this->assertEquals('milkyway.jpg', $file->base_name);
        $this->assertNull($file->actor_id, 'Actor should be null for shared files');
        $this->assertEquals('local', $file->upload_method);
        $this->assertTrue($file->shared);
        $this->assertFalse($file->hidden);
    }

    #[Test]
    #[DataProvider('userIdWithPermissionsProvider')]
    public function user_with_permission_can_upload_a_shared_file_and_is_hidden_if_requested(int $userId)
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => $userId,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
                'json' => [
                    'options' => [
                        'shared' => true,
                        'hidden' => true,
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertCount(1, $json['data']);

        $fileInfo = $json['data'][0];
        $this->assertArrayHasKey('attributes', $fileInfo);

        $this->assertEquals('milkyway.jpg', $fileInfo['attributes']['baseName']);
        $this->assertEquals('image/jpeg', $fileInfo['attributes']['type']);
        $this->assertEquals('image-preview', $fileInfo['attributes']['tag']);
        $this->assertTrue($fileInfo['attributes']['shared'], 'File should be marked as shared');
        $this->assertTrue($fileInfo['attributes']['hidden']);

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNotNull($file);

        $this->assertEquals('milkyway.jpg', $file->base_name);
        $this->assertNull($file->actor_id, 'Actor should be null for shared files');
        $this->assertEquals('private-shared', $file->upload_method);
        $this->assertTrue($file->shared);
        $this->assertTrue($file->hidden);
    }

    public static function visibilityProvider()
    {
        return [
            'visible' => [false],
            'hidden'  => [true],
        ];
    }

    #[Test]
    #[DataProvider('visibilityProvider')]
    public function a_shared_file_of_a_type_without_a_rule_is_refused(bool $hidden)
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 3,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('Plain.txt')),
                ],
                'json' => [
                    'options' => [
                        'shared' => true,
                        'hidden' => $hidden,
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            'Uploading files of this type is not allowed.',
            json_decode((string) $response->getBody(), true)['errors'][0]['detail']
        );
        $this->assertSame(0, File::query()->count());
    }

    /**
     * It isn't stored with the rule's upload method, so what that supports doesn't matter.
     */
    #[Test]
    public function a_hidden_shared_file_uploads_while_its_upload_method_only_takes_images()
    {
        $this->setting('fof-upload.imgurClientId', 'client');
        $this->setting('fof-upload.mimeTypes', json_encode([
            '^text\\/plain$' => ['adapter' => 'imgur', 'template' => 'file'],
        ]));

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 3,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('Plain.txt')),
                ],
                'json' => [
                    'options' => [
                        'shared' => true,
                        'hidden' => true,
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('private-shared', File::query()->first()->upload_method);
    }

    #[Test]
    public function a_hidden_shared_file_uploads_while_its_mime_types_s3_has_no_bucket()
    {
        $this->setting('fof-upload.mimeTypes', json_encode([
            '^image\\/jpeg$' => ['adapter' => 'aws-s3', 'template' => 'image-preview'],
        ]));
        $this->setting('fof-upload.awsS3Region', 'eu-west-1');
        $this->setting('fof-upload.awsS3Bucket', '');

        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 1,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
                'json' => [
                    'options' => [
                        'shared' => true,
                        'hidden' => true,
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function shared_hidden_files_are_proxied_via_our_controller()
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => 1,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
                'json' => [
                    'options' => [
                        'shared' => true,
                        'hidden' => true,
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $downloadUrl = $json['data'][0]['attributes']['url'];

        $this->assertStringContainsString('/api/fof/download/', $downloadUrl);

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNotNull($file);

        $response = $this->send(
            $this->request('GET', '/api/fof/download/'.$file->uuid, [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    #[DataProvider('userIdWithPermissionsProvider')]
    public function users_with_permission_can_upload_a_shared_file_and_then_delete_it(int $userId)
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/upload', [
                'authenticatedAs' => $userId,
                'multipart'       => [
                    $this->uploadFile($this->fixtures('MilkyWay.jpg')),
                ],
                'json' => [
                    'options' => [
                        'shared' => true,
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNotNull($file);

        $response = $this->send(
            $this->request('DELETE', '/api/fof/upload/delete/'.$file->uuid, [
                'authenticatedAs' => $userId,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());

        $file = File::byUuid($json['data'][0]['attributes']['uuid'])->first();

        $this->assertNull($file);
    }
}
