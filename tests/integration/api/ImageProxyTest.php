<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\SecureHttps\Tests\integration\api;

use Flarum\Extend;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use FoF\SecureHttps\Proxy\ImageFetcher;
use FoF\SecureHttps\Proxy\UrlGuard;
use FoF\SecureHttps\Proxy\UrlSigner;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;

class ImageProxyTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const PNG = "\x89PNG\r\n\x1a\n-png";

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-markdown', 'fof-secure-https');

        $this->extend(
            (new Extend\ServiceProvider())->register(ImageProxyTestProvider::class)
        );

        $this->setting('fof-secure-https.secret', 'test-secret');
    }

    private function proxyRequest(string $url, ?string $sig = null)
    {
        return $this->request('GET', '/api/fof/secure-https')->withQueryParams([
            'imgurl' => $url,
            'sig'    => $sig ?? hash_hmac('sha256', $url, 'test-secret'),
        ]);
    }

    private function proxy(string $url, ?string $sig = null)
    {
        return $this->send($this->proxyRequest($url, $sig));
    }

    private function renderedPost(string $content): string
    {
        $response = $this->send(
            $this->request('POST', '/api/discussions', [
                'authenticatedAs' => 1,
                'json'            => [
                    'data' => [
                        'type'       => 'discussions',
                        'attributes' => ['title' => 'Images', 'content' => $content],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $posts = array_filter(
            json_decode((string) $response->getBody(), true)['included'],
            fn (array $resource) => $resource['type'] === 'posts'
        );

        return reset($posts)['attributes']['contentHtml'];
    }

    #[Test]
    public function proxy_route_is_off_while_the_setting_is_off()
    {
        $this->setting('fof-secure-https.proxy', '0');

        $this->assertEquals(404, $this->proxy('http://images.example/a.png')->getStatusCode());
        $this->assertSame(0, ImageProxyTestProvider::$requests);
    }

    #[Test]
    public function guest_gets_a_signed_raster_image_with_hardening_headers()
    {
        $this->setting('fof-secure-https.proxy', '1');

        $response = $this->proxy('http://images.example/a.png');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeaderLine('Content-Type'));
        $this->assertSame((string) strlen(self::PNG), $response->getHeaderLine('Content-Length'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', $response->getHeaderLine('Content-Security-Policy'));
        $this->assertSame('private, max-age=86400', $response->getHeaderLine('Cache-Control'));
        $this->assertSame(self::PNG, (string) $response->getBody());
    }

    #[Test]
    public function unsigned_or_wrongly_signed_urls_are_refused()
    {
        $this->setting('fof-secure-https.proxy', '1');

        $this->assertEquals(404, $this->proxy('http://images.example/a.png', '')->getStatusCode());
        $this->assertEquals(404, $this->proxy('http://images.example/a.png', hash_hmac('sha256', 'http://images.example/b.png', 'test-secret'))->getStatusCode());
        $this->assertEquals(404, $this->send(
            $this->request('GET', '/api/fof/secure-https')->withQueryParams(['imgurl' => 'http://images.example/a.png'])
        )->getStatusCode());
        $this->assertSame(0, ImageProxyTestProvider::$requests);
    }

    #[Test]
    public function requests_made_by_the_proxy_itself_are_refused()
    {
        $this->setting('fof-secure-https.proxy', '1');

        $response = $this->send($this->proxyRequest('http://images.example/a.png')->withHeader(ImageFetcher::MARKER_HEADER, '1'));

        $this->assertEquals(404, $response->getStatusCode());
        $this->assertSame(0, ImageProxyTestProvider::$requests);
    }

    #[Test]
    public function svg_is_refused()
    {
        $this->setting('fof-secure-https.proxy', '1');

        $this->assertEquals(404, $this->proxy('http://images.example/evil.svg')->getStatusCode());
    }

    #[Test]
    public function private_and_missing_urls_are_refused()
    {
        $this->setting('fof-secure-https.proxy', '1');

        $this->assertEquals(404, $this->proxy('http://127.0.0.1/a.png')->getStatusCode());
        $this->assertEquals(404, $this->proxy('http://localhost/a.png')->getStatusCode());
        $this->assertEquals(404, $this->send($this->request('GET', '/api/fof/secure-https'))->getStatusCode());
        $this->assertSame(0, ImageProxyTestProvider::$requests);
    }

    #[Test]
    public function only_http_images_in_posts_are_proxied_with_a_signature()
    {
        $this->setting('fof-secure-https.proxy', '1');

        $html = $this->renderedPost("![a](http://images.example/a.png)\n\n![b](https://images.example/b.png)\n\n![c](http://localhost/assets/c.png)");
        $signer = $this->app()->getContainer()->make(UrlSigner::class);
        $expected = '/api/fof/secure-https?'.htmlspecialchars(http_build_query([
            'imgurl' => 'http://images.example/a.png',
            'sig'    => $signer->sign('http://images.example/a.png'),
        ]));

        $this->assertStringContainsString($expected, $html);
        $this->assertStringContainsString('src="https://images.example/b.png"', $html);
        $this->assertStringContainsString('src="https://localhost/assets/c.png"', $html);
    }

    #[Test]
    public function http_images_load_over_https_while_the_proxy_is_off()
    {
        $this->setting('fof-secure-https.proxy', '0');

        $html = $this->renderedPost("![a](http://images.example/a.png)\n\n![b](https://images.example/b.png)");

        $this->assertStringContainsString('class="securehttps-replaced" src="https://images.example/a.png"', $html);
        $this->assertStringContainsString('<img src="https://images.example/b.png"', $html);
        $this->assertStringNotContainsString('src="http://', $html);
        $this->assertSame(1, substr_count($html, 'securehttps-replaced'));
    }

    #[Test]
    public function forum_pages_only_allow_images_over_https()
    {
        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertContains("img-src 'self' https: data: blob:", $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function signing_key_is_not_sent_to_the_admin_frontend()
    {
        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertEquals(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('fof-secure-https.proxy', $body);
        $this->assertStringNotContainsString('test-secret', $body);
        $this->assertStringNotContainsString('fof-secure-https.secret', $body);
    }
}

class ImageProxyTestProvider extends AbstractServiceProvider
{
    public static int $requests = 0;

    public function register(): void
    {
        static::$requests = 0;

        $this->container->bind(ImageFetcher::class, function () {
            $handler = function ($request, array $options) {
                static::$requests++;

                $response = substr($request->getUri()->getPath(), -4) === '.svg'
                    ? new Response(200, ['Content-Type' => 'image/svg+xml'], '<svg onload="alert(1)"/>')
                    : new Response(200, ['Content-Type' => 'image/png'], ImageProxyTest::PNG);

                $options['sink']->write((string) $response->getBody());

                return Create::promiseFor($response);
            };

            return new ImageFetcher(new UrlGuard([], fn (string $host) => ['images.example' => ['93.184.215.14'], 'localhost' => ['127.0.0.1']][$host] ?? []), $handler);
        });
    }
}
