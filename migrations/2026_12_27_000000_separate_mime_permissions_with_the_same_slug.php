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

use Flarum\Group\Group;
use Illuminate\Database\Schema\Builder;

// Different labels could be saved with the same slug, an empty one for those without Latin letters or
// digits. They named one permission, of which the grid shows only the last label. Each gets its own,
// with the same groups.
return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();
        $prefix = 'fof-upload.upload-mime.';

        $setting = fn (string $key) => json_decode($db->table('settings')->where('key', $key)->value('value') ?? '', true) ?: [];

        $types = $setting('fof-upload.mimeTypes');
        $labels = [];
        $replaced = [];

        foreach ($types as $pattern => $config) {
            $label = is_array($config) ? mb_strtolower(trim((string) ($config['permission_label'] ?? ''))) : '';

            if ($label === '') {
                continue;
            }

            $slug = (string) ($config['permission_slug'] ?? '');

            if ($slug === '' || ($labels[$slug] ??= $label) !== $label) {
                $new = substr(sha1($label), 0, 12);
                $types[$pattern]['permission_slug'] = $new;
                $replaced[$new] ??= $slug;
            }
        }

        if (!$replaced) {
            return;
        }

        $db->transaction(function () use ($db, $prefix, $setting, $types, $replaced) {
            $seeded = array_map(strval(...), $setting('fof-upload.seededMimePermissions'));
            $new = array_map(strval(...), array_keys($replaced));

            foreach ($replaced as $slug => $old) {
                // One that was never set up would have been given to members.
                $groups = in_array($old, $seeded, true)
                    ? $db->table('group_permission')->where('permission', $prefix.$old)->pluck('group_id')->all()
                    : [Group::MEMBER_ID];

                $db->table('group_permission')->insert(
                    array_map(fn ($id) => ['group_id' => $id, 'permission' => $prefix.$slug], $groups)
                );
            }

            $db->table('settings')
                ->where('key', 'fof-upload.mimeTypes')
                ->update(['value' => json_encode($types, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);

            $db->table('settings')
                ->updateOrInsert(['key' => 'fof-upload.seededMimePermissions'], ['value' => json_encode([...$seeded, ...$new])]);
        });
    },
    'down' => function (Builder $schema) {
        // Their groups may differ by now, so they can't be one permission again.
    },
];
