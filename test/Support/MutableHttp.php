<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;

/**
 * Answers by URL from a table the test may change between requests (a key set that rotates); unknown URLs get 404.
 * Keeps every request with its headers and body.
 */
final class MutableHttp implements DelegateHttpClient {
    /** @var array<string, array{int, string}> url => [status, body] */
    public array $responses = [];
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    public function client(): HttpClient {
        return new HttpClient($this, []);
    }

    /** @return list<string> the urls asked, in order */
    public function urls(): array {
        return array_map(static fn(array $r): string => $r['url'], $this->requests);
    }

    public function request(Request $request, Cancellation $cancellation): Response {
        $url = (string) $request->getUri();
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }
        $this->requests[] = ['method' => $request->getMethod(), 'url' => $url, 'headers' => $headers, 'body' => \Amp\ByteStream\buffer($request->getBody()->getContent())];
        [$status, $body] = $this->responses[$url] ?? [404, 'not found'];
        return new Response('1.1', $status, null, ['content-type' => 'application/json'], $body, $request);
    }
}
