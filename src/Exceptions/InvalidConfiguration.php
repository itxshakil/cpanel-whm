<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Exceptions;

final class InvalidConfiguration extends WhmException
{
    private ?string $hintText = null;

    public static function unknownConnection(string $name): self
    {
        $exception = new self("WHM connection [{$name}] is not configured.");
        $exception->hintText = "Add it under 'connections' in config/cpanel-whm.php.";

        return $exception;
    }

    public static function missing(string $connection, string $key, string $env): self
    {
        $exception = new self("WHM connection [{$connection}] has no {$key}.");
        $exception->hintText = "Set the connection's '{$key}' ({$env} in .env), or in Laravel run php artisan whm:install.";

        return $exception;
    }

    public static function invalidHost(string $connection, string $host): self
    {
        $exception = new self("WHM connection [{$connection}] has an invalid host [{$host}].");
        $exception->hintText = 'Use a hostname such as server.example.com or a URL such as https://server.example.com:2087.';

        return $exception;
    }

    public static function cpanelPort(string $connection, int $port): self
    {
        $exception = new self("WHM connection [{$connection}] uses port {$port}, which serves cPanel or Webmail, not WHM API 1.");
        $exception->hintText = 'Use port 2087 (or 2086 without TLS).';

        return $exception;
    }

    /**
     * @internal
     */
    public static function whmPort(string $connection, int $port): self
    {
        $exception = new self("cPanel connection [{$connection}] uses port {$port}, which serves WHM.");
        $exception->hintText = 'Use port 2083 (or 2082 without TLS), or remove \'api\' => \'cpanel\' if the token is a WHM token.';

        return $exception;
    }

    /**
     * @internal
     */
    public static function invalidApi(string $connection): self
    {
        $exception = new self("Connection [{$connection}] has an unknown 'api'.");
        $exception->hintText = "Use 'whm' for a WHM token or 'cpanel' for the token of one cPanel account.";

        return $exception;
    }

    /**
     * A WHM function on a connection that only holds one cPanel account's token.
     *
     * @internal
     */
    public static function needsWhm(string $connection, string $function): self
    {
        $exception = new self("Connection [{$connection}] holds a cPanel account's token, so it can't call the WHM function [{$function}].");
        $exception->hintText = 'Use a WHM connection for server functions, and Whm::cpanel() for this account.';

        return $exception;
    }

    /**
     * @internal
     */
    public static function notCpanel(string $connection): self
    {
        $exception = new self("Connection [{$connection}] is a WHM connection, not one cPanel account.");
        $exception->hintText = "Set 'api' => 'cpanel' on it, or use Whm::connection('{$connection}')->asUser(\$user).";

        return $exception;
    }

    public static function invalidTimezone(string $connection, string $timezone): self
    {
        $exception = new self("WHM connection [{$connection}] has an unknown timezone [{$timezone}].");
        $exception->hintText = "Use the server's timezone identifier, such as America/Toronto or UTC. On the server, timedatectl show -p Timezone --value prints it.";

        return $exception;
    }

    public static function invalidTls(string $connection, string $problem, string $hint): self
    {
        $exception = new self("WHM connection [{$connection}] {$problem}");
        $exception->hintText = $hint;

        return $exception;
    }

    public function hint(): ?string
    {
        return $this->hintText;
    }
}
