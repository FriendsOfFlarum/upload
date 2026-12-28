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

namespace FoF\Upload\Access;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The files an actor may see where another model relates to them. The files
 * listing has its own, narrower rules in FileResource::scope().
 */
class ScopeFileVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        $query->where(function (Builder $query) use ($actor) {
            // A guest's id is 0, which no file has.
            $query->where('actor_id', $actor->id);

            if ($actor->hasPermission('fof-upload.upload-shared-files')) {
                $query->orWhere('shared', true);
            } elseif ($actor->hasPermission('fof-upload.access-shared-files')) {
                $query->orWhere(fn (Builder $query) => $query->where('shared', true)->where('hidden', false));
            }
        });
    }
}
