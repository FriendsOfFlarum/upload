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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Upload\File;
use FoF\Upload\Repositories\FileRepository;
use FoF\Upload\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\Test;

class CleanupKeepsMessageFilesTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;

    private const OLD = '2020-01-01 00:00:00';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages', 'fof-upload');

        $file = fn (int $id, string $name) => [
            'id'            => $id,
            'uuid'          => "uuid-$name",
            'base_name'     => "$name.zip",
            'path'          => "messages/$name.zip",
            'url'           => "http://localhost/assets/files/messages/$name.zip",
            'type'          => 'application/zip',
            'size'          => 10,
            'upload_method' => 'local',
            'actor_id'      => 2,
            'shared'        => false,
            'created_at'    => self::OLD,
        ];
        $message = fn (int $id, string $content, ?string $hiddenAt = null) => [
            'id'         => $id,
            'dialog_id'  => 1,
            'user_id'    => 2,
            'number'     => $id,
            'content'    => $content,
            'created_at' => self::OLD,
            'updated_at' => self::OLD,
            'hidden_at'  => $hiddenAt,
        ];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            'dialogs' => [
                ['id' => 1, 'type' => 'direct', 'first_message_id' => 1, 'last_message_id' => 3, 'last_message_at' => self::OLD, 'last_message_user_id' => 2, 'created_at' => self::OLD, 'updated_at' => self::OLD],
            ],
            'dialog_messages' => [
                // Some templates only embed the uuid.
                $message(1, '<r><UPL-FILE uuid="uuid-by-uuid">[upl-file uuid=uuid-by-uuid]</UPL-FILE></r>'),
                $message(2, '<t>Look: http://localhost/assets/files/messages/by-url.zip</t>'),
                $message(3, '<r><UPL-FILE uuid="uuid-hidden">[upl-file uuid=uuid-hidden]</UPL-FILE></r>', self::OLD),
            ],
            'fof_upload_files' => [
                $file(1, 'by-uuid'),
                $file(2, 'by-url'),
                $file(3, 'hidden'),
                $file(4, 'orphan'),
            ],
        ]);
    }

    #[Test]
    public function cleanup_removes_only_the_file_no_message_uses(): void
    {
        $asked = [];

        $deleted = $this->app()->getContainer()->make(FileRepository::class)->cleanUp(Carbon::now(), function (File $file) use (&$asked) {
            $asked[] = $file->uuid;

            return true;
        });

        $this->assertSame(['uuid-orphan'], $asked, 'It only asks about files it would delete');
        $this->assertSame(1, $deleted);
        $this->assertSame([1, 2, 3], File::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }
}
