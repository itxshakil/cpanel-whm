<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Enums;

/**
 * What a connection's token belongs to: a WHM user, or one cPanel account.
 */
enum ApiKind: string
{
    case Whm = 'whm';
    case Cpanel = 'cpanel';
}
