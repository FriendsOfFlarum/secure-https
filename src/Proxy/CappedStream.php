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

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * Keeps the stored body bounded even where the failing write doesn't stop curl
 * (Guzzle before 7.17.5 on PHP 8); CURLOPT_MAXFILESIZE stops the transfer there.
 */
class CappedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * @var StreamInterface
     */
    private $stream;

    /**
     * @var int
     */
    private $limit;

    /**
     * @var int
     */
    private $written = 0;

    public function __construct(StreamInterface $stream, int $limit)
    {
        $this->stream = $stream;
        $this->limit = $limit;
    }

    public function write($string): int
    {
        $this->written += strlen($string);

        if ($this->written > $this->limit) {
            throw new \RuntimeException('Response body exceeds '.$this->limit.' bytes');
        }

        return $this->stream->write($string);
    }
}
