<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

/**
 * WHM rejected the API token (HTTP 401 or 403).
 */
final class WhmAuthenticationFailed extends WhmHttpError
{
    public function hint(): string
    {
        // A cPanel login answers uapi_cpanel and cpanel itself; WHM's own refusal of them reads the same.
        if (in_array($this->function(), ['uapi_cpanel', 'cpanel'], true)) {
            return 'The login was rejected: the token may be mistyped, expired or revoked, or belong to another user. Check the connection\'s user and token. A cPanel account makes its own under Security > Manage API Tokens, a WHM user under Development > Manage API Tokens.';
        }

        return 'The token was rejected: it may be mistyped, expired or revoked, or belong to another user. Create one in WHM > Development > Manage API Tokens and update WHM_TOKEN and WHM_USER.';
    }
}
