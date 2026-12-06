<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request as ClientRequest;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use OpenCCK\App\Api\WebAppProxy;
use Psr\Log\LoggerInterface;

/**
 * GET of the web app's files: asks the web service (a fixed address, no redirects followed, a time and size cap) and
 * answers through WebAppProxy. When the service does not answer, `/` falls back to what it answered before — the name
 * and version of the agent — and the other paths are not found.
 *
 * spec: brief/connections.md#веб-приложение
 */
final class WebAppHandler implements RequestHandler {
    private const TIMEOUT = 10.0;
    private const MAX_BODY = 20_000_000;

    private readonly WebAppProxy $proxy;

    public function __construct(
        string $appUrl,
        private readonly string $webUrl,
        private readonly RequestHandler $fallback,
        private readonly LoggerInterface $logger,
        ?HttpClient $http = null,
    ) {
        $client = $http ?? (new HttpClientBuilder())->followRedirects(0)->retry(0)->build();
        $base = rtrim($this->webUrl, '/');
        $this->proxy = new WebAppProxy($appUrl, function (string $path, array $headers) use ($client, $base): ?array {
            try {
                $request = new ClientRequest($base . $path, 'GET');
                $request->setTransferTimeout(self::TIMEOUT);
                $request->setInactivityTimeout(self::TIMEOUT);
                $request->setBodySizeLimit(self::MAX_BODY);
                foreach ($headers as $name => $value) {
                    if ($name !== '') {
                        $request->setHeader($name, $value);
                    }
                }
                $response = $client->request($request);
                $out = [];
                foreach ($response->getHeaders() as $name => $values) {
                    if (isset($values[0])) {
                        $out[strtolower($name)] = $values[0];
                    }
                }
                return [$response->getStatus(), $out, $response->getBody()->buffer()];
            } catch (\Throwable $e) {
                $this->logger->debug('Web service did not answer', ['error' => $e::class]);
                return null;
            }
        });
    }

    public function handleRequest(Request $request): Response {
        $path = $request->getUri()->getPath();
        $headers = [];
        foreach (['if-none-match', 'if-modified-since'] as $name) {
            $value = $request->getHeader($name);
            if ($value !== null) {
                $headers[$name] = $value;
            }
        }
        $answer = $this->proxy->get($path, $headers);
        if ($answer === null) {
            return $path === '/' ? $this->fallback->handleRequest($request) : new Response(404, ['content-type' => 'text/plain; charset=utf-8'], 'not found');
        }
        [$status, $headers, $body] = $answer;
        $out = [];
        foreach ($headers as $name => $value) {
            // the length is the transport's own once the body is buffered
            if ($name !== '' && $name !== 'content-length') {
                $out[$name] = $value;
            }
        }
        return new Response($status, $out, $status === 304 ? '' : $body);
    }
}
