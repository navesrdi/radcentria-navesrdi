<?php

namespace App\Domain\Agent;

use Illuminate\Support\Facades\Http;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 transport for the official Anthropic SDK that goes through Laravel's HTTP client.
 * Lets tests use Http::fake() and enforces a timeout below the host's PHP limit.
 */
class LaravelHttpTransport implements ClientInterface
{
    public function __construct(private readonly float $timeoutSeconds) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        $body = (string) $request->getBody();

        $pending = Http::withHeaders($headers)
            ->timeout((int) ceil($this->timeoutSeconds))
            ->connectTimeout(5);
        if ($body !== '') {
            $pending = $pending->withBody($body, $request->getHeaderLine('Content-Type') ?: 'application/json');
        }

        return $pending->send($request->getMethod(), (string) $request->getUri())->toPsrResponse();
    }
}
