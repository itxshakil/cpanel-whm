<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Modules;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Itxshakil\CpanelWhm\Data\FileEntry;
use Itxshakil\CpanelWhm\Data\UapiResult;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Data\Value;
use Itxshakil\CpanelWhm\Exceptions\UapiCallFailed;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use SensitiveParameter;

/**
 * The files of one account: Whm::asUser('acme')->files()->list('public_html').
 *
 * Paths are relative to the account's home directory unless they start with "/".
 * They are sent as given: never build one from a visitor's input without
 * checking it for "..".
 *
 * upload(), extract() and trash() sign in to cPanel, because WHM can't pass
 * them on. Keep the returned object to do several with one login.
 */
class UserFiles extends UserModule
{
    /**
     * An upload can take far longer than an API call.
     */
    public const int UPLOAD_TIMEOUT = 300;

    private ?CpanelUser $session = null;

    private ?string $home = null;

    /**
     * What a folder holds. A folder that doesn't exist throws UapiCallFailed.
     *
     * @return Collection<int, FileEntry>
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function list(string $directory = '', bool $hidden = false): Collection
    {
        return collect(self::rows($this->user->api()->fileman()->listFiles(dir: $directory, includePermissions: true, showHidden: $hidden)->data))
            ->map(FileEntry::fromArray(...))
            ->values();
    }

    /**
     * A text file's contents, as UTF-8. cPanel converts other encodings.
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function read(string $path): string
    {
        [$directory, $file] = self::split($path);
        $content = $this->user->api()->fileman()->getFileContent(dir: $directory, file: $file, toCharset: 'UTF-8', updateHtmlDocumentEncoding: false)->get('content');

        return is_scalar($content) ? (string) $content : '';
    }

    /**
     * Create or replace a text file. Use upload() for anything binary.
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function write(string $path, #[SensitiveParameter] string $contents): UapiResult
    {
        [$directory, $file] = self::split($path);

        // fallback: 0 makes a charset problem an error instead of saving changed text.
        return $this->user->api()->fileman()->saveFileContent(file: $file, content: $contents, dir: $directory, fallback: false, fromCharset: 'UTF-8', toCharset: 'UTF-8');
    }

    /**
     * Upload a file. cPanel scans it for viruses and checks the disk quota; the
     * reason is in the exception when it refuses.
     *
     * @param  Upload|string  $file  an Upload, or the path of a local file
     * @param  bool  $overwrite  replace a file with the same name; without it cPanel refuses
     * @param  string|null  $permissions  octal, e.g. "0644" (cPanel's default)
     *
     * @throws InvalidArgumentException when the local file can't be read
     * @throws UapiCallFailed when cPanel refuses the file
     * @throws WhmException
     */
    public function upload(Upload|string $file, string $directory = '', bool $overwrite = false, ?string $permissions = null, ?int $timeout = null): UapiResult
    {
        $file = is_string($file) ? Upload::fromPath($file) : $file;

        $result = $this->session()->uapi('Fileman', 'upload_files', [
            'dir' => $directory === '' ? null : $directory,
            'overwrite' => $overwrite,
            'permissions' => $permissions,
            'file-0' => $file,
        ], $timeout ?? self::UPLOAD_TIMEOUT);

        // cPanel answers "success" for the request even when it refused the file.
        $upload = self::rows($result->get('uploads'))[0] ?? [];

        if (! Value::bool($upload['status'] ?? false)) {
            $reason = Value::string($upload['reason'] ?? null) ?? 'cPanel did not say whether the file was saved.';

            throw new UapiCallFailed('Fileman', 'upload_files', new UapiResult(false, $result->data, [$reason], $result->warnings, $result->messages, $result->metadata));
        }

        return $result;
    }

    /**
     * Unpack an archive that is already on the server (zip, tar, tar.gz, tar.bz2).
     *
     * @param  string  $directory  where to unpack it; the home directory when empty
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function extract(string $archive, string $directory = '', ?int $timeout = null): void
    {
        $this->operate('extract', [$archive], $directory, $timeout ?? self::UPLOAD_TIMEOUT);
    }

    /**
     * Move files or folders to the account's trash, where the customer can still
     * get them back.
     *
     * @throws UapiCallFailed when any of them could not be moved; the others were
     * @throws WhmException
     */
    public function trash(string ...$paths): void
    {
        foreach (array_chunk(array_values($paths), 50) as $chunk) {
            $this->operate('trash', $chunk);
        }
    }

    /**
     * Delete a file for good. Use trash() to keep a way back.
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function delete(string $path): UapiResult
    {
        self::split($path);

        return $this->user->api()->fileman()->deleteFile(path: $path);
    }

    /**
     * Empty the account's trash.
     *
     * @param  int|null  $olderThanDays  keep what was trashed more recently
     *
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function emptyTrash(?int $olderThanDays = null): UapiResult
    {
        return $this->user->api()->fileman()->emptyTrash(olderThan: $olderThanDays);
    }

    /**
     * UAPI can't unpack, so this is the API 2 call File Manager itself makes.
     *
     * @param  list<string>  $paths
     *
     * @throws InvalidArgumentException
     * @throws UapiCallFailed
     * @throws WhmException
     */
    private function operate(string $operation, array $paths, ?string $target = null, ?int $timeout = null): void
    {
        foreach ($paths as $path) {
            self::split($path);

            // The list is comma-separated, with no way to escape one.
            if (str_contains($path, ',')) {
                throw new InvalidArgumentException("cPanel can't {$operation} a path with a comma in it: [{$path}].");
            }
        }

        $params = ['op' => $operation, 'sourcefiles' => implode(',', array_map($this->absolute(...), $paths)), 'doubledecode' => 0];

        if ($target !== null) {
            $params['destfiles'] = $this->absolute($target);
        }

        $rows = $this->session()->api2('Fileman', 'fileop', $params, $timeout);
        $errors = [];

        foreach ($rows as $row) {
            if (! Value::bool($row['result'] ?? false)) {
                $errors[] = Value::string($row['err'] ?? $row['output'] ?? null) ?? "cPanel could not {$operation} ".(Value::string($row['src'] ?? null) ?? 'a file').'.';
            }
        }

        if ($rows === []) {
            $errors[] = "cPanel did not say whether it could {$operation} the files.";
        }

        if ($errors !== []) {
            throw new UapiCallFailed('Fileman', 'fileop', new UapiResult(false, $rows, $errors));
        }
    }

    /**
     * A relative target would land next to the archive, so full paths are sent.
     * The home directory is asked for: it isn't always under /home.
     */
    private function absolute(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }

        if ($this->home === null) {
            $home = Value::string($this->user->uapi('Variables', 'get_user_information', ['name' => 'home'])->get('home'));

            if ($home === null) {
                throw new UapiCallFailed('Variables', 'get_user_information', new UapiResult(false, null, ["cPanel did not return the account's home directory."]));
            }

            $this->home = rtrim($home, '/');
        }

        return rtrim("{$this->home}/{$path}", '/');
    }

    private function session(): CpanelUser
    {
        return $this->session ??= $this->user->session();
    }

    /**
     * @return array{0: string, 1: string} folder, file name
     *
     * @throws InvalidArgumentException when the path names no file
     */
    private static function split(string $path): array
    {
        $trimmed = rtrim($path, '/');
        $slash = strrpos($trimmed, '/');
        $file = $slash === false ? $trimmed : substr($trimmed, $slash + 1);

        // Guards delete() and trash() too: an empty or "." path is the whole home directory.
        if (in_array($file, ['', '.', '..'], true)) {
            throw new InvalidArgumentException("The path [{$path}] doesn't name a file or folder.");
        }

        return [match ($slash) {
            false => '',
            0 => '/',
            default => substr($trimmed, 0, $slash),
        }, $file];
    }
}
