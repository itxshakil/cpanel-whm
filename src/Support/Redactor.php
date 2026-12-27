<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Support;

use Itxshakil\CpanelWhm\Data\Upload;

/**
 * Removes secrets from request parameters and response data before they are
 * logged, printed or put into an event.
 */
final class Redactor
{
    public const string MASK = '[REDACTED]';

    /**
     * Keys whose values are always secret, compared case-insensitively.
     *
     * @var list<string>
     */
    public const array SENSITIVE_KEYS = [
        'password',
        'pass',
        'passwd',
        'newpass',
        'token',
        'api_token',
        'apitoken',
        'api_key',
        'apikey',
        'secret',
        'authorization',
        'cp_security_token',
        'session',
        'authcode',
        'auth_code',
        'private_key',
        'key',
        // A web app's variables and SSH passphrase (WebApp, PassengerApps).
        'env',
        'env_text',
        'envvars',
        'envvar_value',
        'sshkeypass',
        // Private keys as cPanel's DKIM and SSL functions return them.
        'pem',
        'privateexponent',
        'private_texts',
    ];

    /**
     * Parameter names that hold a secret anywhere in the name: password, passwd,
     * passphrase, oldpass, mysql_pass, pass_hash, client_secret, private_key,
     * api_token, accesshash, ... A bare "pass" must end the name and start a word,
     * so flags such as passive, showpass, spf_bypass or db_pass_update are left alone.
     *
     * An access hash logs in to WHM like the account's password, so it is masked
     * whether it is sent or returned (the deprecated accesshash function returns one).
     */
    private const string SENSITIVE_PATTERN = '/(?:password|passwd|passphrase)(?:_hash)?$|(?:^|_|old|new)pass(?:_hash)?$|secret|private_?key|(?:^|_)token$|key_data|auth_?code|api_?key|access_?hash/';

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @return array<TKey, mixed>
     */
    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $data[$key] = self::MASK;

                continue;
            }

            if ($value instanceof Upload) {
                // A string, so events that carry it can still be queued.
                $data[$key] = "[FILE {$value->name()}]";

                continue;
            }

            if (is_array($value)) {
                $data[$key] = self::redact($value);

                continue;
            }

            if (is_string($value)) {
                $data[$key] = self::redactString($value);
            }
        }

        return $data;
    }

    /**
     * The same, for a uapi_cpanel call to Fileman: a file's text is under "content",
     * a name other functions use for things worth seeing.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @return array<TKey, mixed>
     */
    public static function redactFile(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($key === 'content') {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = self::redactFile($value);
            } elseif (is_string($value)) {
                // Inside a batch command.
                $data[$key] = (string) preg_replace('/([?&]content=)[^&]*/', '$1'.self::MASK, $value);
            }
        }

        return self::redact($data);
    }

    /**
     * Masks cPanel security tokens (cpsess1234567890), login session ids
     * (session=user:hash), "PassWord: ..." lines in command output and secret
     * parameters inside URLs and query strings.
     */
    public static function redactString(string $value): string
    {
        $value = (string) preg_replace('/cpsess\d+/', 'cpsess'.self::MASK, $value);
        $value = (string) preg_replace('/([?&]session=)[^&\s]+/', '$1'.self::MASK, $value);

        // createacct's metadata.output.raw echoes the new account's password as
        // "| PassWord: s3cret".
        $value = (string) preg_replace('/(\bpass(?:word|wd)?[ \t]*:[ \t]*)(?!\[REDACTED\])\S+/i', '$1'.self::MASK, $value);

        // https://user:token@host, as in a private Git repository's address. Up to the
        // last "@", since a password can hold "/" and "@".
        $value = (string) preg_replace('#(https?://)[^\s\'"<>]*@#i', '$1'.self::MASK.'@', $value);

        // Query strings inside a value, such as a batch command "passwd?user=acme&password=...".
        return (string) preg_replace_callback(
            '/([?&])([^=&?\s]+)=([^&\s]*)/',
            static function (array $match): string {
                [$all, $separator, $name, $argument] = $match;

                if (self::isSensitiveKey(rawurldecode($name))) {
                    return "{$separator}{$name}=".self::MASK;
                }

                // A value can be an encoded address with a login in it.
                $decoded = rawurldecode($argument);
                $safe = $decoded === $argument ? $argument : self::redactString($decoded);

                return $safe === $decoded || $safe === $argument ? $all : "{$separator}{$name}=".rawurlencode($safe);
            },
            $value,
        );
    }

    /**
     * Whether a parameter name holds a secret. List parameters (password-1, ...)
     * count like their first entry.
     */
    public static function isSensitiveKey(string $key): bool
    {
        $lower = (string) preg_replace('/-\d+$/', '', mb_strtolower($key));

        if (in_array($lower, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        return preg_match(self::SENSITIVE_PATTERN, $lower) === 1;
    }

    /**
     * Whether any key, at any depth, holds a secret.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function containsSensitive(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                return true;
            }

            if (is_array($value) && self::containsSensitive($value)) {
                return true;
            }
        }

        return false;
    }
}
