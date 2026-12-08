<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\PHPUnit\AsyncTestCase;
use DomainException;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Peer\Models\PeerRename;
use OpenCCK\App\Settings\SettingsService;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\InMemorySettingRepository;

/**
 * The provider of a neighbour is named by the neighbour; renaming the neighbour renames the provider and every list
 * that names its models; the history keeps the old name.
 *
 * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
 */
final class PeerRenameTest extends AsyncTestCase {
    private InMemoryPeerRepository $peers;
    private SettingsService $settings;
    private ProviderPauses $pauses;
    private PeerRename $rename;
    private Member $agentOwner;
    private AgentIdentity $north;

    protected function setUp(): void {
        parent::setUp();
        $this->peers = new InMemoryPeerRepository();
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->settings = new SettingsService(new InMemorySettingRepository(), new Vault(new InMemorySecretRepository(), random_bytes(32)), [], static fn(array $env): ?string => null, static fn(): Member => $agentOwner);
        $this->pauses = new ProviderPauses(null, static fn(): int => 1000);
        $this->rename = new PeerRename($this->peers, $this->settings, $this->pauses);
        $this->north = AgentIdentity::generate();
        $this->peers->addPeer('north', 'https://north.example.com', 'north-token', $this->north->publicKey, null);
        $this->peers->allowKey(7, 'north-1a2b3c4d', $this->north->fingerprint());
    }

    public function testProviderNameComesFromPeerAdd(): void {
        self::assertSame('peer-north', $this->rename->providerOf($this->north->fingerprint()));
    }

    public function testAdmittedOnlyUsesAdmissionName(): void {
        $east = AgentIdentity::generate();
        $this->peers->allowKey(8, 'East', $east->fingerprint());
        self::assertSame('peer-east', $this->rename->providerOf($east->fingerprint()));
        self::assertNull($this->rename->providerOf(AgentIdentity::generate()->fingerprint()), 'an agent this one does not know');
    }

    public function testTwoNeighboursWithOneNameAreToldApart(): void {
        $other = AgentIdentity::generate();
        $this->peers->allowKey(9, 'north', $other->fingerprint());
        $name = $this->rename->providerOf($other->fingerprint());
        self::assertSame('peer-north-' . substr(str_replace('SHA256:', '', $other->fingerprint()), 0, 8), $name);
    }

    /** spec: brief/network.md#имена-моделей-соседа-и-псевдонимы — a suffixed name another agent holds gets a longer one */
    public function testSuffixedNameTakenByAnotherGetsALongerOne(): void {
        $other = AgentIdentity::generate();
        $hex = str_replace('SHA256:', '', $other->fingerprint());
        $this->peers->addPeer('north-' . substr($hex, 0, 8), 'https://n2.example.com', 'n2-token', AgentIdentity::generate()->publicKey, null);
        $this->peers->allowKey(9, 'north', $other->fingerprint());

        self::assertSame('peer-north-' . substr($hex, 0, 16), $this->rename->providerOf($other->fingerprint()));
    }

    public function testRenameRewritesLists(): void {
        $this->settings->set($this->agentOwner, 'LLM_MAIN_MODELS', 'peer-north:claude:opus,openrouter:a/b,peer-northern:x');
        $this->settings->set($this->agentOwner, 'MEDIA_IMAGE_MODELS', 'peer-north:openrouter:author/pic');

        $rewritten = $this->rename->rename($this->agentOwner, 'north', 'south');

        self::assertSame('peer-south:claude:opus,openrouter:a/b,peer-northern:x', $this->settings->current('LLM_MAIN_MODELS'), 'the boundary is the colon');
        self::assertSame('peer-south:openrouter:author/pic', $this->settings->current('MEDIA_IMAGE_MODELS'));
        self::assertGreaterThanOrEqual(2, $rewritten);
        self::assertNotNull($this->peers->peer('south'));
        self::assertNull($this->peers->peer('north'));
        self::assertSame('peer-south', $this->rename->providerOf($this->north->fingerprint()));
    }

    /** spec: brief/network.md#принимающая-сторона — the provider of the neighbour's models follows the rename */
    public function testRenameTellsTheProviders(): void {
        $told = [];
        $rename = new PeerRename($this->peers, $this->settings, $this->pauses, static function (string $fingerprint) use (&$told): void {
            $told[] = $fingerprint;
        });
        $rename->rename($this->agentOwner, 'north', 'south');
        self::assertSame([$this->north->fingerprint()], $told);
    }

    public function testRenameOfAnAdmittedOnlyAgentRenamesItsAdmission(): void {
        $east = AgentIdentity::generate();
        $this->peers->allowKey(8, 'east', $east->fingerprint());
        $this->rename->rename($this->agentOwner, 'east', 'west');
        self::assertSame('peer-west', $this->rename->providerOf($east->fingerprint()));
    }

    public function testRenameMovesPauses(): void {
        $this->pauses->pause('peer-north:opus', 5000, ProviderPauses::LIMIT);
        $this->pauses->pause('peer-north', 6000, ProviderPauses::LIMIT);
        $this->pauses->pause('peer-northern', 7000, ProviderPauses::LIMIT);

        $this->rename->rename($this->agentOwner, 'north', 'south');

        self::assertNotNull($this->pauses->of('peer-south:opus'));
        self::assertNotNull($this->pauses->of('peer-south'));
        self::assertNull($this->pauses->of('peer-north'));
        self::assertNull($this->pauses->of('peer-north:opus'));
        self::assertNotNull($this->pauses->of('peer-northern'), 'another neighbour keeps its pause');
    }

    public function testTakenNameIsRefused(): void {
        $this->peers->addPeer('east', 'https://east.example.com', 'east-token', AgentIdentity::generate()->publicKey, null);
        $this->peers->allowKey(10, 'admitted', AgentIdentity::generate()->fingerprint());
        foreach (['east', 'Bad Name', 'admitted', 'nobody'] as $taken) {
            $from = $taken === 'nobody' ? 'ghost' : 'north';
            try {
                $this->rename->rename($this->agentOwner, $from, $taken === 'nobody' ? 'free' : $taken);
                self::fail($from . ' → ' . $taken);
            } catch (DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertNotNull($this->peers->peer('north'), 'nothing changed');
    }

    public function testRewriteKeepsOtherProviders(): void {
        self::assertSame('a:b, peer-south:x;peer-southx:y', PeerRename::rewrite('a:b, peer-north:x;peer-southx:y', 'peer-north', 'peer-south'));
        self::assertSame('peer-northern:x', PeerRename::rewrite('peer-northern:x', 'peer-north', 'peer-south'));
    }
}
