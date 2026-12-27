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
 * upload(), extract() and trash() sign in to cPanel: WHM can't pass a file on,
 * and File Manager's own calls are made this way. Keep the returned object to do several with one login.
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
        $data = $this->user->api()->fileman()->listFiles(dir: $directory === '' ? '.' : $directory, includePermissions: true, showHidden: $hidden)->data;

        // cPanel's documentation shows two lists; real servers send one.
        if (is_array($data) && (isset($data['dirs']) || isset($data['files']))) {
            $data = [...self::rows($data['dirs'] ?? null), ...self::rows($data['files'] ?? null)];
        }

        return collect(self::rows($data))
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
        $result = $this->user->api()->fileman()->getFileContent(dir: $directory, file: $file, toCharset: 'UTF-8', updateHtmlDocumentEncoding: false);
        $content = $result->get('content');

        // Not an empty file: someone who edits and saves it would wipe the real one.
        if (! is_scalar($content)) {
            throw new UapiCallFailed('Fileman', 'get_file_content', new UapiResult(false, $result->data, ['cPanel did not return the file\'s contents.'], $result->warnings, $result->messages, $result->metadata));
        }

        return (string) $content;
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
        return $this->user->uapi('Fileman', 'save_file_content', [
            'dir' => $directory,
            'file' => $file,
            'content' => $contents,
            'fallback' => false,
            'from_charset' => 'UTF-8',
            'to_charset' => 'UTF-8',
        ]);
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
    public function extract(string $archive, string $directory = '', ?int $timeout = null): UapiResult
    {
        return $this->operate('extract', [$archive], $directory, $timeout ?? self::UPLOAD_TIMEOUT);
    }

    /**
     * Move files or folders to the account's trash, where the customer can still
     * get them back. cPanel can report success for a path that wasn't there, so
     * list the folder when you need to be sure.
     *
     * @param  string|list<string>  $paths
     *
     * @throws InvalidArgumentException when a path isn't inside the home directory, or holds ".." or a comma
     * @throws UapiCallFailed when any of them could not be moved; the others were
     * @throws WhmException
     */
    public function trash(string|array $paths, ?int $timeout = null): UapiResult
    {
        $paths = is_string($paths) ? [$paths] : $paths;

        $this->assertRemovable($paths);

        return $this->operate('trash', $paths, timeout: $timeout);
    }

    /**
     * Delete a file, or a folder with everything in it, for good (cPanel & WHM 136
     * and newer). Use trash() to keep a way back.
     *
     * @throws InvalidArgumentException when the path isn't inside the home directory, or holds ".."
     * @throws UapiCallFailed
     * @throws WhmException
     */
    public function delete(string $path): UapiResult
    {
        $this->assertRemovable([$path]);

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
    private function operate(string $operation, array $paths, ?string $target = null, ?int $timeout = null): UapiResult
    {
        foreach ($paths as $path) {
            self::split($path);

            // The list is comma-separated, with no way to escape one.
            if (str_contains($path, ',')) {
                throw new InvalidArgumentException("cPanel can't {$operation} a path with a comma in it: [{$path}].");
            }
        }

        $rows = [];
        $errors = [];

        foreach (array_chunk($paths, 50) as $chunk) {
            $answer = self::rows($this->session()->api2('Fileman', 'fileop', [
                'op' => $operation,
                'sourcefiles' => implode(',', array_map($this->absolute(...), $chunk)),
                'destfiles' => $target === null ? null : $this->absolute($target),
                'doubledecode' => 0,
            ], $timeout)->data);

            foreach ($answer as $row) {
                if (! Value::bool($row['result'] ?? false)) {
                    $errors[] = Value::string($row['err'] ?? $row['output'] ?? null) ?? "cPanel could not {$operation} ".(Value::string($row['src'] ?? null) ?? 'a file').'.';
                }
            }

            $unanswered = count($chunk) - count($answer);

            if ($unanswered > 0) {
                $errors[] = "cPanel did not say whether it could {$operation} {$unanswered} of the paths.";
            }

            $rows = [...$rows, ...$answer];
        }

        if ($errors !== []) {
            throw new UapiCallFailed('Fileman', 'fileop', new UapiResult(false, $rows, $errors));
        }

        return new UapiResult(true, $rows);
    }

    /**
     * None of the paths may reach the home directory itself or anything outside
     * it. Checked before anything is removed, for all of them.
     *
     * @param  list<string>  $paths
     *
     * @throws InvalidArgumentException
     */
    private function assertRemovable(array $paths): void
    {
        foreach ($paths as $path) {
            self::split($path);

            // A leading space would hide that the path is a full one.
            if (preg_match('/^\s|[\x00-\x1f\x7f]/', $path) === 1) {
                throw new InvalidArgumentException('A path that starts with a space, or holds a control character, is not removed.');
            }

            if (in_array('..', array_map(trim(...), explode('/', $path)), true) || str_starts_with($path, '~')) {
                throw new InvalidArgumentException("The path [{$path}] is not removed: write it without \"..\" or \"~\".");
            }

            // Slashes and dots are folded, so "/home/acme/./" is still the home directory.
            $folded = '/'.implode('/', array_filter(explode('/', $path), static fn (string $part): bool => ! in_array($part, ['', '.'], true)));

            if (str_starts_with($path, '/') && ! str_starts_with($folded, $this->home().'/')) {
                throw new InvalidArgumentException("The path [{$path}] is not removed: it isn't inside the account's home directory.");
            }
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

        return rtrim("{$this->home()}/{$path}", '/');
    }

    private function home(): string
    {
        if ($this->home === null) {
            $home = rtrim((string) Value::string($this->user->uapi('Variables', 'get_user_information', ['name' => 'home'])->get('home')), '/');

            // Never "" or "/": every full path would count as inside it.
            if (! str_starts_with($home, '/')) {
                throw new UapiCallFailed('Variables', 'get_user_information', new UapiResult(false, null, ["cPanel did not return the account's home directory."]));
            }

            $this->home = $home;
        }

        return $this->home;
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

        if (in_array(trim($file), ['', '.', '..', '~'], true)) {
            throw new InvalidArgumentException("The path [{$path}] doesn't name a file or folder.");
        }

        return [match ($slash) {
            false => '.',
            0 => '/',
            default => substr($trimmed, 0, $slash),
        }, $file];
    }
}
