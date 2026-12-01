<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests\Support;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;

/**
 * The host's outbound port in front of the {@see MockController}: like the host, only https under the allowlist, and the
 * credential stays a `{credential}` placeholder (the host puts the secret in; the adapter never sees it). Every call is
 * kept; a test may make the next writes fail without an answer ({@see $writeFailures}).
 */
final class MockOutboundHttp implements OutboundHttp
{
    /** @var list<array{function:string,instance:string,method:string,url:string,headers:array<string,string>,body:string}> */
    public array $calls = [];

    /** @var list<Outcome> */
    public array $writeFailures = [];

    public function __construct(private readonly MockController $controller, private readonly string $allowed = 'https://unifi.example.test/proxy/network/')
    {
    }

    public function send(string $function, string $instance, string $method, string $url, array $headers = [], string $body = ''): ResponseInterface
    {
        if (!str_starts_with($url, $this->allowed) || str_contains(substr($url, strlen($this->allowed)), '..')) {
            throw new OutboundFailure(Outcome::permanent('refused: not an https address of its allowlist'));
        }
        $this->calls[] = ['function' => $function, 'instance' => $instance, 'method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $failure = $method === 'GET' ? null : array_shift($this->writeFailures);
        if ($failure !== null) {
            throw new OutboundFailure($failure);
        }
        [$status, $answer] = ($this->controller)($method, $url, $method === 'GET' ? null : $body);
        return new Response($status, ['Content-Type' => 'application/json'], $answer);
    }
}
