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

use Carbon\Carbon;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Upload\File;
use FoF\Upload\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Files that another extension's resource relates to follow the file's
 * visibility, not the rules of the files listing:
 *
 * - own files:            the uploader, hidden ones too
 * - shared files:         access-shared-files or upload-shared-files
 * - hidden shared files:  upload-shared-files only
 *
 * The `use` ability (may this actor attach the file to another model) follows
 * the same rule, and admins may use any file.
 */
class IncludedFileVisibilityTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;

    private const GUEST = 0;
    private const ADMIN = 1;
    private const UPLOADER = 2;
    private const VIEWER = 3;
    private const LIBRARIAN = 4;

    private const VIEWER_GROUP = 5;
    private const LIBRARIAN_GROUP = 6;

    private const SHARED = 1;
    private const SHARED_HIDDEN = 2;
    private const OWN = 3;
    private const OWN_HIDDEN = 4;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');

        // Discussion n relates to file n, so the test needs no column of its own.
        $this->extend(
            (new Extend\Model(Discussion::class))
                ->belongsTo('attachedFile', File::class, 'id'),
            (new Extend\ApiResource(DiscussionResource::class))
                ->fields(fn () => [
                    Schema\Relationship\ToOne::make('attachedFile')
                        ->type('files')
                        ->includable(),
                ])
        );

        $file = fn (int $id, ?int $actorId, bool $shared, bool $hidden) => [
            'id'            => $id, 'base_name' => "file-$id.png", 'uuid' => "file-$id", 'path' => "p/file-$id.png",
            'url'           => "http://localhost/file-$id.png", 'type' => 'image/png', 'size' => 1,
            'upload_method' => $shared && $hidden ? 'private-shared' : 'local', 'actor_id' => $actorId,
            'shared'        => $shared, 'hidden' => $hidden, 'created_at' => '2024-01-01 00:00:00',
        ];

        $discussion = fn (int $id) => [
            'id'         => $id, 'title' => "Discussion $id", 'user_id' => self::ADMIN, 'comment_count' => 1,
            'created_at' => Carbon::now()->toDateTimeString(),
        ];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::VIEWER, 'username' => 'viewer', 'email' => 'viewer@machine.local', 'is_email_confirmed' => true],
                ['id' => self::LIBRARIAN, 'username' => 'librarian', 'email' => 'librarian@machine.local', 'is_email_confirmed' => true],
            ],
            Group::class => [
                ['id' => self::VIEWER_GROUP, 'name_singular' => 'Viewer', 'name_plural' => 'Viewers'],
                ['id' => self::LIBRARIAN_GROUP, 'name_singular' => 'Librarian', 'name_plural' => 'Librarians'],
            ],
            'group_user' => [
                ['user_id' => self::VIEWER, 'group_id' => self::VIEWER_GROUP],
                ['user_id' => self::LIBRARIAN, 'group_id' => self::LIBRARIAN_GROUP],
            ],
            'group_permission' => [
                ['permission' => 'fof-upload.access-shared-files', 'group_id' => self::VIEWER_GROUP],
                ['permission' => 'fof-upload.upload-shared-files', 'group_id' => self::LIBRARIAN_GROUP],
            ],
            'fof_upload_files' => [
                $file(self::SHARED, null, true, false),
                $file(self::SHARED_HIDDEN, null, true, true),
                $file(self::OWN, self::UPLOADER, false, false),
                $file(self::OWN_HIDDEN, self::UPLOADER, false, true),
            ],
            Discussion::class => [
                $discussion(self::SHARED),
                $discussion(self::SHARED_HIDDEN),
                $discussion(self::OWN),
                $discussion(self::OWN_HIDDEN),
            ],
        ]);
    }

    /**
     * @return array<string, array{int, int, bool}> actor id, file id, visible
     */
    public static function visibilityCases(): array
    {
        return [
            'guest, shared'                  => [self::GUEST, self::SHARED, false],
            'guest, hidden shared'           => [self::GUEST, self::SHARED_HIDDEN, false],
            'guest, a member\'s file'        => [self::GUEST, self::OWN, false],
            'no permission, shared'          => [self::UPLOADER, self::SHARED, false],
            'no permission, hidden shared'   => [self::UPLOADER, self::SHARED_HIDDEN, false],
            'uploader, own file'             => [self::UPLOADER, self::OWN, true],
            'uploader, own hidden file'      => [self::UPLOADER, self::OWN_HIDDEN, true],
            'access-shared, shared'          => [self::VIEWER, self::SHARED, true],
            'access-shared, hidden shared'   => [self::VIEWER, self::SHARED_HIDDEN, false],
            'access-shared, someone else\'s' => [self::VIEWER, self::OWN, false],
            'upload-shared, shared'          => [self::LIBRARIAN, self::SHARED, true],
            'upload-shared, hidden shared'   => [self::LIBRARIAN, self::SHARED_HIDDEN, true],
            'upload-shared, someone else\'s' => [self::LIBRARIAN, self::OWN, false],
            'admin, shared'                  => [self::ADMIN, self::SHARED, true],
            'admin, hidden shared'           => [self::ADMIN, self::SHARED_HIDDEN, true],
            'admin, someone else\'s'         => [self::ADMIN, self::OWN, false],
        ];
    }

    #[Test]
    #[DataProvider('visibilityCases')]
    public function an_included_file_follows_the_file_visibility(int $actorId, int $fileId, bool $visible): void
    {
        $response = $this->send(
            $this->request('GET', "/api/discussions/$fileId", $actorId ? ['authenticatedAs' => $actorId] : [])
                ->withQueryParams(['include' => 'attachedFile'])
        );

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);

        $document = json_decode($body, true);
        $linkage = $document['data']['relationships']['attachedFile']['data'];
        $included = array_column($document['included'] ?? [], 'id');

        if ($visible) {
            $this->assertSame(['type' => 'files', 'id' => (string) $fileId], $linkage);
            $this->assertSame([(string) $fileId], $included);
        } else {
            $this->assertNull($linkage);
            $this->assertSame([], $included);
        }
    }

    #[Test]
    public function the_uploads_listing_still_shows_only_the_actors_unhidden_private_files(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/fof/uploads', ['authenticatedAs' => self::UPLOADER])
        );

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertSame([(string) self::OWN], array_column(json_decode($body, true)['data'], 'id'));
    }

    #[Test]
    public function a_guest_still_cannot_list_files(): void
    {
        $response = $this->send($this->request('GET', '/api/fof/uploads'));

        $this->assertSame(401, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @return array<string, array{int, int, bool}> actor id, file id, may use
     */
    public static function useCases(): array
    {
        return [
            'guest, shared'                  => [self::GUEST, self::SHARED, false],
            'no permission, shared'          => [self::UPLOADER, self::SHARED, false],
            'uploader, own file'             => [self::UPLOADER, self::OWN, true],
            'uploader, own hidden file'      => [self::UPLOADER, self::OWN_HIDDEN, true],
            'access-shared, shared'          => [self::VIEWER, self::SHARED, true],
            'access-shared, hidden shared'   => [self::VIEWER, self::SHARED_HIDDEN, false],
            'access-shared, someone else\'s' => [self::VIEWER, self::OWN, false],
            'upload-shared, hidden shared'   => [self::LIBRARIAN, self::SHARED_HIDDEN, true],
            'upload-shared, someone else\'s' => [self::LIBRARIAN, self::OWN, false],
            'admin, hidden shared'           => [self::ADMIN, self::SHARED_HIDDEN, true],
            'admin, someone else\'s'         => [self::ADMIN, self::OWN, true],
        ];
    }

    #[Test]
    #[DataProvider('useCases')]
    public function the_use_ability_decides_who_may_attach_a_file(int $actorId, int $fileId, bool $allowed): void
    {
        $this->app();

        $actor = $actorId ? User::findOrFail($actorId) : new Guest();

        $this->assertSame($allowed, $actor->can('use', File::findOrFail($fileId)));
    }
}
