<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Vault;

use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemorySecretRepository;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/skills-mcp.md#подстановка-секретов — a name is looked up from the narrowest layer of the context: the
 * project, its owner (in a personal context — the member), the agent
 */
final class VaultLayersTest extends TestCase {
    private Vault $vault;
    private Member $agentOwner;
    private Member $user;

    protected function setUp(): void {
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $this->user = new Member(2, MemberType::Human, Role::user(), 'User');
    }

    public function testTheNarrowestLayerWins(): void {
        $this->vault->putAgent('token', 'agent-value', $this->agentOwner);
        self::assertSame(['agent-value', Vault::LAYER_AGENT], $this->vault->layered('TOKEN', 5, 2, withProjectOwner: true, agent: true));

        $this->vault->put('token', 'token', 'user-value', $this->user);
        self::assertSame(['user-value', Vault::LAYER_OWNER], $this->vault->layered('token', 5, 2, withProjectOwner: true, agent: true));

        $this->vault->putProject(5, 'token', 'example.com', 'project-value', $this->agentOwner);
        self::assertSame(['project-value', Vault::LAYER_PROJECT], $this->vault->layered('token', 5, 2, withProjectOwner: true, agent: true));
        self::assertSame(['user-value', Vault::LAYER_OWNER], $this->vault->layered('token', null, 2, withProjectOwner: true, agent: true), 'a personal context has no project layer');
    }

    /** spec: brief/skills-mcp.md#подстановка-секретов — the wider layers are not inherited until turned on */
    public function testWiderLayersAreOffUntilTurnedOn(): void {
        $this->vault->putAgent('token', 'agent-value', $this->agentOwner);
        $this->vault->put('key', 'token', 'user-value', $this->user);

        self::assertNull($this->vault->layered('token', 5, 2, withProjectOwner: true, agent: false));
        self::assertNull($this->vault->layered('key', 5, 2, withProjectOwner: false, agent: true), 'the owner of the project keeps their secrets to themselves');
        self::assertSame(['agent-value', Vault::LAYER_AGENT], $this->vault->layered('token', 5, 2, withProjectOwner: false, agent: true));
    }

    public function testAnotherMembersSecretIsNotTaken(): void {
        $this->vault->put('token', 'token', 'user-value', $this->user);

        self::assertNull($this->vault->layered('token', null, 1, withProjectOwner: true, agent: true), 'the secret of member 2 is not in the context of member 1');
        self::assertNull($this->vault->layered('token', 6, 1, withProjectOwner: true, agent: true));
    }

    public function testAnAgentSecretHasItsOwnName(): void {
        $this->vault->put('token', 'token', 'user-value', $this->user);
        self::assertFalse($this->vault->putAgent('token', 'agent-value', $this->agentOwner), 'the same name in another layer is another secret');
        self::assertTrue($this->vault->putAgent('token', 'agent-value-2', $this->agentOwner), 'again — replaced');

        self::assertSame(['agent-value-2', Vault::LAYER_AGENT], $this->vault->layered('token', null, 1, withProjectOwner: true, agent: true));
        self::assertSame('user-value', $this->vault->reveal('token', $this->user), 'the personal one is untouched');
        self::assertSame([['name' => 'token', 'kind' => 'password']], $this->vault->agentNames());
        self::assertSame([['name' => 'token', 'kind' => 'token']], $this->vault->names($this->user), 'the agent secret is not a personal one');

        self::assertTrue($this->vault->removeAgent('token'));
        self::assertSame([], $this->vault->agentNames());
        self::assertSame('user-value', $this->vault->reveal('token', $this->user));
    }
}
