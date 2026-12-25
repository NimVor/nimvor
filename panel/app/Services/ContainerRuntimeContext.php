<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;

/** Which container runtimes answer, and which one a page is about (the one in the address if it answers, else the first). */
final class ContainerRuntimeContext
{
    public function __construct(private readonly AgentClient $agent)
    {
    }

    /**
     * @return array{runtimes: list<array<string, mixed>>, runtime: string|null}
     * @throws \NimVor\Agent\AgentException
     */
    public function choose(?string $wanted): array
    {
        $res = (array) json_decode((string) json_encode($this->agent->call('container_runtime.detect', [], 60)), true);
        $runtimes = array_values(array_filter((array) ($res['runtimes'] ?? []), static fn ($r): bool => is_array($r) && !empty($r['reachable'])));
        $names = array_column($runtimes, 'engine');
        $rt = ($wanted !== null && in_array($wanted, $names, true)) ? $wanted : ($names[0] ?? null);
        return ['runtimes' => $runtimes, 'runtime' => $rt];
    }
}
