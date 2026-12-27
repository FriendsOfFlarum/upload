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

namespace FoF\Upload\Listeners;

use Flarum\Group\Group;
use Flarum\Group\Permission;
use Flarum\Settings\Event\Deserializing;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Upload\Helpers\Util;
use FoF\Upload\Mime\MimeTypeDetector;
use Illuminate\Support\Collection;

class AddAvailableOptionsInAdmin
{
    public function __construct(
        protected Util $util,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function handle(Deserializing $event): void
    {
        $event->settings['fof-upload.availableUploadMethods'] = $this->util->getAvailableUploadMethods()->toArray();
        $event->settings['fof-upload.availableTemplates'] = $this->util->getAvailableTemplates()->toArray();
        $event->settings['fof-upload.php_ini.post_max_size'] = ini_get('post_max_size');
        $event->settings['fof-upload.php_ini.upload_max_filesize'] = ini_get('upload_max_filesize');
        $event->settings['fof-upload.fileinfo_available'] = MimeTypeDetector::fileinfoAvailable();

        // Not a registered default: a bucket that was never set means S3 isn't set up.
        $event->settings['fof-upload.awsS3Bucket'] ??= '';

        // Until file types are saved, the ones that apply depend on the installed adapters.
        if ($this->util->getJsonValue($event->settings['fof-upload.mimeTypes'] ?? null, collect())->filter()->isEmpty()) {
            $event->settings['fof-upload.mimeTypes'] = json_encode($this->util->defaultMimeTypes(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        // Expose mime-type permissions for dynamic frontend registration in the permission grid
        $mimePermissions = $this->util->getMimePermissions();
        $event->settings['fof-upload.mimePermissions'] = $mimePermissions->toArray();

        // Remembered, so that a permission an admin has since taken from every group isn't given out again.
        $seeded = array_map('strval', json_decode($this->settings->get('fof-upload.seededMimePermissions', '[]'), true) ?? []);
        $new = $mimePermissions->whereNotInStrict('slug', $seeded)->groupBy('slug');

        if ($new->isEmpty()) {
            return;
        }

        foreach ($new as $slug => $permissions) {
            $this->seedPermission((string) $slug, $permissions->pluck('from')->filter(fn ($from) => in_array($from, $seeded, true)));
        }

        $seeded = json_encode([...$seeded, ...$new->keys()->map(strval(...))]);

        $this->settings->set('fof-upload.seededMimePermissions', $seeded);
        $event->settings['fof-upload.seededMimePermissions'] = $seeded;
    }

    /**
     * Give a new permission to the groups that had every one of the permissions it replaces, or to members if it replaces none.
     *
     * @param Collection<int, string> $replaced Slugs of the permissions its file types had before.
     */
    protected function seedPermission(string $slug, Collection $replaced): void
    {
        // Someone has already chosen its groups.
        if ($this->groupsWith($slug) !== []) {
            return;
        }

        $groups = $replaced->isEmpty()
            ? [Group::MEMBER_ID]
            : $replaced->map($this->groupsWith(...))->reduce(fn (?array $all, array $groups) => $all === null ? $groups : $this->groupsInBoth($all, $groups));

        Permission::query()->insert(array_map(
            fn (int $id) => ['permission' => Util::MIME_PERMISSION_PREFIX.$slug, 'group_id' => $id],
            array_values($groups)
        ));
    }

    /**
     * Every user counts as a guest, and every registered one as a member, whichever other groups they are in.
     *
     * @param int[] $a
     * @param int[] $b
     *
     * @return int[]
     */
    protected function groupsInBoth(array $a, array $b): array
    {
        foreach ([Group::GUEST_ID, Group::MEMBER_ID] as $everyone) {
            if (in_array($everyone, $a, true)) {
                return $b;
            }

            if (in_array($everyone, $b, true)) {
                return $a;
            }
        }

        return array_intersect($a, $b);
    }

    /**
     * @return int[]
     */
    protected function groupsWith(string $slug): array
    {
        return Permission::query()
            ->where('permission', Util::MIME_PERMISSION_PREFIX.$slug)
            ->pluck('group_id')
            ->all();
    }
}
