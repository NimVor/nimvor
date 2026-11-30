<?php

declare(strict_types=1);

use NimVor\Api\OpenApi as O;

$id = ['name' => 'id', 'in' => 'path', 'required' => true, 'description' => 'The website\'s id.', 'schema' => ['type' => 'integer', 'minimum' => 1]];
$range = O::query('range', 'The period: `1h`, `24h` (default), `7d` or `30d`.', ['type' => 'string', 'enum' => ['1h', '24h', '7d', '30d']]);

return [
    'tags' => [
        ['name' => 'Resources', 'description' => "What websites use, recorded with every monitoring pass: the CPU, memory and disk bytes of a website's own PHP-FPM workers (sampled), its requests, traffic and errors from its own access log, and the kernel's counters of the account's limits (shared by the account's websites). A value that was not measured is `null`, never zero. Read-only; needs the websites permission and only shows websites the token may see."],
    ],
    'paths' => [
        '/websites/{id}/resources' => ['get' => [
            'operationId' => 'getWebsiteResources',
            'tags' => ['Resources'],
            'summary' => 'A website\'s resource use',
            'description' => 'The latest sample, the history of the period (`cpu` in percent of one core, `mem` and `mem_max` in bytes, `read` and `write` in bytes per second, `rpm` requests per minute, `bw_out` bytes per second, `e4` and `e5` per minute, and, with the response-time log switched on, `rt_avg` and `rt_max` (milliseconds) and `rt_slow` (percent of responses over one second), and with PHP-FPM status switched on `fpm_active` (busy workers, average), `fpm_active_max` and `fpm_queue` (requests waiting for a worker, highest)), the account\'s limit counters and the faults and warnings of the period. A fault is a limit that was actually hit; a warning is a threshold crossed.',
            'x-permission' => 'websites.view',
            'parameters' => [$id, $range],
            'responses' => ['200' => O::res('The readings.', ['type' => 'object'], ['domain' => 'example.com', 'range' => '24h', 'current' => null, 'account' => null, 'websites_in_account' => 0, 'points' => [], 'account_points' => [], 'events' => []]), '404' => O::err('NotFound')],
        ]],
        '/resources/ranking' => ['get' => [
            'operationId' => 'getResourceRanking',
            'tags' => ['Resources'],
            'summary' => 'Websites ranked by what they use',
            'description' => 'The websites the token may see, with what each used in the period. Sort by `cpu`, `memory`, `io`, `requests`, `traffic`, `errors`, `faults` or `response`; `q` filters by part of the domain and `faults=1` keeps websites whose account had a fault.',
            'x-permission' => 'websites.view',
            'parameters' => [$range, O::query('sort', 'The sort key (default `cpu`).', ['type' => 'string', 'enum' => ['cpu', 'memory', 'io', 'requests', 'traffic', 'errors', 'faults', 'response']]), O::query('q', 'Part of a domain.', ['type' => 'string']), O::query('faults', '`1`: only websites with faults.', ['type' => 'string', 'enum' => ['1']]), O::query('limit', 'At most this many (1–500, default 100).', ['type' => 'integer', 'minimum' => 1, 'maximum' => 500])],
            'responses' => ['200' => O::res('The ranking.', ['type' => 'object'], ['range' => '24h', 'sort' => 'cpu', 'websites' => [['id' => 1, 'domain' => 'example.com', 'cpu' => 12.5, 'mem_max' => 268435456, 'requests' => 1000, 'faults' => 0]]])],
        ]],
        '/resources/accounts' => ['get' => [
            'operationId' => 'getResourceAccounts',
            'tags' => ['Resources'],
            'summary' => 'Accounts ranked by what their websites use',
            'description' => 'The accounts (customers who own websites) the token may see, with the sum of what their websites used in the period, and the account\'s own faults (counted once) and limits where it has a resource slice. Sort by `cpu`, `memory`, `io`, `requests`, `traffic`, `errors`, `faults` or `database`; `q` filters by part of the account name and `faults=1` keeps accounts with faults.',
            'x-permission' => 'websites.view',
            'parameters' => [$range, O::query('sort', 'The sort key (default `cpu`).', ['type' => 'string', 'enum' => ['cpu', 'memory', 'io', 'requests', 'traffic', 'errors', 'faults', 'database']]), O::query('q', 'Part of an account name.', ['type' => 'string']), O::query('faults', '`1`: only accounts with faults.', ['type' => 'string', 'enum' => ['1']]), O::query('limit', 'At most this many (1–500, default 100).', ['type' => 'integer', 'minimum' => 1, 'maximum' => 500])],
            'responses' => ['200' => O::res('The accounts.', ['type' => 'object'], ['range' => '24h', 'sort' => 'cpu', 'accounts' => [['id' => 2, 'name' => 'Shop Ltd', 'username' => 'shop', 'websites' => 2, 'cpu' => 15.0, 'mem_max' => 157286400, 'requests' => 40, 'faults' => 0, 'has_slice' => false]]])],
        ]],
    ],
];
