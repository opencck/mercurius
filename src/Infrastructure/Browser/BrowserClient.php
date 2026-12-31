<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Browser;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The agent's side of the browser module (services/browser): navigate, read, click, type, screenshot, each in a named profile
 * whose logins survive restarts.
 *
 * spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер
 */
final class BrowserClient {
    private readonly string $token;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl,
        #[SensitiveParameter] string $token,
    ) {
        $this->token = $token;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<array-key, mixed>
     * @throws RuntimeException with a message for the model
     */
    public function call(string $action, array $body, Cancellation $cancellation, int $timeout = 90): array {
        $request = new Request(rtrim($this->baseUrl, '/') . '/' . $action, 'POST', json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setHeader('content-type', 'application/json');
        $request->setTransferTimeout($timeout);
        $request->setInactivityTimeout($timeout);
        $request->setBodySizeLimit(20_000_000);
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation);
        } catch (Throwable $e) {
            throw new RuntimeException(t('browser.browser_client.brauzer_ne_otvetil') . (new \ReflectionClass($e))->getShortName());
        }
        /** @var mixed $data */
        $data = json_decode($text, true, 16);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf(t('browser.browser_client.brauzer_otvetil_neponyatno_http'), $response->getStatus()));
        }
        if ($response->getStatus() !== 200) {
            throw new BrowserRefused($response->getStatus(), isset($data['error']) && is_string($data['error']) ? $data['error'] : sprintf('HTTP %d', $response->getStatus()));
        }
        return $data;
    }

    /**
     * A file goes into the page: its bytes stream from $localFile as the body, where it goes and its name in the
     * query; the answer is the page after it, as after a click.
     *
     * spec: brief/internet.md#загрузка-файла-в-браузер
     *
     * @param array{profile: string, tab?: string, holders?: string, tabsMax?: int, idleMinutes?: int, ref?: int, x?: int, y?: int, name: string} $query
     * @return array<array-key, mixed>
     * @throws RuntimeException with a message for the model
     */
    public function uploadFrom(array $query, string $localFile, Cancellation $cancellation): array {
        $url = rtrim($this->baseUrl, '/') . '/upload?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        try {
            $request = new Request($url, 'POST', StreamedContent::fromFile($localFile, 'application/octet-stream'));
            $request->setHeader('authorization', 'Bearer ' . $this->token);
            // the service picks the parser by the type: its body is the file itself
            $request->setHeader('content-type', 'application/octet-stream');
            $request->setTransferTimeout(self::DOWNLOAD_TIMEOUT);
            $request->setInactivityTimeout(115);
            $request->setBodySizeLimit(20_000_000);
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation);
        } catch (Throwable $e) {
            throw new RuntimeException(t('browser.browser_client.brauzer_ne_otvetil') . (new \ReflectionClass($e))->getShortName());
        }
        /** @var mixed $data */
        $data = json_decode($text, true, 16);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf(t('browser.browser_client.brauzer_otvetil_neponyatno_http'), $response->getStatus()));
        }
        if ($response->getStatus() !== 200) {
            throw new BrowserRefused($response->getStatus(), isset($data['error']) && is_string($data['error']) ? $data['error'] : sprintf('HTTP %d', $response->getStatus()));
        }
        return $data;
    }

    /**
     * A file of a person for the question of a page that asks for one, as it comes.
     *
     * spec: brief/internet.md#окна-страницы-и-браузера
     *
     * @param array<string, string> $query
     * @throws RuntimeException the page does not wait for it, or the file did not come whole
     */
    public function give(array $query, ReadableStream $body, int $size, Cancellation $cancellation): void {
        try {
            $request = new Request(rtrim($this->baseUrl, '/') . '/tabs/file?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986), 'POST', StreamedContent::fromStream($body, $size, 'application/octet-stream'));
            $request->setHeader('authorization', 'Bearer ' . $this->token);
            $request->setHeader('content-type', 'application/octet-stream');
            $request->setTransferTimeout(self::DOWNLOAD_TIMEOUT);
            $request->setInactivityTimeout(150);
            $response = $this->http->request($request, $cancellation);
            $response->getBody()->buffer($cancellation);
        } catch (Throwable $e) {
            throw new RuntimeException(t('browser.browser_client.brauzer_ne_otvetil') . (new \ReflectionClass($e))->getShortName());
        }
        if ($response->getStatus() !== 200) {
            throw new BrowserRefused($response->getStatus(), sprintf('HTTP %d', $response->getStatus()));
        }
    }

    /**
     * A file a tab downloaded, for a person: its name and its bytes as they are read.
     *
     * @param array<string, string> $body
     * @return array{name: string, body: ReadableStream}
     * @throws RuntimeException it is not there
     */
    public function take(array $body, Cancellation $cancellation): array {
        $request = new Request(rtrim($this->baseUrl, '/') . '/tabs/saved', 'POST', json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setHeader('content-type', 'application/json');
        $request->setTransferTimeout(self::DOWNLOAD_TIMEOUT);
        $request->setInactivityTimeout(150);
        $request->setBodySizeLimit(PHP_INT_MAX);
        try {
            $response = $this->http->request($request, $cancellation);
        } catch (Throwable $e) {
            throw new RuntimeException(t('browser.browser_client.brauzer_ne_otvetil') . (new \ReflectionClass($e))->getShortName());
        }
        if ($response->getStatus() !== 200) {
            throw new BrowserRefused($response->getStatus(), sprintf('HTTP %d', $response->getStatus()));
        }
        return ['name' => rawurldecode($response->getHeader('x-file-name') ?? ''), 'body' => $response->getBody()];
    }

    /** a file of any size streams through; an hour is enough for gigabytes inside the host */
    private const DOWNLOAD_TIMEOUT = 3600;

    /**
     * A file the page downloaded, written into $localFile as it comes: the last one of the profile, or the one at an
     * address fetched with the page's sign-in. The service sends the file itself, its name in a header; an error comes
     * as JSON. No limit of size: the messenger the file goes to has its own.
     *
     * spec: brief/internet.md#скачивание-из-браузера
     *
     * @param array<string, mixed> $body
     * @return array{name: string, mime: string, size: int}
     * @throws RuntimeException with a message for the model
     */
    public function downloadTo(array $body, string $localFile, Cancellation $cancellation): array {
        $request = new Request(rtrim($this->baseUrl, '/') . '/download', 'POST', json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setHeader('content-type', 'application/json');
        $request->setTransferTimeout(self::DOWNLOAD_TIMEOUT);
        $request->setInactivityTimeout(115);
        $request->setBodySizeLimit(PHP_INT_MAX);
        try {
            $response = $this->http->request($request, $cancellation);
            $mime = strtolower(trim(explode(';', $response->getHeader('content-type') ?? '')[0]));
            if ($response->getStatus() !== 200 || $mime === 'application/json') {
                /** @var mixed $data */
                $data = json_decode($response->getBody()->buffer($cancellation), true, 4);
                $error = is_array($data) && isset($data['error']) && is_string($data['error']) ? (string) $data['error'] : '';
                throw new RuntimeException($error !== '' ? $error : sprintf('HTTP %d', $response->getStatus()));
            }
            $out = \Amp\File\openFile($localFile, 'w');
            try {
                \Amp\ByteStream\pipe($response->getBody(), $out, $cancellation);
            } finally {
                $out->close();
            }
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException(t('browser.browser_client.brauzer_ne_otvetil') . (new \ReflectionClass($e))->getShortName());
        }
        $size = filesize($localFile);
        return ['name' => rawurldecode($response->getHeader('x-file-name') ?? ''), 'mime' => $mime === '' ? 'application/octet-stream' : $mime, 'size' => $size === false ? 0 : $size];
    }
}
