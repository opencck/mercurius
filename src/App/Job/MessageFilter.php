<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use function Mercurius\I18n\t;

/**
 * Which messages start a job by a message: whose (members of the agent by default, anyone only by the setter's choice)
 * and with which words (any of them; none — every message). Kept on the job as JSON.
 *
 * spec: brief/scheduler.md#задание-по-сообщению
 */
final class MessageFilter {
    public const FROM_MEMBERS = 'members';
    public const FROM_ANY = 'any';
    private const WORDS_MAX = 20;
    private const WORD_MAX = 60;

    /** @param list<string> $words in lower case */
    private function __construct(public readonly string $from, public readonly array $words) {}

    /** The stored filter; '' or a broken one is the default: members, every message. */
    public static function stored(string $json): self {
        /** @var mixed $data */
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return new self(self::FROM_MEMBERS, []);
        }
        $from = ($data['from'] ?? null) === self::FROM_ANY ? self::FROM_ANY : self::FROM_MEMBERS;
        /** @var mixed $given */
        $given = $data['words'] ?? null;
        $words = [];
        if (is_array($given)) {
            /** @var mixed $word */
            foreach ($given as $word) {
                if (is_string($word) && $word !== '') {
                    $words[] = $word;
                }
            }
        }
        return new self($from, $words);
    }

    /**
     * A filter from the tool's words: "any" or "members", the words separated by commas.
     *
     * @return self|string the filter, or why it is not one
     */
    public static function given(string $from, string $words): self|string {
        $from = trim($from) === '' ? self::FROM_MEMBERS : trim($from);
        if (!in_array($from, [self::FROM_MEMBERS, self::FROM_ANY], true)) {
            return t('job.message.bad_from');
        }
        $list = array_values(array_unique(array_filter(array_map(static fn(string $w): string => mb_strtolower(trim($w)), explode(',', $words)), static fn(string $w): bool => $w !== '')));
        if (count($list) > self::WORDS_MAX || array_filter($list, static fn(string $w): bool => mb_strlen($w) > self::WORD_MAX) !== []) {
            return sprintf(t('job.message.bad_words'), self::WORDS_MAX, self::WORD_MAX);
        }
        return new self($from, $list);
    }

    public function toJson(): string {
        return (string) json_encode(['from' => $this->from, 'words' => $this->words], JSON_UNESCAPED_UNICODE);
    }

    /** Whether a text has one of the words; with no words every text does. */
    public function wants(string $text): bool {
        if ($this->words === []) {
            return true;
        }
        $text = mb_strtolower($text);
        foreach ($this->words as $word) {
            if (str_contains($text, $word)) {
                return true;
            }
        }
        return false;
    }

    public function describe(): string {
        return sprintf(t('job.message.filter'), $this->from === self::FROM_ANY ? t('job.message.from_any') : t('job.message.from_members'), $this->words === [] ? '—' : implode(', ', $this->words));
    }
}
