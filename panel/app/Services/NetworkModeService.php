<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;

/**
 * Part of the scheduled pass: in LAN mode, the agent follows an address that changed (DHCP, another network). In every
 * other mode, or when the agent is read-only, it does nothing and says nothing.
 */
final class NetworkModeService
{
    public function __construct(private readonly AgentClient $agent)
    {
    }

    /** @return list<string> */
    public function run(): array
    {
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('netmode.reconcile', [], 200)), true);
        } catch (\Throwable) {
            return []; // read-only agent, an agent without the action, or a failed change (the agent restored the old one)
        }
        if (!empty($res['changed'])) {
            return ['network: the panel now follows ' . (string) ($res['to'] ?? 'the new address')];
        }
        return [];
    }
}
