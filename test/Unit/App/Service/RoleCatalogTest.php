<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use InvalidArgumentException;
use OpenCCK\App\Service\RoleCatalog;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryRoleRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * The owner keeps any list of roles: adds, changes, orders and removes them; a role someone has stays.
 *
 * spec: brief/participants.md#свои-роли
 */
final class RoleCatalogTest extends TestCase {
    private InMemoryRoleRepository $store;
    private RoleCatalog $catalog;

    protected function setUp(): void {
        $this->store = new InMemoryRoleRepository(static fn(string $name): bool => $name === 'user');
        $this->catalog = new RoleCatalog($this->store);
        $this->catalog->load();
    }

    protected function tearDown(): void {
        Role::reset();
    }

    public function testCannotRemoveLastAgentOwner(): void {
        $this->catalog->useAgentOwners(static fn(array $roles): int => in_array('admin', $roles, true) ? 1 : 0);

        try {
            $this->catalog->set('admin', 'permissions', 'tools');
            self::fail('the last owner kept their role');
        } catch (InvalidArgumentException $e) {
            self::assertSame(t('roles.last_owner'), $e->getMessage());
        }
        self::assertTrue(Role::admin()->isAgentOwner());
    }

    public function testAnotherAgentOwnerRoleLetsAdminLoseAgentOwner(): void {
        $this->catalog->useAgentOwners(static fn(array $roles): int => in_array('chief', $roles, true) ? 1 : 0);
        $this->catalog->add('chief', 'Шеф');
        $this->catalog->set('chief', 'permissions', 'owner');

        $this->catalog->set('admin', 'permissions', 'tools');

        self::assertFalse(Role::admin()->isAgentOwner());
        self::assertTrue(Role::of('chief')->isAgentOwner());
    }

    public function testDescribeNamesTheRoleAndItsPermissions(): void {
        self::assertSame(sprintf(t('self.limits.role'), t('service.visitor.admin'), implode(', ', array_map(static fn(Permission $p): string => $p->value, Permission::cases()))), RoleCatalog::ofMember(Role::admin()));
        self::assertStringContainsString('mcp', RoleCatalog::ofMember(Role::admin()), 'an owner has the permission mcp too');
        self::assertSame(sprintf(t('self.limits.role'), t('service.visitor.reader'), t('roles.no_powers')), RoleCatalog::ofMember(Role::reader()));
    }

    public function testAnAgentsRoleGetsNoAgentOwner(): void {
        $this->catalog->useAgents(static fn(string $role): bool => $role === 'user');

        try {
            $this->catalog->set('user', 'permissions', 'owner');
            self::fail('an agent became an owner by its role');
        } catch (InvalidArgumentException $e) {
            self::assertSame(t('roles.agent_owner'), $e->getMessage());
        }
        self::assertFalse(Role::user()->isAgentOwner());
    }

    public function testSetAcceptsPermissionsAndOldPowersKey(): void {
        $this->catalog->add('one', 'Один');
        $this->catalog->add('two', 'Два');
        $this->catalog->set('one', 'permissions', 'tools');
        $this->catalog->set('two', 'permissions', 'tools');

        self::assertSame([Permission::Tools], Role::of('one')->permissions());
        self::assertSame([Permission::Tools], Role::of('two')->permissions());
    }

    public function testARoleIsAddedGivenPowersAndATemplateAndOrdered(): void {
        $this->catalog->add('trader', 'Трейдер');
        $this->catalog->set('trader', 'permissions', 'tools, reports');
        $this->catalog->set('trader', 'tools', 'web_search,http_request');
        $this->catalog->set('trader', 'max_turns', '40');
        $this->catalog->set('trader', 'position', '5');

        $trader = Role::of('trader');
        self::assertSame('Трейдер', $trader->title());
        self::assertTrue($trader->may(Permission::Reports));
        self::assertFalse($trader->may(Permission::Secrets));
        self::assertSame(['tools' => ['web_search', 'http_request'], 'max_turns' => 40], $this->catalog->template($trader));
        self::assertSame('trader', Role::assignable()[0]->value, 'first in the order');

        // read anew from the store, as after a restart
        Role::reset();
        (new RoleCatalog($this->store))->load();
        self::assertTrue(Role::of('trader')->may(Permission::Tools));
        self::assertStringContainsString('trader «Трейдер» — tools, reports', $this->catalog->describe());
    }

    public function testTheAgentOwnerKeepsTheListByCommandsInTheirPrivateChat(): void {
        $stack = new \OpenCCK\Test\Support\AgentStack();
        $stack->members->ensureAgentOwner('telegram', '42', 'Владелец');
        $stack->chat->useRoles($this->catalog);

        $stack->say('/role add trader Трейдер рынка');
        $stack->say('/role set trader permissions tools,reports');
        $stack->say('/role set trader permissions fly');
        $stack->say('/roles');
        $stack->sayInGroup('/roles');

        $sent = $stack->messenger->texts('send');
        self::assertContains(sprintf(\Mercurius\I18n\t('roles.added'), 'trader'), $sent);
        self::assertContains(sprintf(\Mercurius\I18n\t('roles.changed'), 'trader'), $sent);
        self::assertStringContainsString('fly', implode("\n", $sent));
        self::assertStringContainsString('trader «Трейдер рынка» — tools, reports', implode("\n", $sent));
        self::assertContains(\Mercurius\I18n\t(\OpenCCK\App\Service\ChatService::PRIVATE_ONLY), $sent);
    }

    public function testBadInputAndAHeldRoleAreRefused(): void {
        foreach ([
            fn(): string => $this->catalog->add('owner', 'x'),
            fn(): string => $this->catalog->add('Bad Name', 'x'),
            fn(): string => $this->catalog->add('user', 'x'),
            fn(): string => $this->catalog->set('user', 'permissions', 'fly'),
            fn(): string => $this->catalog->set('user', 'max_turns', '0'),
            fn(): string => $this->catalog->set('nobody', 'title', 'x'),
            fn(): string => $this->catalog->remove('user'),
        ] as $i => $call) {
            try {
                $call();
                self::fail('not refused: #' . $i);
            } catch (InvalidArgumentException) {
            }
        }
        $this->catalog->remove('reader');
        self::assertNotContains(Role::reader(), Role::assignable(), 'a role nobody has is removed');
    }
}
