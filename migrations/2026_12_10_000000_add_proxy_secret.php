<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Str;

return [
    'up' => function (Builder $schema) {
        $settings = $schema->getConnection()->table('settings');

        // The signer may already have created one while the forum ran before this migration.
        if (!$settings->where('key', 'fof-secure-https.secret')->exists()) {
            $settings->insert(['key' => 'fof-secure-https.secret', 'value' => Str::random(64)]);
        }
    },
    'down' => function (Builder $schema) {
        $schema->getConnection()->table('settings')->where('key', 'fof-secure-https.secret')->delete();
    },
];
