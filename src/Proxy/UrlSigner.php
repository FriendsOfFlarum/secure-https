<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\SecureHttps\Proxy;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Support\Str;

/**
 * A valid signature proves the formatter produced the URL at some point; it does not expire
 * and is not tied to a post.
 */
class UrlSigner
{
    const SETTING = 'fof-secure-https.secret';

    /**
     * @var SettingsRepositoryInterface
     */
    protected $settings;

    public function __construct(SettingsRepositoryInterface $settings)
    {
        $this->settings = $settings;
    }

    public function sign(string $url): string
    {
        return hash_hmac('sha256', $url, $this->secret());
    }

    /**
     * @param mixed $signature
     */
    public function verify(string $url, $signature): bool
    {
        return is_string($signature) && hash_equals($this->sign($url), $signature);
    }

    protected function secret(): string
    {
        $secret = (string) $this->settings->get(self::SETTING);

        if ($secret === '') {
            $secret = Str::random(64);

            try {
                $this->settings->set(self::SETTING, $secret);
            } catch (\Exception $e) {
                // Another request stored its secret first; links rendered with this one fail until the next render.
            }
        }

        return $secret;
    }
}
