<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Enums;

use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Support\FunctionCatalog;
use Itxshakil\CpanelWhm\Support\Redactor;
use Itxshakil\CpanelWhm\WhmRequest;

enum HttpMethod: string
{
    case Get = 'GET';
    case Post = 'POST';

    /**
     * The method a call is sent with. Secrets always go as POST, so they never
     * end up in a URL, a server access log or a proxy log. Otherwise the
     * requested method wins, then the one cPanel documents for the function.
     * Functions cPanel does not document (plugins, for example) are sent as POST.
     *
     * @param  array<string, mixed>  $params
     */
    public static function for(string $function, array $params = [], ?self $requested = null): self
    {
        $hasFile = array_filter($params, static fn (mixed $value): bool => $value instanceof Upload) !== [];

        // A batch holds whole commands, Fileman a file's text, and an address a login.
        if ($hasFile || $function === 'batch' || Redactor::containsSensitive($params)
            || (new WhmRequest('', $function, $params))->carriesFile()
            || array_filter($params, static fn (mixed $value): bool => is_string($value) && Redactor::redactString($value) !== $value) !== []) {
            return self::Post;
        }

        if ($requested instanceof self) {
            return $requested;
        }

        $documented = FunctionCatalog::whm($function)['httpMethod'] ?? null;

        return $documented === null ? self::Post : self::from($documented);
    }
}
