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

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\SecureHttps\Proxy\UrlGuard;
use FoF\SecureHttps\Proxy\UrlSigner;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

class FormatImages
{
    /**
     * @var SettingsRepositoryInterface
     */
    protected $settings;

    /**
     * @var UrlGenerator
     */
    protected $url;

    /**
     * @var UrlSigner
     */
    protected $signer;

    public function __construct(SettingsRepositoryInterface $settings, UrlGenerator $url, UrlSigner $signer)
    {
        $this->settings = $settings;
        $this->url = $url;
        $this->signer = $signer;
    }

    /**
     * @param Renderer $renderer
     * @param mixed    $context
     * @param string   $xml
     *
     * @return string $xml to be unparsed
     */
    public function __invoke(Renderer $renderer, $context, string $xml)
    {
        if ((bool) $this->settings->get('fof-secure-https.proxy')) {
            $forumHost = UrlGuard::normalizeHost((string) parse_url($this->url->to('forum')->base(), PHP_URL_HOST));

            $xml = Utils::replaceAttributes($xml, 'IMG', function ($attributes) use ($forumHost) {
                if (!isset($attributes['src']) || stripos($attributes['src'], 'http://') !== 0) {
                    return $attributes;
                }

                // The proxy refuses the forum's own host, and the forum is served over https anyway.
                if (UrlGuard::normalizeHost((string) parse_url($attributes['src'], PHP_URL_HOST)) === $forumHost) {
                    $attributes['src'] = 'https://'.substr($attributes['src'], 7);

                    return $attributes;
                }

                $attributes['src'] = $this->url->to('api')->route('fof.secure-https.imgurl').'?'.http_build_query([
                    'imgurl' => $attributes['src'],
                    'sig'    => $this->signer->sign($attributes['src']),
                ], '', '&');

                return $attributes;
            });
        }

        return $xml;
    }
}
