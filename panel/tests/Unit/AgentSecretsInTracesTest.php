<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentHttpResponse;
use NimVor\Agent\AgentTransport;
use NimVor\Support\Logger;
use PHPUnit\Framework\TestCase;

/**
 * A token or password sent to the agent travels as an argument through the client and the transport. PHP records arguments in an
 * exception's stack trace, and the panel logs traces: the parameters that carry request data are marked #[\SensitiveParameter], so the
 * trace shows a placeholder instead of the value.
 */
final class AgentSecretsInTracesTest extends TestCase
{
    private const SECRET = 'abcd1234efgh5678ijkl-the-token';

    public function testTheTokenIsNotInTheTraceOfAnExceptionThrownByTheTransport(): void
    {
        // Production php.ini files usually ignore arguments in traces; development setups and the defaults do not. Record them, so
        // the test shows what the attribute does.
        $before = ini_set('zend.exception_ignore_args', '0');
        $transport = new class () implements AgentTransport {
            public function request(string $method, string $path, #[\SensitiveParameter] ?string $body, #[\SensitiveParameter] string $token, int $timeoutSeconds): AgentHttpResponse
            {
                throw new \RuntimeException('the agent did not answer');
            }
        };
        $file = tempnam(sys_get_temp_dir(), 'agt');
        file_put_contents($file, 'agent-bearer-token-value');
        $client = new AgentClient($transport, $file, new Logger(sys_get_temp_dir() . '/nimvor-test-' . bin2hex(random_bytes(4)) . '.log'));
        try {
            $client->call('server.livepatch_enable', ['provider' => 'livepatch', 'token' => self::SECRET]);
            self::fail('the transport throws');
        } catch (\RuntimeException $e) {
            $trace = print_r($e->getTrace(), true) . $e->getTraceAsString();
            self::assertStringNotContainsString(self::SECRET, $trace, 'the token must not be in the stack trace');
            self::assertStringNotContainsString('agent-bearer-token-value', $trace, 'nor the agent\'s own bearer token');
            self::assertStringContainsString('SensitiveParameterValue', print_r($e->getTrace(), true), 'a placeholder stands in for the value');
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
            @unlink($file);
        }
    }
}
