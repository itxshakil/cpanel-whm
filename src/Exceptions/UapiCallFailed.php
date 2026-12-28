<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Data\Value;
use Itxshakil\CpanelWhm\Enums\UapiFailure;
use Itxshakil\CpanelWhm\Support\Redactor;
use Itxshakil\CpanelWhm\WhmResponse;
use SensitiveParameter;

/**
 * The uapi_cpanel bridge worked, but the UAPI function itself failed (status 0).
 */
final class UapiCallFailed extends WhmException
{
    public function __construct(
        private readonly string $module,
        private readonly string $function,
        private readonly UapiResult $result,
    ) {
        $errors = $result->errors !== [] ? implode(' ', $result->errors) : 'no error message';

        // cPanel can repeat what it was given, such as a repository address with a token.
        parent::__construct("UAPI {$module}::{$function} failed: ".Redactor::redactString($errors));
    }

    /**
     * uapi_cpanel and cpanel run a cPanel function inside a WHM call. WHM
     * reports success when it ran the function, even if the function itself
     * failed, so the inner status is read here. Null when it succeeded or the
     * call is not one of those two.
     *
     * @param  array<string, mixed>  $params  the parameters the WHM function was called with
     */
    public static function fromInnerCall(string $whmFunction, #[SensitiveParameter] array $params, WhmResponse $response): ?self
    {
        $keys = match ($whmFunction) {
            'uapi_cpanel' => ['cpanel.module', 'cpanel.function', ['uapi']],
            // UAPI answers under result, cPanel API 2 under cpanelresult (event.result).
            'cpanel' => ['cpanel_jsonapi_module', 'cpanel_jsonapi_func', ['uapi', 'result', 'cpanelresult']],
            default => null,
        };

        if ($keys === null) {
            return null;
        }

        [$moduleKey, $functionKey, $candidates] = $keys;

        foreach ($candidates as $path) {
            $inner = $response->get($path);

            if (! is_array($inner)) {
                continue;
            }

            $status = $inner['status'] ?? data_get($inner, 'event.result');

            // An API 2 function that never ran has an error and no status.
            if ($status === null && $path === 'cpanelresult' && Value::string($inner['error'] ?? null) !== null) {
                $status = 0;
            }

            if ($status === null || Value::bool($status)) {
                continue;
            }

            $result = UapiResult::fromArray($inner);

            if ($result->errors === [] && is_string($inner['error'] ?? null) && $inner['error'] !== '') {
                $result = new UapiResult(false, $result->data, [$inner['error']], $result->warnings, $result->messages, $result->metadata);
            }

            return new self(
                Value::string($params[$moduleKey] ?? null) ?? '',
                Value::string($params[$functionKey] ?? null) ?? '',
                $result,
            );
        }

        return null;
    }

    /**
     * cPanel writes these errors for the account's own user, so they are shown.
     */
    public function publicMessage(): string
    {
        return $this->result->errors !== []
            ? Redactor::redactString(implode(' ', $this->result->errors))
            : parent::publicMessage();
    }

    public function module(): string
    {
        return $this->module;
    }

    public function function(): string
    {
        return $this->function;
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->result->errors;
    }

    /**
     * What kind of refusal this was, read from cPanel's English wording; Unknown
     * when it isn't recognised.
     */
    public function failure(): UapiFailure
    {
        return UapiFailure::fromMessage(implode(' ', $this->result->errors));
    }

    public function result(): UapiResult
    {
        return $this->result;
    }

    public function redacted(): static
    {
        return new self($this->module, $this->function, $this->result->redacted());
    }
}
