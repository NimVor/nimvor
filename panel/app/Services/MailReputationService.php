<?php

declare(strict_types=1);

namespace NimVor\Services;

/**
 * Whether other mail servers are likely to accept this server's mail, beyond the DNS records of each domain: the server's address must
 * have a reverse name (PTR) that is the mail host name and that name must point back at the address, and the address must not be on the
 * common spam blocklists. Looked up from the panel with DNS; a blocklist that does not answer, or refuses these lookups (some answer
 * everyone who uses a public resolver with a "blocked" code instead of the truth), is reported as unknown, never as clean.
 */
final class MailReputationService
{
    /** Blocklists asked, with where to look the address up by hand. */
    public const LISTS = [
        'zen.spamhaus.org' => 'https://check.spamhaus.org/',
        'b.barracudacentral.org' => 'https://www.barracudacentral.org/lookups',
        'bl.spamcop.net' => 'https://www.spamcop.net/bl.shtml',
        'dnsbl.sorbs.net' => 'http://www.sorbs.net/lookup.shtml',
    ];

    /** @var callable(string, string): list<string> record type, name → the values ("" when there is no answer) */
    private $resolver;

    /** @param (callable(string, string): list<string>)|null $resolver for tests */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? static function (string $type, string $name): array {
            $rows = @dns_get_record($name, $type === 'PTR' ? DNS_PTR : ($type === 'AAAA' ? DNS_AAAA : DNS_A));
            if (!is_array($rows)) {
                return [];
            }
            $out = [];
            foreach ($rows as $r) {
                $out[] = (string) ($r['target'] ?? $r['ip'] ?? $r['ipv6'] ?? '');
            }
            return array_values(array_filter($out, static fn (string $v): bool => $v !== ''));
        };
    }

    /**
     * @return array{ip: string, host: string, ptr: array{state: string, names: list<string>, detail: string}, forward: array{state: string, detail: string}, lists: list<array{list: string, state: string, detail: string, url: string}>}
     */
    public function check(string $ip, string $mailHost): array
    {
        $ptrNames = array_map(static fn (string $n): string => rtrim(strtolower($n), '.'), ($this->resolver)('PTR', self::reverseName($ip)));
        $host = strtolower(rtrim($mailHost, '.'));
        if ($ptrNames === []) {
            $ptr = ['state' => 'bad', 'names' => [], 'detail' => 'The address has no reverse name. Ask the server\'s provider to set it to ' . $host . '.'];
        } elseif ($host !== '' && in_array($host, $ptrNames, true)) {
            $ptr = ['state' => 'ok', 'names' => $ptrNames, 'detail' => 'The reverse name is ' . $host . '.'];
        } else {
            $ptr = ['state' => 'warn', 'names' => $ptrNames, 'detail' => 'The reverse name is ' . implode(', ', $ptrNames) . ', not the mail host name ' . $host . '. Receivers compare them; ask the provider to set it to ' . $host . '.'];
        }
        $forward = ['state' => 'warn', 'detail' => 'The mail host name has no address record.'];
        $addrs = $host === '' ? [] : ($this->resolver)('A', $host);
        if ($addrs !== []) {
            $forward = in_array($ip, $addrs, true)
                ? ['state' => 'ok', 'detail' => $host . ' points at ' . $ip . '.']
                : ['state' => 'bad', 'detail' => $host . ' points at ' . implode(', ', $addrs) . ', not at ' . $ip . '.'];
        }
        $lists = [];
        foreach (self::LISTS as $zone => $url) {
            $answer = ($this->resolver)('A', self::reverseIpv4($ip) . '.' . $zone);
            if ($answer === []) {
                $lists[] = ['list' => $zone, 'state' => 'ok', 'detail' => 'Not listed.', 'url' => $url];
            } elseif (self::refused($answer)) {
                $lists[] = ['list' => $zone, 'state' => 'unknown', 'detail' => 'The list does not answer these lookups from this server\'s resolver. Check the address by hand.', 'url' => $url];
            } else {
                $lists[] = ['list' => $zone, 'state' => 'bad', 'detail' => 'Listed (' . implode(', ', $answer) . '). Ask for removal at the list\'s site.', 'url' => $url];
            }
        }
        return ['ip' => $ip, 'host' => $host, 'ptr' => $ptr, 'forward' => $forward, 'lists' => $lists];
    }

    /** Codes in 127.255.255.0/24 mean "query refused", not "listed". */
    private static function refused(array $answer): bool
    {
        foreach ($answer as $a) {
            if (!str_starts_with($a, '127.255.255.')) {
                return false;
            }
        }
        return true;
    }

    private static function reverseIpv4(string $ip): string
    {
        return implode('.', array_reverse(explode('.', $ip)));
    }

    private static function reverseName(string $ip): string
    {
        return self::reverseIpv4($ip) . '.in-addr.arpa';
    }
}
