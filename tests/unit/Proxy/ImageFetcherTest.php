<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\SecureHttps\Tests\unit\Proxy;

use Flarum\Testing\unit\TestCase;
use FoF\SecureHttps\Exceptions\ImageNotFoundException;
use FoF\SecureHttps\Proxy\ImageFetcher;
use FoF\SecureHttps\Proxy\UrlGuard;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

class ImageFetcherTest extends TestCase
{
    const PNG = "\x89PNG\r\n\x1a\n-rest-of-png";
    const GIF = 'GIF89a-rest-of-gif';

    /**
     * @var array
     */
    private $requests = [];

    private function fetcher(array $responses, ?float $timeout = null): ImageFetcher
    {
        $this->requests = [];
        $requests = &$this->requests;

        $handler = function ($request, array $options) use (&$responses, &$requests) {
            $requests[] = ['request' => $request, 'url' => (string) $request->getUri(), 'options' => $options];
            $next = array_shift($responses);

            // MockHandler passes queued exceptions to on_headers, which real handlers never do.
            if ($next instanceof \Throwable) {
                return Create::rejectionFor($next);
            }

            return (new MockHandler([$next]))($request, $options);
        };

        $guard = new UrlGuard(['forum.example'], function (string $host) {
            return [
                'images.example'   => ['93.184.215.14'],
                'cdn.example'      => ['93.184.215.15'],
                'dual.example'     => ['93.184.215.16', '93.184.215.17', '2606:2800:21f:cb07:6820:80da:af6b:8b2c', '2606:2800:21f:cb07:6820:80da:af6b:8b2d'],
                'internal.example' => ['10.0.0.5'],
            ][$host] ?? [];
        });

        $fetcher = new ImageFetcher($guard, $handler);

        if ($timeout !== null) {
            (function () use ($timeout) {
                $this->timeout = $timeout;
            })->call($fetcher);
        }

        return $fetcher;
    }

    /**
     * @test
     */
    public function it_returns_a_raster_image()
    {
        $image = $this->fetcher([new Response(200, ['Content-Type' => 'image/PNG; charset=binary'], self::PNG)])
            ->fetch('http://images.example/a.png');

        $this->assertSame('image/png', $image['type']);
        $this->assertSame(self::PNG, (string) $image['body']);

        $options = $this->requests[0]['options'];
        $this->assertSame('', $options['proxy']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertLessThanOrEqual(ImageFetcher::TIMEOUT, $options['timeout']);
        $this->assertSame('1', $this->requests[0]['request']->getHeaderLine(ImageFetcher::MARKER_HEADER));
    }

    /**
     * @test
     */
    public function it_pins_the_connection_to_the_vetted_address()
    {
        if (!defined('CURLOPT_CONNECT_TO')) {
            $this->markTestSkipped('ext-curl is not loaded');
        }

        $this->fetcher([new Response(200, ['Content-Type' => 'image/png'], self::PNG)])->fetch('https://images.example/a.png');

        $this->assertSame(['::93.184.215.14:443'], $this->requests[0]['options']['curl'][CURLOPT_CONNECT_TO]);
    }

    /**
     * @test
     */
    public function it_tries_the_next_vetted_address_when_one_cannot_be_reached()
    {
        if (!defined('CURLOPT_CONNECT_TO')) {
            $this->markTestSkipped('ext-curl is not loaded');
        }

        $image = $this->fetcher([
            new ConnectException('unreachable', new Request('GET', 'http://dual.example/a.png')),
            new Response(200, ['Content-Type' => 'image/png'], self::PNG),
        ])->fetch('http://dual.example/a.png');

        $this->assertSame(self::PNG, (string) $image['body']);
        $this->assertSame(['::93.184.215.16:80'], $this->requests[0]['options']['curl'][CURLOPT_CONNECT_TO]);
        $this->assertSame(['::[2606:2800:21f:cb07:6820:80da:af6b:8b2c]:80'], $this->requests[1]['options']['curl'][CURLOPT_CONNECT_TO]);
        $this->assertSame(ImageFetcher::MAX_BYTES, $this->requests[1]['options']['curl'][CURLOPT_MAXFILESIZE]);
    }

    /**
     * @test
     */
    public function it_follows_redirects_to_public_hosts_and_checks_each_hop()
    {
        $image = $this->fetcher([
            new Response(301, ['Location' => 'https://cdn.example/b.gif']),
            new Response(302, ['Location' => '/c.gif']),
            new Response(200, ['Content-Type' => 'image/gif'], self::GIF),
        ])->fetch('http://images.example/a.gif');

        $this->assertSame(self::GIF, (string) $image['body']);
        $this->assertSame(
            ['http://images.example/a.gif', 'https://cdn.example/b.gif', 'https://cdn.example/c.gif'],
            array_column($this->requests, 'url')
        );
    }

    public function refusedRedirects(): array
    {
        return [
            'private address' => ['http://internal.example/admin'],
            'the forum'       => ['https://forum.example/api/fof/secure-https?imgurl=http%3A%2F%2Fimages.example%2Fa.png'],
            'malformed'       => ['http://a b.example:99999/'],
        ];
    }

    /**
     * @test
     *
     * @dataProvider refusedRedirects
     */
    public function it_refuses_a_bad_redirect_without_following_it(string $location)
    {
        $fetcher = $this->fetcher([
            new Response(302, ['Location' => $location]),
            new Response(200, ['Content-Type' => 'image/png'], self::PNG),
        ]);

        try {
            $fetcher->fetch('http://images.example/a.png');
            $this->fail('Expected the redirect to be refused');
        } catch (ImageNotFoundException $e) {
            $this->assertCount(1, $this->requests);
        }
    }

    /**
     * @test
     */
    public function it_stops_after_too_many_redirects()
    {
        $responses = array_fill(0, ImageFetcher::MAX_REDIRECTS + 1, new Response(302, ['Location' => 'http://images.example/again']));
        $responses[] = new Response(200, ['Content-Type' => 'image/png'], self::PNG);

        try {
            $this->fetcher($responses)->fetch('http://images.example/a.png');
            $this->fail('Expected the redirect chain to be refused');
        } catch (ImageNotFoundException $e) {
            $this->assertCount(ImageFetcher::MAX_REDIRECTS + 1, $this->requests);
        }
    }

    /**
     * @test
     */
    public function it_sends_no_request_when_too_little_time_is_left()
    {
        try {
            $this->fetcher([new Response(200, ['Content-Type' => 'image/png'], self::PNG)], ImageFetcher::MIN_HOP_TIME / 2)
                ->fetch('http://images.example/a.png');
            $this->fail('Expected the fetch to be refused');
        } catch (ImageNotFoundException $e) {
            $this->assertCount(0, $this->requests);
        }
    }

    public function refusedResponses(): array
    {
        return [
            'svg'              => [new Response(200, ['Content-Type' => 'image/svg+xml'], '<svg onload="alert(1)"/>')],
            'html'             => [new Response(200, ['Content-Type' => 'text/html'], '<script>alert(1)</script>')],
            'html as png'      => [new Response(200, ['Content-Type' => 'image/png'], '<script>alert(1)</script>')],
            'gif as png'       => [new Response(200, ['Content-Type' => 'image/png'], self::GIF)],
            'avif in minor'    => [new Response(200, ['Content-Type' => 'image/avif'], "\x00\x00\x00\x14ftypmif1avifmif1")],
            'avif truncated'   => [new Response(200, ['Content-Type' => 'image/avif'], "\x00\x00\x00\x40ftypavif\x00\x00\x00\x00")],
            'no type'          => [new Response(200, [], self::PNG)],
            'empty'            => [new Response(200, ['Content-Type' => 'image/png'], '')],
            'not found'        => [new Response(404, ['Content-Type' => 'image/png'], self::PNG)],
            'server error'     => [new Response(500, ['Content-Type' => 'image/png'], self::PNG)],
            'declared too big' => [new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => (string) (ImageFetcher::MAX_BYTES + 1)], self::PNG)],
            'too big'          => [new Response(200, ['Content-Type' => 'image/png'], self::PNG.str_repeat('x', ImageFetcher::MAX_BYTES))],
            'compressed'       => [new Response(200, ['Content-Type' => 'image/png', 'Content-Encoding' => 'gzip'], self::PNG)],
        ];
    }

    /**
     * @test
     *
     * @dataProvider refusedResponses
     */
    public function it_refuses_anything_but_a_bounded_raster_image(Response $response)
    {
        $this->expectException(ImageNotFoundException::class);

        $this->fetcher([$response])->fetch('http://images.example/a');
    }

    public function acceptedFormats(): array
    {
        return [
            'jpeg'            => ['image/jpeg', "\xFF\xD8\xFF\xE0jfif"],
            'webp'            => ['image/webp', 'RIFF1234WEBPVP8 '],
            'avif'            => ['image/avif', "\x00\x00\x00\x14ftypavif\x00\x00\x00\x00mif1"],
            'avif compatible' => ['image/avif', "\x00\x00\x00\x18ftypmif1\x00\x00\x00\x00mif1avif"],
            'bmp'             => ['image/bmp', 'BM1234'],
            'bmp (nginx)'     => ['image/x-ms-bmp', 'BM1234'],
            'ico'             => ['image/x-icon', "\x00\x00\x01\x00\x01"],
            'apng'            => ['image/apng', self::PNG],
        ];
    }

    /**
     * @test
     *
     * @dataProvider acceptedFormats
     */
    public function it_accepts_each_raster_format(string $type, string $bytes)
    {
        $image = $this->fetcher([new Response(200, ['Content-Type' => $type], $bytes)])->fetch('http://images.example/a');

        $this->assertSame($type, $image['type']);
        $this->assertSame($bytes, (string) $image['body']);
    }

    /**
     * @test
     */
    public function it_refuses_a_private_address_without_sending_a_request()
    {
        try {
            $this->fetcher([new Response(200, ['Content-Type' => 'image/png'], self::PNG)])->fetch('http://127.0.0.1/a.png');
            $this->fail('Expected the URL to be refused');
        } catch (ImageNotFoundException $e) {
            $this->assertCount(0, $this->requests);
        }
    }
}
