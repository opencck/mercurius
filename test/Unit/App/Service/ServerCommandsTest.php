<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Service\ServerCommands;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\ScriptedLlm;

final class ServerCommandsTest extends AsyncTestCase {
    private Vault $vault;
    private AgentStack $stack;

    protected function setUp(): void {
        parent::setUp();
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->stack = new AgentStack(new ScriptedLlm([]));
        $this->stack->useServers(new ServerCommands($this->vault, null, new InMemoryCommandAuditRepository()));
    }

    /** spec: brief/skills-mcp.md#подстановка-секретов — the layer of the agent, kept by its owners */
    public function testAnAgentOwnerKeepsASecretOfTheAgentAndAMemberIsRefused(): void {
        $commands = new ServerCommands($this->vault, null, new InMemoryCommandAuditRepository());
        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        $anna = new Member(7, MemberType::Human, Role::user(), 'Анна');

        $commands->secret($agentOwner, '*: api-key agent value');
        self::assertSame([['name' => 'api-key', 'kind' => 'password']], $this->vault->agentNames());
        self::assertStringContainsString('api-key', $commands->secrets($agentOwner, '*'));
        $refused = $commands->secret($anna, '*: api-key mine');
        self::assertSame(['agent value', Vault::LAYER_AGENT], $this->vault->layered('api-key', null, 1, withProjectOwner: false, agent: true), $refused);
        self::assertStringNotContainsString('api-key', $commands->secrets($anna, '*'));

        $commands->secret($agentOwner, '*: - api-key');
        self::assertSame([], $this->vault->agentNames());
    }

    /** spec: brief/skills-mcp.md#подстановка-секретов — inheritance is off until turned on by whoever may */
    public function testInheritanceIsTurnedOnByWhoeverMay(): void {
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $inherit = new \OpenCCK\Test\Support\InMemorySecretInheritanceRepository();
        $commands = new ServerCommands($this->vault, null, new InMemoryCommandAuditRepository());
        $commands->useProjects($projects);
        $commands->useInheritance($inherit);
        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        $anna = new Member(7, MemberType::Human, Role::user(), 'Анна');
        $project = $projects->create('Job Hunt', '', ownerId: 7);

        self::assertSame(['projectOwner' => false, 'agent' => false, 'by' => null], $inherit->of('project:' . $project->id), 'off by default');
        $commands->secret($anna, 'Job Hunt: inherit owner on');
        $commands->secret($anna, 'Job Hunt: inherit agent on');
        self::assertSame(['projectOwner' => true, 'agent' => false, 'by' => 7], $inherit->of('project:' . $project->id), 'the project owner shares their own, not the agent\'s');
        $commands->secret($agentOwner, 'Job Hunt: inherit owner off');
        self::assertTrue($inherit->of('project:' . $project->id)['projectOwner'], 'an owner of the agent does not decide on the project owner\'s secrets');
        $commands->secret($agentOwner, 'Job Hunt: inherit agent on');
        self::assertTrue($inherit->of('project:' . $project->id)['agent']);

        $commands->secret($anna, 'inherit agent on');
        self::assertFalse($inherit->of('member:7')['agent'], 'a member does not open the agent\'s secrets to themselves');
        $commands->secret($agentOwner, 'inherit agent on 7');
        self::assertTrue($inherit->of('member:7')['agent']);
        $commands->secret($agentOwner, 'inherit agent on');
        self::assertTrue($inherit->of('member:1')['agent'], 'an owner turns it on for themselves');
        $commands->secret($agentOwner, 'inherit agent on 007');
        self::assertTrue($inherit->of('member:7')['agent'], 'the number is a number');
        $commands->secret($agentOwner, 'inherit agent off 7');
        self::assertFalse($inherit->of('member:7')['agent']);
        self::assertStringContainsString('секреты агента наследуются', $commands->secret($agentOwner, 'inherit'), 'the state of their own context');
    }

    public function testTheAgentOwnerOfTheAgentSharesTheirSecretsWithTheirOwnProject(): void {
        // spec: brief/skills-mcp.md#подстановка-секретов — a project of the owner of the agent has no owner id: its owner is
        //       the owner of the agent, who turns their secrets on for it
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $inherit = new \OpenCCK\Test\Support\InMemorySecretInheritanceRepository();
        $commands = new ServerCommands($this->vault, null, new InMemoryCommandAuditRepository());
        $commands->useProjects($projects);
        $commands->useInheritance($inherit, static fn(): int => 1);
        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        $project = $projects->create('arhipov', '');
        $this->vault->put('arhipov-main', 'password', 'pa55word-main', $agentOwner);

        $commands->secret($agentOwner, 'arhipov: inherit owner on');

        self::assertSame(['projectOwner' => true, 'agent' => false, 'by' => 1], $inherit->of('project:' . $project->id));
        $secrets = new \OpenCCK\App\Mcp\McpSecrets($this->vault, static fn(int $id): int => $projects->find($id)->ownerId ?? 1, $inherit);
        $rendered = $secrets->render(\OpenCCK\App\Mcp\McpEntry::fromArray('srv', ['command' => 'php', 'env' => ['SSH_PASSWORD' => '{arhipov-main}']]), 'project:' . $project->id);
        self::assertSame([], $rendered->missing, 'the entry of the project gets the owner\'s secret');
    }

    public function testASecretIsStoredAndItsMessageDeleted(): void {
        $this->stack->say('/secret web-pass Sup3r-secret-pass');

        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        self::assertSame('Sup3r-secret-pass', $this->vault->reveal('web-pass', $agentOwner));
        self::assertCount(1, $this->stack->messenger->deleted, 'the message with the secret is gone');
        $replies = implode("\n", $this->stack->messenger->texts('send'));
        self::assertStringContainsString('Секрет «web-pass» сохранён (пароль)', $replies);
        self::assertStringNotContainsString('Sup3r-secret-pass', $replies);
        self::assertSame([], $this->stack->llm->requests, 'the model never saw it');
        self::assertSame([], $this->stack->transcript->messages, 'nor the transcript');
    }

    public function testTheAgentOwnerOfAProjectKeepsItsSecretForASiteAndAMemberIsRefused(): void {
        // spec: brief/members.md#секреты-проекта
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $commands = new ServerCommands($this->vault, null, new InMemoryCommandAuditRepository());
        $commands->useProjects($projects);
        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        $anna = new Member(7, MemberType::Human, Role::user(), 'Анна');
        $project = $projects->create('Job Hunt', '');
        $projects->share($project->id, $anna->id, 'write', 1);

        self::assertStringContainsString('сохранён, годится для hh.ru', $commands->secret($agentOwner, 'Job Hunt: hh-token value with spaces hh.ru'));
        self::assertSame('value with spaces', $this->vault->revealShared('hh-token', $project->id, 'api.hh.ru'), 'the value is what stands between the name and the site');
        self::assertStringContainsString('hh-token — hh.ru', $commands->secret($agentOwner, 'Job Hunt:'));
        self::assertStringContainsString('только владелец проекта и владелец агента', $commands->secret($anna, 'Job Hunt: hh-token other hh.ru'));
        self::assertStringContainsString('только владелец проекта и владелец агента', $commands->secrets($anna, 'Job Hunt'), 'a member sees no list');
        self::assertStringContainsString('не сайт', $commands->secret($agentOwner, 'Job Hunt: hh-token value nosite'));

        $commands->secret($agentOwner, 'web-pass http://a:b@c');
        self::assertSame('http://a:b@c', $this->vault->reveal('web-pass', $agentOwner), 'a colon in a personal value is not a project');
        self::assertStringContainsString('удалён', $commands->secret($agentOwner, 'Job Hunt: - hh-token'));
        self::assertNull($this->vault->revealShared('hh-token', $project->id, 'hh.ru'));
    }

    /** spec: brief/client-app.md#секрет-набранный-в-приложении — only "- <name>" alone removes; anything else carries a value */
    public function testASecretAfterAMentionOfTheBotOrOfAProjectWithADashIsDeleted(): void {
        $this->stack->say('/secret@mercurius_bot web-pass Sup3r-secret-pass');

        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        self::assertSame('Sup3r-secret-pass', $this->vault->reveal('web-pass', $agentOwner), 'the command addressed to the bot is the command');
        self::assertCount(1, $this->stack->messenger->deleted);
        self::assertTrue(\OpenCCK\App\Service\CommandSecrets::secretCarries('- foo: db s3cr3t'));
        self::assertFalse(\OpenCCK\App\Service\CommandSecrets::secretCarries('- db-pass'));
        self::assertFalse(\OpenCCK\App\Service\CommandSecrets::secretCarries(''));
    }

    public function testTheSameCommandUpdatesASecret(): void {
        // spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — a wrong value is fixed by sending it again
        $this->stack->say('/secret web-pass wrong-value-1');
        $this->stack->say('/secret web-pass right-value-2');

        self::assertSame('right-value-2', $this->vault->reveal('web-pass', new Member(1, MemberType::Human, Role::admin(), null)));
        self::assertStringContainsString('Секрет «web-pass» обновлён (пароль)', implode("\n", $this->stack->messenger->texts('send')));
    }

    public function testEveryCommandLineOfAMessageIsItsOwnCommand(): void {
        // spec: brief/operations.md#команды-в-одном-сообщении — seven secrets in one message are seven secrets
        $this->stack->say("/secret a-pass value-one-1\n/secret b-pass   value-two-2\n/secret c-pass value-three-3");

        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        self::assertSame('value-one-1', $this->vault->reveal('a-pass', $agentOwner));
        self::assertSame('value-two-2', $this->vault->reveal('b-pass', $agentOwner));
        self::assertSame('value-three-3', $this->vault->reveal('c-pass', $agentOwner));
        self::assertCount(1, $this->stack->messenger->deleted, 'the one message is deleted once');
        self::assertStringNotContainsString('удалите его сами', implode("\n", $this->stack->messenger->texts('send')));
    }

    public function testLinesWithoutASlashGoToTheAgentAsAMessage(): void {
        $this->stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('Принял.'), ScriptedLlm::text('Принял и этот.')]));
        $this->stack->useServers(new ServerCommands($this->vault, null, new InMemoryCommandAuditRepository()));

        $this->stack->say("/secret fv-pass first-pass-1\nсохранил тебе пароль от сервера\nкоторый firstvps\nпроверь\n\n/secret birma-pass second-pass-2\nи вот ещё\nсекрет от birma");
        $this->stack->scheduler->awaitIdle();

        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        self::assertSame('first-pass-1', $this->vault->reveal('fv-pass', $agentOwner));
        self::assertSame('second-pass-2', $this->vault->reveal('birma-pass', $agentOwner));
        $seen = implode("\n", array_map(static fn(array $m): string => $m['message']->content, $this->stack->transcript->messages));
        self::assertStringContainsString("сохранил тебе пароль от сервера\nкоторый firstvps\nпроверь", $seen);
        self::assertStringContainsString("и вот ещё\nсекрет от birma", $seen);
        self::assertStringNotContainsString('first-pass-1', $seen);
        self::assertStringNotContainsString('second-pass-2', $seen);
    }

    public function testAPrivateKeyStaysOneCommand(): void {
        $key = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n/AAAABG5vbmUAAAAEbm9uZQ\n-----END OPENSSH PRIVATE KEY-----";
        $this->stack->say("/secret srv-key $key\n/secret other-pass other-value-1");

        $agentOwner = new Member(1, MemberType::Human, Role::admin(), null);
        self::assertSame($key, $this->vault->reveal('srv-key', $agentOwner));
        self::assertSame('other-value-1', $this->vault->reveal('other-pass', $agentOwner));
    }

    public function testInAGroupTheSecretIsRefusedButStillDeleted(): void {
        $this->stack->sayInGroup('/secret web-pass Sup3r-secret-pass');

        self::assertSame([], $this->vault->names(new Member(1, MemberType::Human, Role::admin(), null)));
        self::assertCount(1, $this->stack->messenger->deleted);
        self::assertStringContainsString('только в личном чате', implode("\n", $this->stack->messenger->texts('send')));
    }

    /** spec: brief/servers.md#команда-секрета-по-контексту */
    public function testInAChatOfAProjectTheCommandOfTheProjectIsNamed(): void {
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $project = $projects->create('Отклики', 'работа', 1);
        $projects->activate('telegram', '-100500', $project->id);
        $projects->activate('telegram', '42', $project->id);
        $this->stack->useServers(new ServerCommands($this->vault, null, new InMemoryCommandAuditRepository()), new \OpenCCK\App\Service\ProjectCommands($projects));

        $this->stack->sayInGroup('/secret hh-token abc123456789');
        self::assertStringContainsString('/secret Отклики: <имя> <значение>', implode("\n", $this->stack->messenger->texts('send')));

        $this->stack->say('/secret hh-token abc123456789');
        self::assertStringContainsString('/secret Отклики: hh-token <значение>', implode("\n", $this->stack->messenger->texts('send')), 'a personal secret saved in a chat of a project names the command of the project');
    }

    public function testWhenTheMessageCannotBeDeletedTheAgentOwnerIsTold(): void {
        $this->stack->messenger->deleteFails = true;

        $this->stack->say('/secret key2 another-secret-value');

        self::assertStringContainsString('удалите его сами', implode("\n", $this->stack->messenger->texts('send')));
    }

    public function testListsShowNamesOnlyAndTheJournalIsForTheAgentOwner(): void {
        $this->stack->say('/secret db-pass value-of-db');
        $this->stack->say('/secrets');
        $this->stack->say('/audit');
        $this->stack->say('/servers');

        $replies = implode("\n", $this->stack->messenger->texts('send'));
        self::assertStringContainsString('db-pass — password', $replies);
        self::assertStringNotContainsString('value-of-db', $replies);
        self::assertStringContainsString('Журнал команд пуст', $replies);
        self::assertStringContainsString('Цепочка журнала цела', $replies);
        self::assertStringContainsString('SSH-серверов нет', $replies);
    }
}
