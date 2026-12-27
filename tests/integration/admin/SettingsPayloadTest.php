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
use Flarum\Settings\Event\Deserializing;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use FoF\Upload\Adapters\Manager;
use FoF\Upload\Helpers\Util;
use Illuminate\Contracts\Events\Dispatcher;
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
}
