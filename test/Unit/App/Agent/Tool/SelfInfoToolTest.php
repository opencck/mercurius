<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\PromptBuilder;
use OpenCCK\App\Agent\Tool\Self\SelfInfoTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;

/**
 * The agent learns about itself on demand: an index of topics, then a topic with what is true now; the prompt holds
 * only the pointer.
 *
 * spec: brief/agent-loop.md#знания-агента-о-себе
 */
final class SelfInfoToolTest extends AsyncTestCase {
    public function testAnIndexThenATopicWithWhatIsTrueNow(): void {
        $asked = [];
        $tool = new SelfInfoTool([
            'network' => static function (ToolContext $c) use (&$asked): string {
                $asked[] = $c->member->id;
                return 'адрес https://agent.example';
            },
            'modules' => static fn(ToolContext $c): string => 'browser: работает',
        ]);
        $context = new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), 'Owner'), new NullCancellation());

        $index = $tool->execute([], $context)->content;
        self::assertStringContainsString('network', $index);
        self::assertStringContainsString('modules', $index);
        self::assertCount(0, $asked, 'the index computes nothing');

        self::assertSame('адрес https://agent.example', $tool->execute(['topic' => 'network'], $context)->content);
        self::assertSame([1], $asked);
        self::assertStringContainsString('"enum":["index","network","modules"]', json_encode($tool->definition()->parameters, JSON_THROW_ON_ERROR));
    }

    /** spec: brief/agent-loop.md#поиск-и-части-справки — a detail is found by the words of a question */
    public function testADetailIsFoundByWords(): void {
        $topics = [];
        foreach (['settings_file', 'channels', 'projects', 'permissions', 'machines', 'jobs'] as $topic) {
            $topics[$topic] = static fn(ToolContext $c): string => \Mercurius\I18n\t('self.' . $topic);
        }
        $topics['broken'] = static function (ToolContext $c): string {
            if ($c->conversationId > 0) {
                throw new \RuntimeException('secret-detail');
            }
            return '';
        };
        $tool = new SelfInfoTool($topics);
        $context = new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), 'Owner'), new NullCancellation());

        $found = $tool->execute(['query' => 'как поменять слова в строке состояния, пока агент работает'], $context)->content;
        self::assertStringStartsWith('[settings_file]', $found);
        self::assertStringNotContainsString('secret-detail', $found);
        self::assertLessThanOrEqual(5 * 860, mb_strlen($found));
        self::assertStringStartsWith('[projects]', $tool->execute(['query' => 'передать проект другому участнику'], $context)->content);
        self::assertStringContainsString('projects', $tool->execute(['query' => 'zzzqqq'], $context)->content, 'nothing found: the topics are named');
    }

    public function testALongTopicGoesInParts(): void {
        $lines = [];
        for ($i = 1; $i <= 60; $i++) {
            $lines[] = sprintf('Строка %03d: %s', $i, str_repeat('слово ', 15));
        }
        $tool = new SelfInfoTool(['long' => static fn(ToolContext $c): string => implode("\n", $lines), 'short' => static fn(ToolContext $c): string => 'коротко']);
        $context = new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), 'Owner'), new NullCancellation());

        $seen = '';
        for ($part = 1; $part <= 3; $part++) {
            $text = $tool->execute(['topic' => 'long', 'part' => $part], $context)->content;
            self::assertLessThan(3000, mb_strlen($text));
            $seen .= $text;
        }
        foreach ($lines as $line) {
            self::assertStringContainsString(rtrim($line), $seen, 'nothing is lost between the parts');
        }
        self::assertSame($tool->execute(['topic' => 'long'], $context)->content, $tool->execute(['topic' => 'long', 'part' => 1], $context)->content);
        self::assertSame('коротко', $tool->execute(['topic' => 'short', 'part' => 4], $context)->content);
    }

    /** spec: brief/network.md#сообщения-агента-в-места — the agent learns of places for agents from its topics */
    public function testTheTopicsNamePlacesForAgents(): void {
        foreach (['PostMessage', 'AskMessage', 'ListPlaces', 'peer_places', '/stream write'] as $named) {
            self::assertStringContainsString($named, \Mercurius\I18n\t('self.places'));
        }
        self::assertStringContainsString('network', \Mercurius\I18n\t('self.channels'));
    }

    /** spec: brief/models.md#провайдер-nvidia — asked about NVIDIA models, it knows the names, the limit and the terms */
    public function testTheModelsTopicTellsOfNvidia(): void {
        foreach (['ru', 'en', 'zh'] as $lang) {
            $text = \Mercurius\I18n\Catalogs::bundled()[$lang]['self.models.nvidia'] ?? '';
            foreach (['NVIDIA_API_KEY', 'nvidia:nvidia/nemotron-3.5-super-vl-120b-a12b', 'nvidia:black-forest-labs/flux-3-image-klein', 'build-nvidia', '429', 'NVIDIA AI Enterprise', 'model_list catalog'] as $named) {
                self::assertStringContainsString($named, $text, $lang . ': ' . $named);
            }
            self::assertDoesNotMatchRegularExpression('/nvapi-[A-Za-z0-9_-]{8,}/', $text, 'the shape of a key, never a key');
        }
        $topics = file_get_contents(dirname(__DIR__, 5) . '/bootstrap/11-http.php');
        self::assertIsString($topics);
        self::assertStringContainsString("t('self.models.nvidia')", $topics, 'the topic of models carries the paragraph');
    }

    /** spec: brief/connections.md#веб-приложение — asked how to open the agent in a browser or in Telegram, it knows */
    public function testTheChannelsTopicTellsOfTheWebApp(): void {
        foreach (['ru', 'en', 'zh'] as $lang) {
            $text = \Mercurius\I18n\Catalogs::bundled()[$lang]['self.channels'] ?? '';
            self::assertStringContainsString('Mini App', $text, $lang);
            self::assertStringContainsString('PWA', $text, $lang);
        }
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — asked how to talk to it by voice in the app, it knows */
    public function testTheChannelsTopicTellsOfVoiceInTheClientApp(): void {
        foreach (['ru', 'en', 'zh'] as $lang) {
            $text = \Mercurius\I18n\Catalogs::bundled()[$lang]['self.channels'] ?? '';
            self::assertStringContainsString('voice_generate', $text, $lang);
            self::assertStringContainsString('as=voice', $text, $lang);
            self::assertStringContainsString('whisper', $text, $lang);
        }
    }

    public function testThePromptHoldsOnlyThePointer(): void {
        $agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $prompt = PromptBuilder::system($agentOwner, new \DateTimeImmutable('2026-11-18 10:00 UTC'), instance: \Mercurius\I18n\t('agent.prompt_builder.self_info'));

        self::assertStringContainsString('self_info', $prompt);
        self::assertStringNotContainsString('/peer add', $prompt, 'the details are not in every prompt');
    }
}
