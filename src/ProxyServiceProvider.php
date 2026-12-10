<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\SecureHttps;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Http\UrlGenerator;
use FoF\SecureHttps\Proxy\UrlGuard;

class ProxyServiceProvider extends AbstractServiceProvider
{
    public function register()
    {
        $this->container->bind(UrlGuard::class, function ($container) {
            $host = parse_url($container->make(UrlGenerator::class)->to('forum')->base(), PHP_URL_HOST);

            return new UrlGuard($host ? [$host] : []);
        });
    }
}
