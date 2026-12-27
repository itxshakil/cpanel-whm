<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

use SensitiveParameter;

/**
 * The result of creating an FTP account with Whm::asUser($user)->ftp()->create().
 */
final readonly class CreatedFtpAccount
{
    /**
     * @param  string  $login  the full login, e.g. deploy@example.com
     * @param  string  $password  the one given, or the strong one generated when none was
     */
    public function __construct(
        public string $login,
        #[SensitiveParameter]
        public string $password,
        public UapiResult $result,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['login' => $this->login, 'password' => '[REDACTED]', 'result' => $this->result];
    }
}
