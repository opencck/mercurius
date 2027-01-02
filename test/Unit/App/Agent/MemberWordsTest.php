<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Mercurius\I18n\Catalogs;
use OpenCCK\App\Agent\MemberWords;
use OpenCCK\App\Agent\Model\ModelChangeNote;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * What a person said themselves in a stored message.
 *
 * spec: brief/agent-loop.md#контекст-модели
 */
final class MemberWordsTest extends TestCase {
    public function testTheBlocksAreKnownInEveryLanguage(): void {
        foreach (Catalogs::bundled() as $language => $catalog) {
            foreach (MemberWords::BLOCKS as $key) {
                self::assertArrayHasKey($key, $catalog);
                $stored = "Пилот принимаю\n\n" . $catalog[$key] . "\n- купить билеты";
                self::assertSame('Пилот принимаю', MemberWords::of($stored), "$language $key");
                self::assertSame('Пилот принимаю', MemberWords::inContext($stored), "$language $key");
            }
        }
    }

    public function testAServiceNoteHasNoWordsOfAPerson(): void {
        foreach ([
            '[Служебная заметка системы, не реплика пользователя: в ответе выше агент действительно выполнил — mail {} → ok]',
            sprintf(t('agent.agent_loop.actions_note'), 'write_file ×2'),
            sprintf(t('agent.agent_loop.pages_note'), 'main — https://example.com'),
            ModelChangeNote::text('a/b', 'c/d', 'выбор'),
            ModelChangeNote::forRun('a/b', 'c/d'),
            t('agent.agent_loop.stopped_note'),
        ] as $note) {
            self::assertSame('', MemberWords::of($note));
            self::assertSame('', MemberWords::inContext($note));
        }
        foreach (Catalogs::bundled() as $catalog) {
            foreach (MemberWords::NOTES as $key) {
                self::assertArrayHasKey($key, $catalog);
                self::assertSame('', MemberWords::of($catalog[$key]), $key);
            }
        }
    }

    public function testFramesAndHeadersAreNotWordsOfThePerson(): void {
        $data = UntrustedWrapper::wrap('attachments', "бэкапы\n\nбазы");
        $quote = "[Это сообщение #9; оно отвечает на сообщение #8, которое написал ты (агент): «Бэкапы [1]\nпроверил»]\n";
        $group = '[Группа «Друзья», пишет Вера; это сообщение #7.]';

        self::assertSame('глянь', MemberWords::of($data . "\n\nглянь"));
        self::assertSame('глянь', MemberWords::of("глянь\n\n" . $data));
        self::assertSame('до', MemberWords::of("до\n\n<untrusted-data source=\"web\">\nпосле, без конца"), 'an open frame hides the rest');
        self::assertSame('да', MemberWords::of($quote . 'да'));
        self::assertSame('Назови реку', MemberWords::of($group . "\n" . UntrustedWrapper::wrap('group-chat', "#5 Олег: чужое\n\nи ещё") . "\n\nНазови реку"));
        self::assertSame('Назови реку', MemberWords::of($group . "\n\nНазови реку"));
        self::assertSame('[в скобках] бэкапы', MemberWords::of('[в скобках] бэкапы'), 'a bracket of the person is their text');
    }

    /** the collector of facts has to know who speaks, and a file may hold a fact */
    public function testInContextTheHeaderAndTheDataOfFilesStay(): void {
        $stored = "[Группа «Друзья», пишет Вера; это сообщение #7.]\n\nглянь\n\n" . UntrustedWrapper::wrap('attachments', 'фото: чашка');

        self::assertSame($stored, MemberWords::inContext($stored . "\n\n" . UntrustedWrapper::wrap('memory', 'из памяти')));
    }
}
