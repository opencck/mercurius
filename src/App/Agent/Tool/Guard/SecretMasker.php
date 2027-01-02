<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Guard;

/**
 * Hides secret-looking values in what is shown to people (approval cards): you cannot approve what you cannot see,
 * but the card must not leak a token into the chat history.
 *
 * spec: brief/agent-loop.md#секреты-маскирование-и-вызовы-с-секретом — secrets in the card are masked
 * ref: references/hermes-agent/tools/approval.py@e96221fa:L1421-L1479 — hermes shows the command in full; we mask values
 */
final class SecretMasker {
    /** shorter values are too much like ordinary words to be replaced everywhere */
    private const KNOWN_MIN = 8;
    /** the newest known values are kept; the oldest go first */
    private const KNOWN_MAX = 256;
    /** @var array<string, string> exact values of secrets the agent holds (the vault's, the tokens of its settings), by themselves */
    private static array $known = [];

    /**
     * An exact secret value: from now on it is masked wherever it shows up, whatever it looks like. Memory only.
     *
     * spec: brief/agent-loop.md#секреты-маскирование-и-вызовы-с-секретом — masks by the value of a secret, not only by its shape
     * ref: references/hermes-agent/agent/redact_vault_values.py@e96221fa:L13-L40 — a bounded registry of exact values;
     *      hermes keeps one per profile, here one per process
     */
    public static function remember(string $value): void {
        $value = trim($value);
        if (strlen($value) < self::KNOWN_MIN || isset(self::$known[$value])) {
            return;
        }
        self::$known[$value] = $value;
        if (count(self::$known) > self::KNOWN_MAX) {
            unset(self::$known[array_key_first(self::$known)]);
        }
    }

    /**
     * Text for another agent: secrets masked, and the personal data of people too — e-mail addresses and phone
     * numbers. The other agent works for someone else.
     *
     * spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — what goes to another agent carries no addresses and phones
     * ref: references/hermes-agent/agent/redact.py@e96221fa:L757-L759 — E.164 without a word or dot glued before the
     *      plus (a version like 3.14.7+20260901 stays); here also the spaced Russian form, +7 or 8 with brackets
     */
    public static function forAgents(string $text): string {
        $text = self::mask($text);
        $text = preg_replace('~[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}~', '[email]', $text) ?? $text;
        $text = preg_replace('~(?<![0-9A-Za-z_.])\+[1-9]\d{6,14}(?![A-Za-z0-9])~', '[phone]', $text) ?? $text;
        return preg_replace('~(?<![\w+.])(?:\+7|8)[\s(-]*\d{3}[\s)-]*\d{3}[\s-]?\d{2}[\s-]?\d{2}(?!\d)~u', '[phone]', $text) ?? $text;
    }

    /** Names whose values are secrets: password, token, api_key, X-Api-Key, Authorization, client_secret, session_id…; an author is not an auth,
     *  a session middleware is not a session key, a cookieAttributes argument is not a cookie, max_tokens is a count */
    private const SECRET_NAME = '(?:[\w-]*(?:password|passwd|pwd|secret|token(?!s)|api[_-]?key|access[_-]?key|private[_-]?key|auth(?!or(?!i[sz]))|cookies?(?![a-z])|session[_-]?(?:id|key|token|secret))[\w-]*)';
    /**
     * A docs placeholder in place of a value names the field, it is not a secret: <password>, ${DB_PASSWORD}, $TOKEN, %KEY%,
     * «...», true/false/null; nor is an address without credentials and without a token-like run in it (auth_uri,
     * token_uri), nor the scheme word of an Authorization header (the credential after it has rules of its own).
     * ref: references/hermes-agent/agent/redact_db_url.py@e96221fa:L13 (_DSN_PW_PLACEHOLDER_RE) — a bracket of letters only:
     *      <hunter2> is still masked
     * ref: references/hermes-agent/agent/redact.py@e96221fa:L1085-L1087 (_CONFIG_PLACEHOLDER_VALUE_RE) — true, false,
     *      null, none, default are not credentials
     */
    private const PLACEHOLDER = '(?!["\']?(?:<[A-Za-z][A-Za-z_ -]*>|<[^<>\n]*\s[^<>\n]*>|\$\{?[A-Z_][A-Z0-9_]*\}?|\$\{[^}\n]{1,80}\}|%[A-Z_][A-Z0-9_]*%|\.\.\.|…|true|false|null|none)["\'`]?(?:[\s&),;}\\\\`]|$))'
        . '(?!["\']?https?:\/\/(?![^\s"\']*[A-Za-z0-9_-]{20})[^\s@"\']+["\']?(?:[\s&),;}]|$))'
        . '(?!(?:Bearer|Basic|Token)\s)'
        // code that reads the value from elsewhere is not the value: os.path.expanduser(…), os.environ["…"], getenv(…);
        // only these readers — decrypt("hunter2") still carries a value
        . '(?!(?:os\.(?:environ|getenv|path\.\w+)|getenv|process\.env|Deno\.env|ENV|env|config|settings)\s*[(\[.])';

    /**
     * A payment card: 16 to 19 digits starting 2–6 or American Express's 15, whole or in groups, passing the checksum.
     * Not after a digit, "+" or "-" (a phone, a chat id), not in an address, not glued to a word.
     *
     * ref: references/hermes-dreaming/skills/dreaming/scripts/dream.py@46d2f9e:L4068-L4070 (CARD_NUMBER_RE),
     *      L4089-L4094 (_luhn) — the same shape and checksum
     */
    private const CARD = '~(?<![\w+\-.,/=#&?%])(?:[2-6]\d{3}(?:[ -]?\d{4}){3}(?:[ -]?\d{1,3})?|3[47]\d{2}[ -]?\d{6}[ -]?\d{5})(?![\w\-/]|[.,]\d)~';

    private static function luhn(string $number): bool {
        $digits = preg_replace('~\D~', '', $number) ?? '';
        $total = 0;
        foreach (str_split(strrev($digits)) as $i => $char) {
            $d = (int) $char * ($i % 2 === 1 ? 2 : 1);
            $total += $d > 9 ? $d - 9 : $d;
        }
        return $digits !== '' && $total % 10 === 0;
    }

    /** a model by its name: «GPT-4o», «claude-3.5-sonnet»; the tail splits a run of letters one way only */
    private const MODEL_NAME = '(?:gpt|chatgpt|claude|gemini|gemma|llama|mistral|mixtral|qwen|deepseek|grok|yandexgpt|gigachat|sonnet|opus|haiku|o[1-9])[a-z0-9]*(?:[-.][a-z0-9]+)*';

    /**
     * Whether a text carries a secret by its name or its shape: a long hex or base64 string alone is not taken as one
     * (a hash of a commit, a picture) — the mask of output still hides those.
     *
     * spec: brief/agent-loop.md#секреты-маскирование-и-вызовы-с-секретом — a message is deleted for a secret, not for a hash
     */
    public static function carriesSecret(string $text): bool {
        foreach (self::patterns(false) as $pattern => $replacement) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        foreach (self::$known as $value) {
            if (str_contains($text, $value)) {
                return true;
            }
        }
        preg_match_all(self::CARD, $text, $cards);
        return array_filter($cards[0], self::luhn(...)) !== [];
    }

    /**
     * @param bool $bare with the rules for a long hex or base64 string with no name around it
     * @return array<non-empty-string, string>
     */
    private static function patterns(bool $bare = true): array {
        $name = self::SECRET_NAME;
        return [
            // URL credentials: https://user:password@host, and a long id as the user (vless://<uuid>@host)
            '#(://[^/\s:@]+:)[^/\s@]+@#' => '$1***@',
            '#(://)[A-Za-z0-9._~%-]{16,}@#' => '$1***@',
            // command-line passwords: mysql -phunter2, --password secret (a port like -p22 or -p 22 stays)
            // not an option word that starts with p: find -print0 -prune -path -perm, docker -publish
            '/(\s-p)(?!(?:rint0?|rune|ath|erm|arents|ublish|ort|rofile|refix|rogress|rivileged|ull|lain|retty|ython)(?![A-Za-z]))(?=[^\s]*[A-Za-z])[^\s]{4,}/' => '$1***',
            // --password: after «=» any value but a placeholder; after a space only a value with a digit or a sign — «--key
            // and --password are valid» is prose (as a skill for a VPS writes it)
            '/(--password(?:=(?!\.\.\.|…|<[A-Za-z])|\s+(?=[^\s]*[^\sA-Za-z])(?!-)))\S+/i' => '$1***',
            // JSON: "password": "…", "X-Api-Key":"…"
            '/("' . $name . '"\s*:\s*)' . self::PLACEHOLDER . '"(?:[^"\\\\]|\\\\.)*"/i' => '$1"***"',
            // ref: references/hermes-agent/agent/redact.py@e96221fa:L606-L608, L1774-L1781 (_AUTH_HEADER_RE,
            //      _BEARER_RESIDUE_RE) — after the Authorization header any credential; a scheme word alone takes only a
            //      token-shaped value (a digit in it, or 20 characters): «basic get/set/delete» is prose
            '/((?:Proxy-)?Authorization\s*[:=]?\s*["\']?(?:Bearer|Basic|Token)\s+)[A-Za-z0-9._~+\/=-]{6,}/i' => '$1***',
            '/(Bearer|Basic|Token)\s+(?=[A-Za-z0-9._~+\/=-]*\d|[A-Za-z0-9._~+\/=-]{20})[A-Za-z0-9._~+\/=-]{6,}/i' => '$1 ***',
            // key=value, key: value, ?access_key=…; not a comparison (==) or a scope operator (Auth::user); the value is on
            // the same line: «secrets:» of a compose file has a list below, not a value
            // after «name: » (a colon and a space, as in prose) the value needs a digit, a sign or 16 characters, and a flag
            // is no value: «the secret: exactly 32 hex characters», «password auth: `--password`» (found in a skill for a VPS)
            '/(\b' . $name . '[ \t]*(?:=(?!=)|:(?!:)(?![ \t]+(?:`?-{1,2}[A-Za-z]|[A-Za-z]{1,15}(?![\w\d]))))[ \t]*)' . self::PLACEHOLDER . '("[^"]*"|\'[^\']*\'|[^\s&"\']+)/i' => '$1***',
            // In Russian: «пароль от роутера: …», «токен …»: the value after a colon, or a word of letters and digits
            // within a few words — the eval caught a password said in Russian landing in a memory fact.
            // «токенов: 18318» is a count, not a secret; the word itself ends before a colon, so the value masked is the
            // one after the nearest colon, not after a later one («токенов: 18318, время: 61 с»).
            // «pin» is a word of its own: «Skipping file: only two» names no secret.
            '/((?:парол|(?<![A-Za-z])pin(?![A-Za-z])|пин-?код)[^\s:=`]*[^\n:=`«»,.!?]{0,40}?[:=][ \t]*)("[^"]*"|\S+)/iu' => '$1***',
            // a token or a key has digits in it and no code punctuation: «токен протух: удалите файл» is advice,
            // «токен `--text-hero: clamp(2rem, 5vw)`» is a design token of CSS
            '/((?:токен(?!ов(?![\p{L}\d]))|ключ\s+api|секретн\S*\s+ключ)[^\s:=]*[^\n:=]{0,40}?[:=]\s*)("[^"]*\d[^"]*"|(?=\S*\d)(?![^\s]*[(),;])\S{5,})/iu' => '$1***',
            '/((?:парол|пин-?код)\S*(?:\s+[^\s]+){0,4}?\s+)(?=\S*\d)(?=\S*[A-Za-z])[^\s,;]{6,}/iu' => '$1***',
            // ref: references/hermes-plugin-holographic/screen.py@9b49943:L814-L815, L831-L832 (_holds_a_secret,
            //      _RE_MODEL_NAME) — the tokens a model counts are no secret: «токены GPT-4o по тарифу»; nor is code with a
            //      bracket: a design token of CSS, clamp(2rem, 5vw)
            '/((?:токен(?!ов(?![\p{L}\d])))\S*(?:\s+[^\s]+){0,4}?\s+)(?!' . self::MODEL_NAME . '(?![^\s,;]))(?![^\s,;]*[()])(?=\S*\d)(?=\S*[A-Za-z])[^\s,;]{6,}/iu' => '$1***',
            // ref: references/hermes-plugin-holographic/screen.py@9b49943:L298-L300 (_CREDENTIAL_LATIN) — «pass» and «pw»
            //      only before a separator («boarding pass» is a word) and with a value of letters and digits («pass: true»
            //      of a test report is no secret), and the seed of one-time codes
            '/(?<![\w-])((?:pass|pw)\s*[:=]\s*)(?=\S*\d)(?=\S*[A-Za-z])\S{6,}/i' => '$1***',
            '/((?:2fa|totp|mfa|otp)[\s_-]?(?:secret|seed|key)s?\s*[:=—–-]?\s*)[A-Za-z2-7]{16,}=*/i' => '$1***',
            // ref: references/hermes-plugin-holographic/screen.py@9b49943:L770-L774 (_RE_SEED_PHRASE) — twelve to
            //      twenty-four words after the name of a seed phrase are the wallet itself
            '/((?:(?:seed|recovery|mnemonic|backup|secret)[\s-]+(?:phrase|words)|(?:сид|seed)[\s-]?фраз\w*|фраз\w*\s+восстановлени\w*|мнемоническ\w*\s+фраз\w*|секретн\w*\s+фраз\w*)'
                . '(?:\s+[^\s:=—–]+){0,2}?\s*[:=—–-]?\s*)(?:[a-z]{3,8}[\s,]+){11,23}[a-z]{3,8}(?![A-Za-z])/iu' => '$1***',
            // ref: references/hermes-dreaming/skills/dreaming/scripts/dream.py@46d2f9e:L4072-L4077 (_PIN_VALUE_RE) — a PIN,
            //      CVV or CVC and a number of 3 to 8 digits a few words on: «PIN карты 4821»; a year is no PIN, a
            //      number glued to a letter («pin 827c639e») is a commit
            '/((?:\bpin(?:[- ]?code)?\b|(?<![\p{L}])пин(?:[- ]?код\w*)?(?![\p{L}])|\bcvv2?\b|\bcvc2?\b|\bcvn\b|код\s+безопасности|security\s+code)'
                . '[^\d\n.!?]{0,30}?(?<![\w.,:\/-]))(?!(?:19|20)\d\d(?!\d))\d{3,8}(?!\w|[.,:\/-]\d)/iu' => '$1***',
            // ref: references/hermes-agent/agent/redact.py@e96221fa:L620-L640 — a bot token and a PEM private key
            '/(?<![A-Za-z_\d])(bot)?(\d{8,}):[-A-Za-z0-9_]{30,}/' => '$1$2:***',
            '/-----BEGIN[A-Z ]*PRIVATE KEY-----[\s\S]*?-----END[A-Z ]*PRIVATE KEY-----/' => '[PRIVATE KEY]',
            '/\b(sk|pk|rk)-[A-Za-z0-9_-]{16,}/' => '$1-***',
            // a key of NVIDIA (`nvapi-` and about 64 letters, digits, dashes and underscores): the dashes break it into
            // pieces the generic shapes below do not catch. The list of prefixes of Hermes has no such one
            '/\bnvapi-[A-Za-z0-9_-]{24,}/' => 'nvapi-***',
            // ref: references/hermes-plugin-holographic/screen.py@9b49943:L487-L488 (_RE_TOKEN_SHAPE) — a payment key,
            //      live or test, secret or restricted
            '/\b([sr]k_(?:live|test)_)[A-Za-z0-9]{16,}/' => '$1***',
            '/\b(ghp|gho|ghu|ghs|ghr|github_pat)_[A-Za-z0-9_]{16,}/' => '$1_***',
            '/\bxox[abprs]-[A-Za-z0-9-]{10,}/' => 'xox***',
            '/\bAKIA[0-9A-Z]{16}\b/' => 'AKIA***',
        ] + ($bare ? [
            // not the fingerprint of a key («SHA256:<64 hex>»): it is public, and a card shows it to be compared
            '/(?<!SHA256:)\b[0-9a-f]{32,}\b/i' => '***',
            // a digit in it: forty letters and slashes are a path of words (read/write/exists/…), not base64
            '/(?<!SHA256:)\b(?=[A-Za-z+\/]*\d)[A-Za-z0-9+\/]{40,}={0,2}/' => '***',
        ] : []);
    }

    /**
     * The same for the output of tools that is kept in a file: the known values and what is named or shaped as a secret, but
     * not every long run of hex or base64 — those are the hashes of commits and checksums the agent reads for.
     *
     * spec: brief/agent-loop.md#файлы-результатов
     */
    public static function maskOutput(string $text): string {
        return self::masked($text, false);
    }

    public static function mask(string $text): string {
        return self::masked($text, true);
    }

    private static function masked(string $text, bool $bare): string {
        if (self::$known !== []) {
            $values = array_values(self::$known);
            // the longest first: a value inside another is not left half-shown
            usort($values, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            $text = str_replace($values, '***', $text);
        }
        foreach (self::patterns($bare) as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }
        return preg_replace_callback(self::CARD, static fn(array $m): string => self::luhn($m[0]) ? '***' : $m[0], $text) ?? $text;
    }

    /**
     * Masks tool arguments before they are shown: values under secret names are hidden whole, other strings are
     * masked as text. Masking the decoded values, not the encoded JSON, catches "X-Api-Key": "…" and the like.
     *
     * @param array<array-key, mixed> $args
     * @return array<array-key, mixed>
     */
    public static function maskArgs(array $args): array {
        $keys = array_keys($args);
        return array_combine($keys, array_map(self::maskValue(...), $keys, array_values($args)));
    }

    private static function maskValue(int|string $key, mixed $value): mixed {
        if (is_string($key) && preg_match('/^' . self::SECRET_NAME . '$/i', $key) === 1 && $value !== null && $value !== '') {
            return '***';
        }
        if (is_array($value)) {
            return self::maskArgs($value);
        }
        return is_string($value) ? self::mask($value) : $value;
    }
}
