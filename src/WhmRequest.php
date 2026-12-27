<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm;

use Itxshakil\CpanelWhm\Enums\HttpMethod;
use Itxshakil\CpanelWhm\Support\Redactor;

/**
 * One WHM API 1 call, before it is sent.
 */
final readonly class WhmRequest
{
    /**
     * @param  array<string, mixed>  $params
     * @param  bool  $json  the parameters are sent as a JSON body, nested values included
     */
    public function __construct(
        public string $connection,
        public string $function,
        public array $params = [],
        public HttpMethod $method = HttpMethod::Get,
        public ?int $timeout = null,
        public bool $json = false,
    ) {}

    /**
     * @return array<array-key, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'connection' => $this->connection,
            'function' => $this->function,
            'params' => $this->redactedParams(),
            'method' => $this->method->value,
            'timeout' => $this->timeout,
            'json' => $this->json,
        ];
    }

    /**
     * A copy with secrets masked, for events and anything else outside the client.
     */
    public function redacted(): self
    {
        return new self($this->connection, $this->function, $this->redactedParams(), $this->method, $this->timeout, $this->json);
    }

    /**
     * The parameters with passwords, tokens and session ids masked. Use this for
     * anything that is logged or displayed.
     *
     * @return array<string, mixed>
     */
    public function redactedParams(): array
    {
        return $this->carriesFile() ? Redactor::redactFile($this->params) : Redactor::redact($this->params);
    }

    /**
     * Whether the call reads or writes a file's text.
     *
     * @internal
     */
    public function carriesFile(): bool
    {
        if ($this->function === 'batch') {
            // Each command is one string: "uapi_cpanel?cpanel.module=Fileman&...".
            return array_filter($this->params, static fn (mixed $command): bool => is_string($command)
                && preg_match('/[?&]cpanel(?:\.|_jsonapi_)module=Fileman(?:&|$)/', $command) === 1) !== [];
        }

        return in_array('Fileman', [$this->params['cpanel.module'] ?? null, $this->params['cpanel_jsonapi_module'] ?? null], true);
    }

    /**
     * This call's answer with secrets masked, a file's text included.
     *
     * @internal
     */
    public function redactedResponse(WhmResponse $response): WhmResponse
    {
        return $this->carriesFile() ? $response->redactedFile() : $response->redacted();
    }
}
