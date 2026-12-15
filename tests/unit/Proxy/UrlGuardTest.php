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
use FoF\SecureHttps\Proxy\UrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class UrlGuardTest extends TestCase
{
    const DNS = [
        'images.example'   => ['93.184.215.14'],
        'dual.example'     => ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
        'localhost'        => ['127.0.0.1'],
        'internal.example' => ['10.1.2.3'],
        'mixed.example'    => ['93.184.215.14', 'fd00::1'],
        'later.example'    => ['93.184.215.14', '93.184.215.15', '10.0.0.1'],
        'forum.example'    => ['93.184.215.20'],
    ];

    private function guard(): UrlGuard
    {
        return new UrlGuard(['Forum.Example'], function (string $host) {
            return self::DNS[$host] ?? [];
        });
    }

    #[Test]
    public function public_host_is_allowed_with_its_vetted_addresses()
    {
        $this->assertSame(
            ['scheme' => 'http', 'host' => 'images.example', 'port' => 80, 'ips' => ['93.184.215.14']],
            $this->guard()->check('http://images.example/a.png')
        );
        $this->assertSame(self::DNS['dual.example'], $this->guard()->check('https://dual.example/a.png')['ips']);
    }

    #[Test]
    public function https_and_public_ip_literals_are_allowed()
    {
        $this->assertSame(443, $this->guard()->check('https://93.184.215.14/a.png')['port']);
        $this->assertSame(['2606:2800:21f:cb07:6820:80da:af6b:8b2c'], $this->guard()->check('http://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]/a.png')['ips']);
    }

    #[Test]
    public function forum_ip_literal_is_refused_however_it_is_written()
    {
        $guard = new UrlGuard(['[2606:2800:21f:cb07::1]'], function () {
            return [];
        });

        $this->expectException(ImageNotFoundException::class);

        $guard->check('http://[2606:2800:21F:CB07:0:0:0:1]/a.png');
    }

    public static function blockedUrls(): array
    {
        return [
            'forum itself'          => ['http://forum.example/api/fof/secure-https?imgurl=x'],
            'forum, trailing dot'   => ['http://FORUM.example./a.png'],
            'loopback name'         => ['http://localhost/a.png'],
            'name to private'       => ['http://internal.example/a.png'],
            'name to mixed'         => ['http://mixed.example/a.png'],
            'private answer later'  => ['http://later.example/a.png'],
            'unresolvable'          => ['http://nowhere.example/a.png'],
            'loopback v4'           => ['http://127.0.0.1/a.png'],
            'loopback v4 other'     => ['http://127.1.2.3/a.png'],
            'unspecified'           => ['http://0.0.0.0/a.png'],
            'private 10'            => ['http://10.0.0.1/a.png'],
            'private 172'           => ['http://172.16.5.4/a.png'],
            'private 192'           => ['http://192.168.1.1/a.png'],
            'cgnat'                 => ['http://100.64.0.1/a.png'],
            'link local / metadata' => ['http://169.254.169.254/latest/meta-data'],
            'loopback v6'           => ['http://[::1]/a.png'],
            'mapped v4 loopback'    => ['http://[::ffff:127.0.0.1]/a.png'],
            'translated v4'         => ['http://[::ffff:0:7f00:1]/a.png'],
            'unique local v6'       => ['http://[fd00::1]/a.png'],
            'link local v6'         => ['http://[fe80::1]/a.png'],
            'nat64 private'         => ['http://[64:ff9b::a00:1]/a.png'],
            '6to4'                  => ['http://[2002:7f00:1::]/a.png'],
            'benchmarking v6'       => ['http://[2001:2::1]/a.png'],
            'segment routing v6'    => ['http://[5f00::1]/a.png'],
            'documentation v6'      => ['http://[3fff::1]/a.png'],
            'other scheme'          => ['file:///etc/passwd'],
            'gopher'                => ['gopher://images.example/a.png'],
            'no scheme'             => ['//images.example/a.png'],
            'credentials'           => ['http://user:pass@images.example/a.png'],
            'non-web port'          => ['http://images.example:6379/a.png'],
            'garbage'               => ['not a url'],
        ];
    }

    #[Test]
    #[DataProvider('blockedUrls')]
    public function non_public_or_unsupported_urls_are_refused(string $url)
    {
        $this->expectException(ImageNotFoundException::class);

        $this->guard()->check($url);
    }
}
