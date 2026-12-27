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
use FoF\Upload\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ResizeWidthTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use UploadFileTrait;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-upload');
    }

    public static function unusableWidths(): array
    {
        return ['zero' => ['0'], 'negative' => ['-5'], 'empty' => ['']];
    }

    #[Test]
    #[DataProvider('unusableWidths')]
    public function an_image_is_not_resized_to_an_unusable_width(string $width): void
    {
        $this->setting('fof-upload.mustResize', '1');
        $this->setting('fof-upload.resizeMaxWidth', $width);

        $response = $this->send($this->request('POST', '/api/fof/upload', [
            'authenticatedAs' => 1,
            'multipart'       => [$this->uploadFile($this->fixtures('MilkyWay.jpg'))],
        ]));

        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        [$width, $height] = getimagesize($this->fixtures('MilkyWay.jpg'));
        $image = json_decode($body, true)['data'][0]['attributes'];

        $this->assertSame([$width, $height], [$image['imageWidth'], $image['imageHeight']]);
    }
}
