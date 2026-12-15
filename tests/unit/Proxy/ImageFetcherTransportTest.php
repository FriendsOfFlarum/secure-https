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
use PHPUnit\Framework\Attributes\Test;

/**
 * Runs the real curl handler against a local server. The guard refuses loopback,
 * so a stub pins every host to it.
 */
class ImageFetcherTransportTest extends TestCase
{
    /**
     * @var resource|null
     */
    private static $server;

    /**
     * @var int
     */
    private static $port;

    public static function setUpBeforeClass(): void
    {
        if (!defined('CURLOPT_CONNECT_TO')) {
            return;
        }

        for ($attempt = 0; $attempt < 5 && !self::$server; $attempt++) {
            self::$port = random_int(20000, 40000);
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:'.self::$port, __DIR__.'/../../fixtures/image-server.php'],
                [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes
            );

            for ($wait = 0; $wait < 50; $wait++) {
                if (@fsockopen('127.0.0.1', self::$port)) {
                    self::$server = $process;

                    break;
                }

                usleep(100000);
            }

            if (!self::$server) {
                proc_terminate($process);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            self::$server = null;
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!self::$server) {
            $this->markTestSkipped('ext-curl or a local PHP server is not available');
        }
    }

    private function fetcher(): ImageFetcher
    {
        $port = self::$port;

        $guard = new class($port) extends UrlGuard {
            private $port;

            public function __construct(int $port)
            {
                parent::__construct();
                $this->port = $port;
            }

            public function check(string $url): array
            {
                return ['scheme' => 'http', 'host' => 'images.invalid', 'port' => $this->port, 'ips' => ['127.0.0.1']];
            }
        };

        return new ImageFetcher($guard);
    }

    #[Test]
    public function it_connects_to_the_pinned_address_and_keeps_the_host_name()
    {
        $image = $this->fetcher()->fetch('http://images.invalid/ok.png');

        $this->assertSame('image/png', $image['type']);
        $this->assertStringEndsWith('host=images.invalid', (string) $image['body']);
    }

    #[Test]
    public function it_stops_an_endless_download_at_the_size_cap()
    {
        $start = microtime(true);

        try {
            $this->fetcher()->fetch('http://images.invalid/endless.png');
            $this->fail('Expected the download to be refused');
        } catch (ImageNotFoundException $e) {
            $this->assertLessThan(ImageFetcher::TIMEOUT / 2, microtime(true) - $start);
        }
    }
}
