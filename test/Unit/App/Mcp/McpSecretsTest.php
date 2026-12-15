<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp;

use OpenCCK\App\Mcp\McpEntry;
use OpenCCK\App\Mcp\McpSecrets;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemorySecretInheritanceRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/skills-mcp.md#подстановка-секретов — a name from the narrowest layer of the context of the entry
 */
final class McpSecretsTest extends TestCase {
    private Vault $vault;
    private McpSecrets $secrets;
    private Member $agentOwner;
    private Member $user;
    private InMemorySecretInheritanceRepository $inherit;

    protected function setUp(): void {
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->inherit = new InMemorySecretInheritanceRepository();
        // project 5 belongs to member 2
        $this->secrets = new McpSecrets($this->vault, static fn(int $project): ?int => $project === 5 ? 2 : null, $this->inherit);
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $this->user = new Member(2, MemberType::Human, Role::user(), 'User');
    }

    public function testNamesAreTakenFromTheNarrowestLayer(): void {
        $entry = McpEntry::fromArray('docs', ['url' => 'https://a.example/mcp', 'headers' => ['Authorization' => 'Bearer {token}', 'X-Region' => '{region}']]);
        $this->vault->putAgent('token', 'agent-token', $this->agentOwner);
        $this->vault->putAgent('region', 'eu', $this->agentOwner);
        $this->vault->put('token', 'token', 'user-token', $this->user);
        $this->vault->putProject(5, 'token', 'example.com', 'project-token', $this->agentOwner);
        $this->inherit->set('project:5', 'agent', true);
        $this->inherit->set('member:1', 'agent', true);

        self::assertSame('Bearer project-token', $this->secrets->render($entry, 'project:5')->headers['Authorization']);
        self::assertSame('Bearer user-token', $this->secrets->render($entry, 'member:2')->headers['Authorization']);
        self::assertSame('Bearer agent-token', $this->secrets->render($entry, 'member:1')->headers['Authorization'], 'not the secret of member 2');
        self::assertSame(['token' => Vault::LAYER_PROJECT, 'region' => Vault::LAYER_AGENT], $this->secrets->layers($entry, 'project:5'));
    }

    public function testOnlyTurnedOnLayersAreInherited(): void {
        $entry = McpEntry::fromArray('docs', ['url' => 'https://a.example/mcp', 'headers' => ['X-Key' => '{key}']]);
        $this->vault->put('key', 'token', 'user-key', $this->user);
        $this->vault->putAgent('key', 'agent-key', $this->agentOwner);

        self::assertSame(['key'], $this->secrets->render($entry, 'project:5')->missing, 'nothing of the owner or the agent by default');
        self::assertSame(['key' => null], $this->secrets->layers($entry, 'member:1'), 'nor of the agent in a personal context');
        self::assertSame('user-key', $this->secrets->render($entry, 'member:2')->headers['X-Key'], 'one\'s own always');

        $this->inherit->set('project:5', 'project_owner', true, 2);
        self::assertSame('user-key', $this->secrets->render($entry, 'project:5')->headers['X-Key']);
        $this->inherit->set('project:5', 'project_owner', false);
        $this->inherit->set('project:5', 'agent', true);
        self::assertSame('agent-key', $this->secrets->render($entry, 'project:5')->headers['X-Key']);
    }

    public function testTheConsentOfAFormerProjectOwnerDoesNotPassToTheNextOne(): void {
        $agentOwners = new \ArrayObject(['owner' => 2]);
        $secrets = new McpSecrets($this->vault, static fn(int $project): ?int => $project === 5 ? $agentOwners['owner'] : null, $this->inherit);
        $entry = McpEntry::fromArray('docs', ['url' => 'https://a.example/mcp', 'headers' => ['X-Key' => '{key}']]);
        $this->vault->put('key', 'token', 'owner-key', $this->agentOwner);
        $this->inherit->set('project:5', 'project_owner', true, 2);

        $agentOwners['owner'] = 1;

        self::assertSame(['key'], $secrets->render($entry, 'project:5')->missing, 'member 1 never opened their secrets to the project');
    }

    public function testTheAgentOwnersContextTakesTheAgentsSecrets(): void {
        $entry = McpEntry::fromArray('docs', ['url' => 'https://a.example/mcp', 'headers' => ['X-Key' => '{key}']]);
        $this->vault->putAgent('key', 'agent-key', $this->agentOwner);

        self::assertSame('agent-key', $this->secrets->render($entry, 'global')->headers['X-Key'], 'the owners keep the agent\'s secrets: no switch');
    }

    public function testAMissingNameIsNamed(): void {
        $entry = McpEntry::fromArray('docs', ['command' => 'npx', 'env' => ['TOKEN' => '{nothing}']]);

        self::assertSame(['nothing'], $this->secrets->render($entry, 'member:2')->missing);
        self::assertSame(['nothing' => null], $this->secrets->layers($entry, 'member:2'));
    }

    /** spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки — the hint names the layer the context reads and its command */
    public function testAMissingNameSaysWhichLayerTheContextReadsAndWhereThePersonKeepsIt(): void {
        $this->vault->put('GEMINI_API_KEY', 'password', 'value', $this->agentOwner);

        $shared = $this->secrets->hint(['GEMINI_API_KEY'], 'global', $this->agentOwner);
        self::assertStringContainsString('/secret *: GEMINI_API_KEY', $shared);
        self::assertStringContainsString(sprintf(t('mcp.secrets.elsewhere_personal'), 'GEMINI_API_KEY'), $shared, 'the person keeps it where this context does not read');

        $project = $this->secrets->hint(['GEMINI_API_KEY'], 'project:5', $this->user);
        self::assertStringContainsString('/secret 5: inherit owner on', $project);
        self::assertStringNotContainsString(sprintf(t('mcp.secrets.elsewhere_personal'), 'GEMINI_API_KEY'), $project, 'the secret of another member is not told about');

        self::assertStringContainsString('/secret GEMINI_API_KEY', $this->secrets->hint(['GEMINI_API_KEY'], 'member:2', $this->user));
    }

    /** spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки — one's own secret is given to the context that misses it */
    public function testOnesOwnSecretIsGivenToTheContextThatMissesIt(): void {
        $entry = McpEntry::fromArray('docs', ['command' => 'npx', 'env' => ['TOKEN' => '{key}']]);
        $this->vault->put('key', 'password', 'owner-key', $this->agentOwner);

        self::assertFalse($this->secrets->adopt('key', 'global', $this->user), 'not their secret, and the agent\'s layer is the owners\'');
        self::assertTrue($this->secrets->adopt('key', 'global', $this->agentOwner));
        self::assertSame('owner-key', $this->secrets->render($entry, 'global')->env['TOKEN']);
        self::assertSame(['key' => Vault::LAYER_AGENT], $this->secrets->layers($entry, 'global'));
    }

    public function testAProjectTakesTheSecretOfItsOwnerForItsEntriesOnly(): void {
        $entry = McpEntry::fromArray('docs', ['command' => 'npx', 'env' => ['TOKEN' => '{key}']]);
        $this->vault->put('key', 'password', 'user-key', $this->user);

        self::assertFalse($this->secrets->adopt('key', 'project:5', $this->agentOwner), 'the secret is another member\'s');
        self::assertFalse($this->secrets->adopt('key', 'project:7', $this->user), 'not their project');
        self::assertFalse($this->secrets->adopt('key', 'member:2', $this->user), 'a personal context reads it already');
        self::assertTrue($this->secrets->adopt('key', 'project:5', $this->user));
        self::assertSame('user-key', $this->secrets->render($entry, 'project:5')->env['TOKEN']);
        self::assertNull($this->vault->revealShared('key', 5, 'example.com'), 'it has no site: it goes to no request');
    }
}
