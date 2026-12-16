<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;

/**
 * SSRF guard: a registered webhook URL must not point at private, loopback or
 * link-local addresses (cloud metadata 169.254.169.254 included) unless
 * ALLOW_PRIVATE_URLS=1 (local development / tests only).
 */
final class Ssrf
{
    /** @throws InvalidArgumentException when the URL is not deliverable */
    public static function assertUrlAllowed(string $url, bool $allowPrivate): void
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException("Invalid URL: {$url}");
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException("URL scheme must be http/https: {$url}");
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw new InvalidArgumentException('URL must not contain credentials');
        }
        if ($allowPrivate) {
            return;
        }
        $host = trim($parts['host'], '[]');
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $v4 = gethostbynamel($host) ?: [];
            $ips = array_values($v4);
            $records = @dns_get_record($host, DNS_AAAA) ?: [];
            foreach ($records as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
            if ($ips === []) {
                // Unresolvable now does not mean safe later; block and let it land in the DLQ.
                throw new InvalidArgumentException("Cannot resolve host: {$host}");
            }
        }
        foreach ($ips as $ip) {
            if (self::isPrivateOrReserved($ip)) {
                throw new InvalidArgumentException("Refusing to deliver to private/reserved address {$ip} ({$host})");
            }
        }
    }

    public static function isPrivateOrReserved(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip) & 0xffffffff;
            $ranges = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
                ['192.88.99.0', 24], ['192.168.0.0', 16], ['198.51.100.0', 24],
                ['198.18.0.0', 15], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
            ];
            foreach ($ranges as [$net, $bits]) {
                $mask = $bits === 0 ? 0 : (0xffffffff << (32 - $bits)) & 0xffffffff;
                if (($long & $mask) === ((ip2long($net) & 0xffffffff) & $mask)) {
                    return true;
                }
            }
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            if ($bin === false) {
                return true;
            }
            $first = ord($bin[0]);
            $second = ord($bin[1]);
            if ($bin === inet_pton('::1') || $bin === inet_pton('::')) {
                return true;
            }
            if (($first & 0xfe) === 0xfc) { // fc00::/7 unique-local
                return true;
            }
            if ($first === 0xfe && ($second & 0xc0) === 0x80) { // fe80::/10 link-local
                return true;
            }
            if ($first === 0xff) { // multicast
                return true;
            }
            // IPv4-mapped ::ffff:a.b.c.d — judge by the embedded IPv4.
            if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                return self::isPrivateOrReserved(inet_ntop(AF_INET, substr($bin, 12)));
            }
            return false;
        }
        return true; // not an IP at all -> treat as unsafe in this helper
    }
}
