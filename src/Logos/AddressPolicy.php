<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * Which logo addresses may be fetched (research R4 steps 1 and 2). Pure: no
 * network and no DNS. Explicit CIDR tables rather than the filter flags,
 * whose coverage differs across PHP versions.
 */
final class AddressPolicy
{
    private const MAX_LENGTH = 512;
    private const MAX_HOST = 253;

    private const V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
    ];

    private const V6 = [
        '::/128', '::1/128', '100::/64', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'fec0::/10',
        'ff00::/8', '2001::/32',
    ];

    /** @return array{host: string, port: int, path: string}|LogoFailure */
    public function parse(string $url): array|LogoFailure
    {
        $refused = LogoFailure::addressRefused();

        if (mb_strlen($url, 'UTF-8') > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return $refused;
        }
        if (strncasecmp($url, 'https://', 8) !== 0) {
            return $refused;
        }

        $rest = substr($url, 8);
        $hash = strpos($rest, '#');
        if ($hash !== false) {
            $rest = substr($rest, 0, $hash);
        }

        $end = strcspn($rest, '/?');
        $authority = substr($rest, 0, $end);
        $path = substr($rest, $end);
        if ($path === '' || $path[0] === '?') {
            $path = '/'.$path;
        }

        if ($authority === '' || str_contains($authority, '@')) {
            return $refused;
        }

        $port = 443;
        if ($authority[0] === '[') {
            $close = strpos($authority, ']');
            if ($close === false) {
                return $refused;
            }
            $host = substr($authority, 1, $close - 1);
            $tail = substr($authority, $close + 1);
            if (@inet_pton($host) === false || !str_contains($host, ':')) {
                return $refused;
            }
        } else {
            $colon = strpos($authority, ':');
            $host = $colon === false ? $authority : substr($authority, 0, $colon);
            $tail = $colon === false ? '' : substr($authority, $colon);
        }

        if ($tail !== '') {
            if ($tail[0] !== ':' || preg_match('/^:(\d{1,5})$/', $tail, $m) !== 1 || (int) $m[1] !== 443) {
                return $refused;
            }
        }

        if ($host === '') {
            return $refused;
        }

        if (!str_contains($host, ':')) {
            if (preg_match('/[^\x00-\x7f]/', $host) === 1) {
                $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                if ($ascii === false || $ascii === '') {
                    return $refused;
                }
                $host = $ascii;
            }
            $host = strtolower($host);
            if (preg_match('/^[a-z0-9_]([a-z0-9_.-]*[a-z0-9_.-])?$/', $host) !== 1) {
                return $refused;
            }
        }

        if (strlen($host) > self::MAX_HOST) {
            return $refused;
        }

        return ['host' => $host, 'port' => $port, 'path' => $path];
    }

    /** @param list<string> $ips */
    public function allPublic(array $ips): bool
    {
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!$this->isPublic((string) $ip)) {
                return false;
            }
        }

        return true;
    }

    private function isPublic(string $ip): bool
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return false;
        }

        if (strlen($binary) === 4) {
            return !$this->inAny($binary, self::V4);
        }

        if ($this->inAny($binary, self::V6)) {
            return false;
        }

        // Forms that embed an IPv4 address are checked again against the IPv4 table.
        $embedded = null;
        if (str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {      // ::ffff:0:0/96
            $embedded = substr($binary, 12, 4);
        } elseif (str_starts_with($binary, "\0\x64\xff\x9b".str_repeat("\0", 8))) { // 64:ff9b::/96
            $embedded = substr($binary, 12, 4);
        } elseif (str_starts_with($binary, "\x20\x02")) {                      // 2002::/16
            $embedded = substr($binary, 2, 4);
        } elseif (str_starts_with($binary, str_repeat("\0", 12))) {            // ::/96
            $embedded = substr($binary, 12, 4);
        }

        return $embedded === null || !$this->inAny($embedded, self::V4);
    }

    /** @param list<string> $cidrs */
    private function inAny(string $binary, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            [$network, $bits] = explode('/', $cidr);
            $base = inet_pton($network);
            if ($base === false || strlen($base) !== strlen($binary)) {
                continue;
            }
            $bits = (int) $bits;
            $whole = intdiv($bits, 8);
            if (substr($binary, 0, $whole) !== substr($base, 0, $whole)) {
                continue;
            }
            $remainder = $bits % 8;
            if ($remainder === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $remainder)) & 0xFF;
            if ((ord($binary[$whole]) & $mask) === (ord($base[$whole]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
