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

/**
 * The fetcher connects only to the addresses vetted here, so a second DNS
 * answer cannot point the request somewhere else.
 */
class UrlGuard
{
    const PORTS = [80, 443];

    /**
     * Ranges that are not globally reachable, or that embed an IPv4 address.
     */
    const BLOCKED_RANGES = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/96',
        '::ffff:0:0/96',
        '::ffff:0:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '100:0:0:1::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        '5f00::/16',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    /**
     * @var \Closure(string): string[]
     */
    protected \Closure $resolver;

    /**
     * @var string[]
     */
    protected array $ownHosts;

    /**
     * @param string[] $ownHosts host names the forum itself answers on
     */
    public function __construct(array $ownHosts = [], ?callable $resolver = null)
    {
        $this->ownHosts = array_map(static::normalizeHost(...), $ownHosts);
        $this->resolver = $resolver === null ? static::resolve(...) : $resolver(...);
    }

    /**
     * @throws ImageNotFoundException when the URL may not be fetched
     *
     * @return array{scheme: string, host: string, port: int, ips: string[]}
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new ImageNotFoundException();
        }

        $scheme = strtolower($parts['scheme'] ?? '');

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new ImageNotFoundException();
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        if (!in_array($port, self::PORTS, true)) {
            throw new ImageNotFoundException();
        }

        $host = static::normalizeHost($parts['host']);

        if (in_array($host, $this->ownHosts, true)) {
            throw new ImageNotFoundException();
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_values(array_unique(($this->resolver)($host)));

        if (empty($ips)) {
            throw new ImageNotFoundException();
        }

        foreach ($ips as $ip) {
            if (!static::isPublicIp($ip)) {
                throw new ImageNotFoundException();
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ips' => $ips];
    }

    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        foreach (self::BLOCKED_RANGES as $range) {
            if (static::inRange($packed, $range)) {
                return false;
            }
        }

        return true;
    }

    protected static function inRange(string $packed, string $range): bool
    {
        [$subnet, $bits] = explode('/', $range);
        $subnet = inet_pton($subnet);

        if (strlen($subnet) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);

        if (substr($packed, 0, $bytes) !== substr($subnet, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($subnet[$bytes]) & $mask);
    }

    public static function normalizeHost(string $host): string
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        $packed = filter_var($host, FILTER_VALIDATE_IP) ? @inet_pton($host) : false;

        return $packed === false ? $host : (string) inet_ntop($packed);
    }

    /**
     * @return string[]
     */
    public static function resolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return $ips;
    }
}
