<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Repository\PostgresMcpOAuthRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/network.md#как-устроен-вход-mcp — a code is taken once, expired things are not given, a key loses all its tokens
 *
 * @group integration
 */
final class PostgresMcpOAuthRepositoryTest extends AsyncTestCase {
    public function testClientsLoginsCodesAndTokens(): void {
        $db = TestDatabase::connect();
        $oauth = new PostgresMcpOAuthRepository($db);
        $agent = $db->execute("INSERT INTO principals (kind, role, display_name) VALUES ('agent', 'user', 'mcp-oauth') RETURNING id")->fetchRow()['id'] ?? null;
        self::assertIsInt($agent);
        $client = 'c-' . bin2hex(random_bytes(6));
        $now = time();

        $oauth->addClient($client, 'Claude', ['https://claude.ai/api/mcp/auth_callback']);
        self::assertSame(['id' => $client, 'name' => 'Claude', 'redirects' => ['https://claude.ai/api/mcp/auth_callback']], $oauth->client($client));
        self::assertGreaterThanOrEqual(1, $oauth->clientsSince(60));

        $oauth->addLogin('n1', $client, 'https://claude.ai/api/mcp/auth_callback', 's', 'ch', 'https://a.example/mcp', $now + 600);
        $oauth->bindLogin('n1', 'SHA256:aa');
        self::assertSame('SHA256:aa', $oauth->login('n1')['fingerprint'] ?? null);
        $oauth->addLogin('n2', $client, 'https://claude.ai/api/mcp/auth_callback', '', 'ch', 'https://a.example/mcp', $now - 1);
        self::assertNull($oauth->login('n2'), 'an expired sign-in');
        $oauth->dropLogin('n1');
        self::assertNull($oauth->login('n1'));

        $code = ['clientId' => $client, 'principal' => $agent, 'fingerprint' => 'SHA256:aa', 'redirect' => 'https://claude.ai/api/mcp/auth_callback', 'challenge' => 'ch', 'resource' => 'https://a.example/mcp', 'expiresAt' => $now + 60];
        $oauth->addCode('h-code', $code);
        self::assertSame($code, $oauth->takeCode('h-code'));
        self::assertNull($oauth->takeCode('h-code'), 'a code is taken once');

        $token = ['clientId' => $client, 'principal' => $agent, 'fingerprint' => 'SHA256:aa', 'resource' => 'https://a.example/mcp', 'expiresAt' => $now + 3600];
        $oauth->addToken('h-access', 'access', $token);
        $oauth->addToken('h-refresh', 'refresh', $token);
        $oauth->addToken('h-old', 'access', ['expiresAt' => $now - 1] + $token);
        self::assertSame($token, $oauth->token('h-access', 'access'));
        self::assertNull($oauth->token('h-access', 'refresh'), 'a token of another kind');
        self::assertNull($oauth->token('h-old', 'access'), 'an expired token');
        self::assertSame($token, $oauth->takeToken('h-refresh', 'refresh'));
        self::assertNull($oauth->takeToken('h-refresh', 'refresh'));
        self::assertSame(2, $oauth->dropTokensOf('SHA256:aa'));
        self::assertNull($oauth->token('h-access', 'access'));

        $oauth->useClient($client);
        $db->execute("UPDATE mcp_clients SET created_at = now() - interval '2 days' WHERE id = ?", [$client]);
        $oauth->addClient($client . 'x', '', ['https://claude.ai/api/mcp/auth_callback']);
        $db->execute("UPDATE mcp_clients SET created_at = now() - interval '2 days' WHERE id = ?", [$client . 'x']);
        $oauth->pruneClients();
        self::assertNotNull($oauth->client($client), 'a used client stays');
        self::assertNull($oauth->client($client . 'x'), 'an unused old client goes');
        $db->execute('DELETE FROM mcp_clients WHERE id = ?', [$client]);
        $db->execute('DELETE FROM principals WHERE id = ?', [$agent]);
        $db->close();
    }
}
