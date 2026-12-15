<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\SecureHttps\Api\Controllers;

use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\SecureHttps\Exceptions\ImageNotFoundException;
use FoF\SecureHttps\Proxy\ImageFetcher;
use FoF\SecureHttps\Proxy\UrlSigner;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class GetImageUrlController implements RequestHandlerInterface
{
    /**
     * @var SettingsRepositoryInterface
     */
    protected $settings;

    /**
     * @var UrlSigner
     */
    protected $signer;

    /**
     * @var ImageFetcher
     */
    protected $fetcher;

    public function __construct(SettingsRepositoryInterface $settings, UrlSigner $signer, ImageFetcher $fetcher)
    {
        $this->settings = $settings;
        $this->signer = $signer;
        $this->fetcher = $fetcher;
    }

    /**
     * @throws \Flarum\User\Exception\PermissionDeniedException
     * @throws ImageNotFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->hasHeader(ImageFetcher::MARKER_HEADER)) {
            throw new ImageNotFoundException();
        }

        RequestUtil::getActor($request)->assertCan('viewForum');

        if (!(bool) $this->settings->get('fof-secure-https.proxy')) {
            throw new ImageNotFoundException();
        }

        $query = $request->getQueryParams();
        $url = Arr::get($query, 'imgurl');

        if (!is_string($url) || $url === '' || !$this->signer->verify($url, Arr::get($query, 'sig'))) {
            throw new ImageNotFoundException();
        }

        $image = $this->fetcher->fetch($url);

        return new Response(200, [
            'Content-Type'            => $image['type'],
            'Content-Length'          => (string) $image['body']->getSize(),
            // Private: the API stack adds the viewer's session cookie to this response.
            'Cache-Control'           => 'private, max-age=86400',
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], $image['body']);
    }
}
