<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\SecureHttps\Listeners;

use Flarum\Settings\Event\Deserializing;
use FoF\SecureHttps\Proxy\UrlSigner;

/**
 * The admin frontend never needs the signing key, so it stays out of the payload.
 */
class HideProxySecret
{
    public function handle(Deserializing $event): void
    {
        unset($event->settings[UrlSigner::SETTING]);
    }
}
