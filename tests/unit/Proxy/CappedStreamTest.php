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
use FoF\SecureHttps\Proxy\CappedStream;
use GuzzleHttp\Psr7\Stream;
use PHPUnit\Framework\Attributes\Test;

class CappedStreamTest extends TestCase
{
    #[Test]
    public function it_refuses_writes_past_the_limit()
    {
        $inner = new Stream(fopen('php://temp', 'w+'));
        $stream = new CappedStream($inner, 10);

        $this->assertSame(6, $stream->write('123456'));
        $this->assertSame(4, $stream->write('7890'));

        $this->expectException(\RuntimeException::class);

        try {
            $stream->write('x');
        } finally {
            $this->assertSame('1234567890', (string) $inner);
        }
    }
}
