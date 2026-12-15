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

use FoF\SecureHttps\Exceptions\ImageNotFoundException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class ImageFetcher
{
    /**
     * Sent on every fetch so the proxy route can refuse requests that loop back to the forum.
     */
    const MARKER_HEADER = 'X-FoF-Secure-Https-Proxy';

    const MAX_BYTES = 10485760;

    const MAX_REDIRECTS = 3;

    /**
     * Seconds for every connection and transfer of one fetch, redirects included.
     * DNS lookups run before each hop and are only checked against it afterwards.
     */
    const TIMEOUT = 10.0;

    const CONNECT_TIMEOUT = 5.0;

    /**
     * Below this, Guzzle's millisecond conversion can round a timeout down to 0, which curl reads as none.
     */
    const MIN_HOP_TIME = 0.5;

    /**
     * No SVG: it can carry script that would run on the forum's origin.
     */
    const SIGNATURES = [
        'image/apng'               => ["\x89PNG\r\n\x1a\n"],
        'image/avif'               => [],
        'image/bmp'                => ['BM'],
        'image/x-ms-bmp'           => ['BM'],
        'image/gif'                => ['GIF87a', 'GIF89a'],
        'image/jpeg'               => ["\xFF\xD8\xFF"],
        'image/png'                => ["\x89PNG\r\n\x1a\n"],
        'image/vnd.microsoft.icon' => ["\x00\x00\x01\x00"],
        'image/webp'               => [],
        'image/x-icon'             => ["\x00\x00\x01\x00"],
    ];

    /**
     * @var UrlGuard
     */
    protected $guard;

    /**
     * @var callable|null
     */
    protected $handler;

    /**
     * @var float
     */
    protected $timeout = self::TIMEOUT;

    public function __construct(UrlGuard $guard, ?callable $handler = null)
    {
        $this->guard = $guard;
        $this->handler = $handler;
    }

    /**
     * @throws ImageNotFoundException when the URL may not be fetched or is not an allowed image
     *
     * @return array{type: string, body: StreamInterface}
     */
    public function fetch(string $url): array
    {
        // Only the curl handler can pin the connection to the vetted address.
        if ($this->handler === null && !defined('CURLOPT_CONNECT_TO')) {
            throw new ImageNotFoundException();
        }

        $client = new Client(['handler' => HandlerStack::create($this->handler ?: new CurlHandler())]);
        $deadline = microtime(true) + $this->timeout;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if ($deadline - microtime(true) < self::MIN_HOP_TIME) {
                throw new ImageNotFoundException();
            }

            $target = $this->guard->check($url);

            list($response, $body) = $this->request($client, $url, $target, $deadline);
            $status = $response->getStatusCode();

            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                try {
                    $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->getHeaderLine('Location')));
                } catch (\InvalidArgumentException $e) {
                    throw new ImageNotFoundException();
                }

                continue;
            }

            $type = static::mediaType($response);
            $size = $body->getSize();

            if ($status !== 200 || !$size || $size > self::MAX_BYTES || !static::looksLike($type, $body)) {
                throw new ImageNotFoundException();
            }

            $body->rewind();

            return ['type' => $type, 'body' => $body];
        }

        throw new ImageNotFoundException();
    }

    /**
     * @param array{scheme: string, host: string, port: int, ips: string[]} $target
     *
     * @return array{0: ResponseInterface, 1: StreamInterface}
     */
    protected function request(Client $client, string $url, array $target, float $deadline): array
    {
        $ips = static::candidates($target['ips']);

        foreach ($ips as $i => $ip) {
            $remaining = $deadline - microtime(true);

            if ($remaining < self::MIN_HOP_TIME) {
                throw new ImageNotFoundException();
            }

            $body = new Stream(fopen('php://temp', 'w+'));
            $options = $this->options($ip, $target['port'], $remaining, $deadline, new CappedStream($body, self::MAX_BYTES));

            try {
                return [$client->request('GET', $url, $options), $body];
            } catch (ConnectException $e) {
                if ($i === count($ips) - 1) {
                    throw new ImageNotFoundException();
                }
            } catch (\Exception $e) {
                throw new ImageNotFoundException();
            }
        }

        throw new ImageNotFoundException();
    }

    protected function options(string $ip, int $port, float $remaining, float $deadline, StreamInterface $sink): array
    {
        $options = [
            'allow_redirects' => false,
            'http_errors'     => false,
            'proxy'           => '',
            'decode_content'  => false,
            'connect_timeout' => min(self::CONNECT_TIMEOUT, $remaining),
            'timeout'         => $remaining,
            'sink'            => $sink,
            'headers'         => [
                'Accept'            => 'image/*',
                'Accept-Encoding'   => 'identity',
                self::MARKER_HEADER => '1',
            ],
            'on_headers' => function (ResponseInterface $response) {
                if ($response->getStatusCode() !== 200) {
                    return;
                }

                $encoding = strtolower($response->getHeaderLine('Content-Encoding'));

                if (
                    !array_key_exists(static::mediaType($response), self::SIGNATURES)
                    || (int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES
                    || ($encoding !== '' && $encoding !== 'identity')
                ) {
                    throw new ImageNotFoundException();
                }
            },
            'progress' => function ($downloadTotal, $downloaded) use ($deadline) {
                if ($downloaded > self::MAX_BYTES || microtime(true) > $deadline) {
                    throw new ImageNotFoundException();
                }
            },
        ];

        if (defined('CURLOPT_CONNECT_TO')) {
            $host = strpos($ip, ':') !== false ? '['.$ip.']' : $ip;

            $options['curl'] = [
                // An empty source host and port match whatever curl reads from the URL.
                CURLOPT_CONNECT_TO  => ['::'.$host.':'.$port],
                // Guzzle before 7.17.5 lets a sink exception through, which PHP 8's curl ignores.
                CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            ];
        }

        return $options;
    }

    /**
     * The first IPv4 and the first IPv6 address: one attempt per address family.
     *
     * @param string[] $ips
     *
     * @return string[]
     */
    protected static function candidates(array $ips): array
    {
        $v4 = $v6 = null;

        foreach ($ips as $ip) {
            if (strpos($ip, ':') === false) {
                $v4 = $v4 ?? $ip;
            } else {
                $v6 = $v6 ?? $ip;
            }
        }

        return array_values(array_filter([$v4, $v6]));
    }

    protected static function mediaType(ResponseInterface $response): string
    {
        return strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
    }

    protected static function looksLike(string $type, StreamInterface $body): bool
    {
        if (!array_key_exists($type, self::SIGNATURES)) {
            return false;
        }

        $body->rewind();
        $head = $body->read(16);

        if ($type === 'image/webp') {
            return substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP';
        }

        if ($type === 'image/avif') {
            return static::isAvif($head, $body);
        }

        foreach (self::SIGNATURES[$type] as $signature) {
            if (strncmp($head, $signature, strlen($signature)) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ftyp box: size, "ftyp", major brand, minor version, then 4-byte compatible brands.
     */
    protected static function isAvif(string $head, StreamInterface $body): bool
    {
        if (strlen($head) < 16 || substr($head, 4, 4) !== 'ftyp') {
            return false;
        }

        $size = unpack('N', substr($head, 0, 4))[1];

        if ($size < 16 || $size > 4096) {
            return false;
        }

        $body->rewind();
        $box = $body->read($size);

        if (strlen($box) !== $size) {
            return false;
        }

        $brands = [substr($box, 8, 4)];

        for ($offset = 16; $offset + 4 <= $size; $offset += 4) {
            $brands[] = substr($box, $offset, 4);
        }

        return (bool) array_intersect(['avif', 'avis'], $brands);
    }
}
