<?php

namespace ClarionApp\PlaidIntegration\Logos;

use Throwable;

/**
 * The production host resolver (research R4 §2): A and AAAA records through
 * dns_get_record(), then the system resolver (which reads the hosts file) when
 * that finds nothing. An address literal is returned as itself without a DNS
 * lookup, and a name that does not resolve gives an empty list.
 */
class SystemHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        if (strlen($host) > 2 && $host[0] === '[' && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];
        try {
            $records = @dns_get_record($host.'.', DNS_A | DNS_AAAA);
            foreach (is_array($records) ? $records : [] as $record) {
                if (isset($record['ip'])) {
                    $ips[] = (string) $record['ip'];
                } elseif (isset($record['ipv6'])) {
                    $ips[] = (string) $record['ipv6'];
                }
            }

            if ($ips === []) {
                $found = @gethostbynamel($host);
                foreach (is_array($found) ? $found : [] as $ip) {
                    $ips[] = (string) $ip;
                }
            }
        } catch (Throwable) {
            return [];
        }

        return array_values(array_unique($ips));
    }
}
