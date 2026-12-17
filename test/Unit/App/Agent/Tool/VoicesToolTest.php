<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Files\VoicesTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Voice\KnownVoices;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Media\VoiceprintService;
use OpenCCK\Infrastructure\Services\ServiceModules;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryKnownVoiceRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;

final class VoicesToolTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private FakeHttpClient $http;
    private KnownVoices $voices;

    /** @param array{int, array<non-empty-string, string>, string} $embed */
    private function tool(array $embed): VoicesTool {
        $this->sandbox = new FakeSandbox();
        $this->http = new FakeHttpClient([
            'http://voiceprint:8000/health' => [200, [], '{"status":"ok"}'],
            'http://voiceprint:8000/v1/embed' => $embed,
        ]);
        $client = new HttpClient($this->http, []);
        $modules = new ServiceModules($client);
        $modules->add(VoiceprintService::MODULE, 'http://voiceprint:8000', 'token-0123456789abcdef');
        $modules->check();
        $this->voices = new KnownVoices(new InMemoryKnownVoiceRepository(), str_repeat('k', 32), VoiceprintService::EMBEDDING);
        return new VoicesTool($this->sandbox, $this->voices, new VoiceprintService($client, $modules), new InMemoryMemberRepository());
    }

    private static function member(): Member {
        return new Member(1, MemberType::Human, Role::admin(), null);
    }

    private static function policy(string $context): MemberPolicy {
        return new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true, mcpContext: $context);
    }

    private static function context(): ToolContext {
        return new ToolContext(3, 9, self::member(), new NullCancellation(), self::policy('member:1'));
    }

    /** @return array{int, array<non-empty-string, string>, string} */
    private static function print(): array {
        $v = array_fill(0, 192, 0.0);
        $v[0] = 1.0;
        return [200, [], json_encode(['vector' => $v, 'dimension' => 192, 'speech' => 6.5], JSON_THROW_ON_ERROR)];
    }

    public function testRememberingIsTheMembersCardEachTimeAndOnlyInAPrivateChat(): void {
        $tool = $this->tool(self::print());
        $args = $tool->prepare(['action' => 'remember', 'name' => 'Иван', 'path' => 'inbox/ivan.ogg'], self::member(), self::policy('member:1'), new NullCancellation());
        self::assertIsArray($args);
        self::assertSame(DangerClass::Irreversible, $tool->danger($args));
        self::assertInstanceOf(\OpenCCK\App\Agent\Tool\ExactGrantOnly::class, $tool, 'no grant covers a person\'s print');
        self::assertSame(DangerClass::Irreversible, $tool->danger(['action' => 'forget']));
        self::assertSame(1, $args['holder']);
        self::assertStringContainsString('Иван', $tool->describe($args));
        self::assertIsString($tool->prepare(['action' => 'remember', 'name' => 'Иван', 'path' => 'a.ogg'], self::member(), self::policy('group:5'), new NullCancellation()));
        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'list']));
    }

    public function testASampleBecomesAKnownVoiceThatTheMemberCanForget(): void {
        $tool = $this->tool(self::print());
        $this->sandbox->files[1]['inbox/ivan.ogg'] = 'OGG';

        $result = $tool->execute(['action' => 'remember', 'name' => 'Иван', 'path' => 'inbox/ivan.ogg', 'holder' => 1], self::context());

        self::assertFalse($result->isError, $result->content);
        [$known, $names] = $this->voices->forMatching(1);
        self::assertSame(['voice:1' => 'Иван'], $names);
        self::assertEqualsWithDelta(1.0, $known[0]['vector'][0], 1e-6);
        self::assertStringContainsString('Иван', $tool->execute(['action' => 'list'], self::context())->content);
        self::assertFalse($tool->execute(['action' => 'forget', 'name' => 'иван'], self::context())->isError);
        self::assertSame([[], []], $this->voices->forMatching(1));
    }

    public function testABadSampleIsRefusedWithItsReason(): void {
        $tool = $this->tool([422, [], '{"error":{"message":"more than one voice","type":"invalid_request_error","code":"several_voices"}}']);
        $this->sandbox->files[1]['two.ogg'] = 'OGG';

        $result = $tool->execute(['action' => 'remember', 'name' => 'Иван', 'path' => 'two.ogg', 'holder' => 1], self::context());

        self::assertTrue($result->isError);
        self::assertStringNotContainsString('tool.voices', $result->content);
        self::assertSame([[], []], $this->voices->forMatching(1));
    }
}
