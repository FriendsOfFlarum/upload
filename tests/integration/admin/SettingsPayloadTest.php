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

namespace FoF\Upload\Tests\integration\admin;

use Flarum\Foundation\ValidationException;
use Flarum\Group\Group;
use Flarum\Group\Permission;
use Flarum\Settings\Event\Deserializing;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use FoF\Upload\Adapters\Manager;
use FoF\Upload\Helpers\Util;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SettingsPayloadTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');
    }

    /**
     * The settings as the admin panel receives them.
     */
    private function payload(): array
    {
        $container = $this->app()->getContainer();
        $settings = $container->make(SettingsRepositoryInterface::class)->all();

        $container->make(Dispatcher::class)->dispatch(new Deserializing($settings));

        return $settings;
    }

    protected function settingsOnThePage(): array
    {
        return [
            'fof-upload.maxFileSize',
            'fof-upload.whitelistedClientExtensions',
            'fof-upload.mimeTypes',
            'fof-upload.cdnUrl',
            'fof-upload.imgurClientId',
            'fof-upload.qiniuKey',
            'fof-upload.qiniuSecret',
            'fof-upload.qiniuBucket',
            'fof-upload.awsS3Key',
            'fof-upload.awsS3Secret',
            'fof-upload.awsS3Bucket',
            'fof-upload.awsS3Region',
            'fof-upload.awsS3Endpoint',
            'fof-upload.awsS3CustomUrl',
            'fof-upload.awsS3UsePathStyleEndpoint',
            'fof-upload.awsS3ACL',
            'fof-upload.maxImageMegapixels',
            'fof-upload.mustResize',
            'fof-upload.resizeMaxWidth',
            'fof-upload.generateThumbnails',
            'fof-upload.thumbnailWebp',
            'fof-upload.thumbnailMaxWidth',
            'fof-upload.thumbnailQuality',
            'fof-upload.addsWatermarks',
            'fof-watermark_path',
            'fof-upload.watermarkPosition',
            'fof-upload.watermarkSizePercent',
            'fof-upload.watermarkOpacity',
            'fof-upload.watermarkPadding',
            'fof-upload.svgAnimateAllowed',
            'fof-upload.composerButtonVisiblity',
            'fof-upload.disableHotlinkProtection',
            'fof-upload.disableDownloadLogging',
        ];
    }

    /**
     * The admin page saves any setting it has no value for along with the first change made to another.
     */
    #[Test]
    public function every_setting_on_the_page_has_a_value_before_it_is_saved(): void
    {
        $payload = $this->payload();

        foreach ($this->settingsOnThePage() as $key) {
            $this->assertNotNull($payload[$key] ?? null, $key);
        }
    }

    #[Test]
    public function a_cleared_number_goes_back_to_its_default(): void
    {
        $defaults = [
            'fof-upload.maxFileSize'          => Util::DEFAULT_MAX_FILE_SIZE,
            'fof-upload.maxImageMegapixels'   => Util::DEFAULT_MAX_IMAGE_MEGAPIXELS,
            'fof-upload.resizeMaxWidth'       => Util::DEFAULT_MAX_IMAGE_WIDTH,
            'fof-upload.thumbnailMaxWidth'    => 1000,
            'fof-upload.thumbnailQuality'     => 80,
            'fof-upload.watermarkSizePercent' => 25,
            'fof-upload.watermarkOpacity'     => 100,
            'fof-upload.watermarkPadding'     => 10,
        ];

        foreach ($defaults as $key => $default) {
            $response = $this->send($this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json'            => [$key => ''],
            ]));

            $this->assertSame(204, $response->getStatusCode());
            $this->assertEquals($default, $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get($key), $key);
        }
    }

    #[Test]
    public function a_new_forum_shows_the_file_types_that_apply(): void
    {
        $this->assertSame(
            $this->app()->getContainer()->make(Util::class)->getMimeTypesConfiguration()->toArray(),
            json_decode($this->payload()['fof-upload.mimeTypes'], true)
        );
    }

    #[Test]
    public function showing_the_file_types_does_not_save_them(): void
    {
        $this->payload();

        $this->assertNull($this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get('fof-upload.mimeTypes'));
    }

    #[Test]
    public function saved_file_types_are_shown_as_saved(): void
    {
        $saved = json_encode(['^video\/mp4$' => ['adapter' => 'local', 'template' => 'file']]);

        $this->setting('fof-upload.mimeTypes', $saved);

        $this->assertSame($saved, $this->payload()['fof-upload.mimeTypes']);
    }

    #[Test]
    public function s3_without_a_bucket_is_not_set_up(): void
    {
        $this->expectException(ValidationException::class);

        $this->app()->getContainer()->make(Manager::class)->instantiate('aws-s3');
    }

    #[Test]
    public function rules_without_a_pattern_are_shown_to_be_corrected(): void
    {
        $saved = json_encode(['' => ['adapter' => 'local', 'template' => 'file']]);

        $this->setting('fof-upload.mimeTypes', $saved);

        $this->assertSame($saved, $this->payload()['fof-upload.mimeTypes']);
    }

    /**
     * @param array<array{string, string, 2?: string}> $permissions The label and slug of each file type, and the permission it had before.
     */
    private function savePermissions(array $permissions): void
    {
        $types = [];

        foreach ($permissions as $i => $permission) {
            $types["^test\/$i$"] = [
                'adapter'          => 'local',
                'template'         => 'file',
                'permission_label' => $permission[0],
                'permission_slug'  => $permission[1],
            ] + (isset($permission[2]) ? ['permission_from' => $permission[2]] : []);
        }

        $this->setting('fof-upload.mimeTypes', json_encode($types));
    }

    /**
     * @param array<string, int[]> $groups The groups that have each permission.
     */
    private function alreadySetUp(array $groups): void
    {
        $rows = [];

        foreach ($groups as $slug => $ids) {
            foreach ($ids as $id) {
                $rows[] = ['permission' => 'fof-upload.upload-mime.'.$slug, 'group_id' => $id];
            }
        }

        $this->prepareDatabase([
            Group::class       => [['id' => 5, 'name_singular' => 'Photographer', 'name_plural' => 'Photographers']],
            'group_permission' => $rows,
        ]);
        $this->setting('fof-upload.seededMimePermissions', json_encode(array_map('strval', array_keys($groups))));
    }

    /**
     * @return int[]
     */
    private function groupsWith(string $slug): array
    {
        return Permission::query()
            ->where('permission', 'fof-upload.upload-mime.'.$slug)
            ->orderBy('group_id')
            ->pluck('group_id')
            ->all();
    }

    #[Test]
    public function a_new_permission_is_given_to_members(): void
    {
        $this->savePermissions([['Images', 'images'], ['0', '0']]);
        $this->payload();

        $this->assertSame([Group::MEMBER_ID], $this->groupsWith('images'));
        $this->assertSame([Group::MEMBER_ID], $this->groupsWith('0'));
    }

    #[Test]
    public function a_permission_is_given_to_members_only_once(): void
    {
        $this->savePermissions([['Images', 'images'], ['图片', '']]);
        $this->alreadySetUp(['images' => [], '' => [Group::MODERATOR_ID]]);
        $this->payload();

        $this->assertSame([], $this->groupsWith('images'));
        $this->assertSame([Group::MODERATOR_ID], $this->groupsWith(''));
    }

    #[Test]
    public function a_file_type_keeps_its_groups_in_a_permission_of_its_own(): void
    {
        $this->savePermissions([['Images', 'images'], ['Photos', 'photos', 'images'], ['Scans', 'scans', '']]);
        $this->alreadySetUp(['images' => [Group::MODERATOR_ID, 5], '' => []]);
        $this->payload();

        $this->assertSame([Group::MODERATOR_ID, 5], $this->groupsWith('images'));
        $this->assertSame([Group::MODERATOR_ID, 5], $this->groupsWith('photos'));
        $this->assertSame([], $this->groupsWith('scans'));
    }

    /** @return array<string, array{int[], int[], int[]}> */
    public static function groupsInCommon(): array
    {
        return [
            'some groups'              => [[4, 5], [5], [5]],
            'no groups'                => [[4], [5], []],
            'members and moderators'   => [[Group::MEMBER_ID], [Group::MODERATOR_ID], [Group::MODERATOR_ID]],
            'moderators and everyone'  => [[Group::MODERATOR_ID], [Group::GUEST_ID], [Group::MODERATOR_ID]],
            'members and everyone'     => [[Group::MEMBER_ID], [Group::GUEST_ID], [Group::MEMBER_ID]],
            'members and nobody'       => [[Group::MEMBER_ID], [], []],
        ];
    }

    /**
     * @param int[] $first
     * @param int[] $second
     * @param int[] $common
     */
    #[Test]
    #[DataProvider('groupsInCommon')]
    public function file_types_that_come_to_share_a_permission_keep_the_groups_they_had_in_common(array $first, array $second, array $common): void
    {
        $this->savePermissions([['Media', 'media'], ['Media', 'media', '0'], ['Media', 'media', '00']]);
        $this->alreadySetUp(['0' => $first, '00' => $second]);
        $this->payload();

        $this->assertSame($common, $this->groupsWith('media'));
    }

    #[Test]
    public function a_new_permission_that_has_groups_is_left_alone(): void
    {
        $this->savePermissions([['Images', 'images']]);
        $this->prepareDatabase(['group_permission' => [['permission' => 'fof-upload.upload-mime.images', 'group_id' => Group::MODERATOR_ID]]]);
        $this->payload();

        $this->assertSame([Group::MODERATOR_ID], $this->groupsWith('images'));
    }

    #[Test]
    public function a_permission_that_is_set_up_does_not_take_groups_from_another(): void
    {
        $this->savePermissions([['Images', 'images'], ['Photos', 'photos', 'images']]);
        $this->alreadySetUp(['images' => [Group::MEMBER_ID], 'photos' => [Group::MODERATOR_ID]]);
        $this->payload();

        $this->assertSame([Group::MODERATOR_ID], $this->groupsWith('photos'));
    }

    #[Test]
    public function the_payload_names_every_permission_that_is_set_up(): void
    {
        $this->savePermissions([['Images', 'images']]);

        $this->assertSame(['images'], json_decode($this->payload()['fof-upload.seededMimePermissions'], true));
    }
}
