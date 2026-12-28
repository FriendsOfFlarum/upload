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

namespace FoF\Upload\Tests\integration\migrations;

use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;

class MimePermissionSlugsTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');
    }

    /**
     * @param array<string, mixed> $types
     *
     * @return array{array<string, mixed>, array<string>} The file types and the seeded permissions afterwards.
     */
    private function migrate(array $types, ?array $seeded): array
    {
        $this->setting('fof-upload.mimeTypes', json_encode($types));

        if ($seeded !== null) {
            $this->setting('fof-upload.seededMimePermissions', json_encode($seeded));
        }

        $db = $this->app()->getContainer()->make(ConnectionInterface::class);
        $migration = require __DIR__.'/../../../migrations/2026_12_27_000000_separate_mime_permissions_with_the_same_slug.php';
        $migration['up']($db->getSchemaBuilder());

        $value = fn (string $key) => json_decode($db->table('settings')->where('key', $key)->value('value') ?? '[]', true);

        return [$value('fof-upload.mimeTypes'), $value('fof-upload.seededMimePermissions')];
    }

    /**
     * @return int[]
     */
    private function groupsWith(string $slug): array
    {
        return $this->app()->getContainer()->make(ConnectionInterface::class)
            ->table('group_permission')
            ->where('permission', 'fof-upload.upload-mime.'.$slug)
            ->pluck('group_id')
            ->all();
    }

    private function type(string $label, ?string $slug): array
    {
        return ['adapter' => 'local', 'template' => 'file', 'permission_label' => $label, 'permission_slug' => $slug];
    }

    #[Test]
    public function each_label_gets_a_permission_with_the_same_groups(): void
    {
        $this->prepareDatabase(['group_permission' => [
            ['permission' => 'fof-upload.upload-mime.', 'group_id' => Group::MODERATOR_ID],
        ]]);

        $before = ['a' => $this->type('图片', ''), 'b' => $this->type('视频', null), 'c' => $this->type('图片 ', ''), 'd' => $this->type('Images', 'images'), 'e' => 'local'];

        [$types, $seeded] = $this->migrate($before, ['images', '']);

        [$pictures, $videos] = [$types['a']['permission_slug'], $types['b']['permission_slug']];

        $this->assertNotSame('', $pictures);
        $this->assertNotSame($pictures, $videos);
        $this->assertSame($pictures, $types['c']['permission_slug']);
        $this->assertSame([$before['d'], $before['e']], [$types['d'], $types['e']]);
        $this->assertSame(['images', '', $pictures, $videos], $seeded);
        $this->assertSame([Group::MODERATOR_ID], $this->groupsWith($pictures));
        $this->assertSame([Group::MODERATOR_ID], $this->groupsWith($videos));
        $this->assertSame([], $this->groupsWith('images'));
    }

    #[Test]
    public function a_permission_that_was_not_set_up_is_given_to_members(): void
    {
        [$types, $seeded] = $this->migrate(['a' => $this->type('图片', '')], null);

        $slug = $types['a']['permission_slug'];

        $this->assertNotSame('', $slug);
        $this->assertSame([$slug], $seeded);
        $this->assertSame([Group::MEMBER_ID], $this->groupsWith($slug));
    }

    #[Test]
    public function different_labels_with_the_same_slug_are_separated(): void
    {
        $this->prepareDatabase(['group_permission' => [
            ['permission' => 'fof-upload.upload-mime.c', 'group_id' => Group::MODERATOR_ID],
        ]]);

        $before = ['a' => $this->type('C', 'c'), 'b' => $this->type('C++', 'c'), 'c' => $this->type(' c', 'c')];

        [$types, $seeded] = $this->migrate($before, ['c']);

        $this->assertSame([$before['a'], $before['c']], [$types['a'], $types['c']]);
        $this->assertNotSame('c', $types['b']['permission_slug']);
        $this->assertSame(['c', $types['b']['permission_slug']], $seeded);
        $this->assertSame([Group::MODERATOR_ID], $this->groupsWith($types['b']['permission_slug']));
    }

    #[Test]
    public function the_file_types_are_written_as_the_admin_panel_writes_them(): void
    {
        $this->migrate(['^image\\/png$' => $this->type('图片', '')], null);

        $json = $this->app()->getContainer()->make(ConnectionInterface::class)->table('settings')->where('key', 'fof-upload.mimeTypes')->value('value');

        $this->assertStringStartsWith('{"^image\\\\/png$":{', $json);
        $this->assertStringContainsString('图片', $json);
    }

    #[Test]
    public function other_file_types_are_not_changed(): void
    {
        $types = ['a' => $this->type('Images', 'images'), 'b' => ['adapter' => 'local', 'template' => 'file']];

        $this->assertSame([$types, ['images']], $this->migrate($types, ['images']));
    }
}
