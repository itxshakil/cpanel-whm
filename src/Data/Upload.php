<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Data;

use InvalidArgumentException;
use Itxshakil\CpanelWhm\Support\DumpCasters;
use LogicException;
use SensitiveParameter;

/**
 * A file to send to a function that takes one:
 *
 *     Whm::asUser('acme')->files()->upload(Upload::fromPath('/tmp/site.zip'), 'public_html');
 *
 * The contents are read only when the request is sent, and never show up in
 * dumps, events or logs.
 */
final readonly class Upload
{
    private function __construct(
        private string $name,
        private ?string $path,
        #[SensitiveParameter]
        private ?string $contents,
    ) {
        DumpCasters::register();
    }

    /**
     * @param  string|null  $name  the file name on the server; the local one when null
     *
     * @throws InvalidArgumentException when the file can't be read, or the name isn't a plain file name
     */
    public static function fromPath(string $path, ?string $name = null): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("The file [{$path}] can't be read.");
        }

        return new self(self::checkedName($name ?? basename($path)), $path, null);
    }

    /**
     * @throws InvalidArgumentException when the name isn't a plain file name
     */
    public static function fromContents(#[SensitiveParameter] string $contents, string $name): self
    {
        return new self(self::checkedName($name), null, $contents);
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return resource|string
     *
     * @throws InvalidArgumentException when the file disappeared since
     *
     * @internal
     */
    public function body(): mixed
    {
        if ($this->path === null) {
            return $this->contents ?? '';
        }

        $stream = is_file($this->path) ? fopen($this->path, 'rb') : false;

        if ($stream === false) {
            throw new InvalidArgumentException("The file [{$this->path}] can't be read any more.");
        }

        return $stream;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['name' => $this->name];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws LogicException
     */
    public function __serialize(): array
    {
        throw new LogicException("The upload [{$this->name}] can't be serialized. Pass the file's path to the job and create the upload there.");
    }

    private static function checkedName(string $name): string
    {
        if (in_array(trim($name), ['', '.', '..'], true) || preg_match('#[/\\\\\x00-\x1f]#', $name) === 1) {
            throw new InvalidArgumentException('An upload needs a plain file name, without a folder.');
        }

        return $name;
    }
}
