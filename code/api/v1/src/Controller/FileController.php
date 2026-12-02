<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Controller;

use RuntimeException;
use GreenTds\ManagementApi\Context;
use GreenTds\ManagementApi\Http\ApiException;
use GreenTds\ManagementApi\Http\JsonResponse;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Support\Input;
use GreenTds\ManagementApi\Support\SafePath;
use GreenTds\ManagementApi\Support\ZipInstaller;

/**
 * Landing and safe page folders: listing, upload, and file-level editing.
 */
final class FileController
{
    /** URL segment => cache subdirectory used by the tracker. */
    private const TYPES = ['landings' => 'landings', 'whites' => 'whites'];
    private const FOLDER_PATTERN = '/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,63}$/';
    private const MAX_TREE_ENTRIES = 20000;

    public function __construct(private readonly Context $context)
    {
    }

    /** @param array<string, string> $params */
    public function folders(Request $request, array $params): JsonResponse
    {
        $root = $this->typeRoot($params['type'], false);
        $folders = [];
        if ($root !== null) {
            foreach (scandir($root) ?: [] as $entry) {
                if ($entry[0] !== '.' && is_dir($root . DIRECTORY_SEPARATOR . $entry) && !is_link($root . DIRECTORY_SEPARATOR . $entry)) {
                    $folders[] = $entry;
                }
            }
        }
        sort($folders, SORT_NATURAL | SORT_FLAG_CASE);
        return JsonResponse::ok($folders);
    }

    /**
     * Installs a ZIP archive as a new folder. Expects multipart/form-data with
     * the fields "folder" and "archive".
     *
     * @param array<string, string> $params
     */
    public function upload(Request $request, array $params): JsonResponse
    {
        $root = $this->typeRoot($params['type'], true);
        $limits = (array)$this->context->config->get('upload');

        if ($request->post() === [] && $request->file('archive') === null && (int)$request->header('content-length') > 0) {
            throw ApiException::payloadTooLarge('Upload exceeds the server limit (post_max_size = ' . ini_get('post_max_size') . ').');
        }
        $folder = self::folderName((string)Input::string($request->post(), 'folder', 64, true));
        $target = $root . DIRECTORY_SEPARATOR . $folder;
        if (file_exists($target) || is_link($target)) {
            throw ApiException::conflict("Folder '{$folder}' already exists.");
        }

        $file = $request->file('archive');
        if ($file === null) {
            throw Input::invalid('archive', 'is required (multipart file field)');
        }
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw ApiException::payloadTooLarge('Archive exceeds the server limit (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').');
        }
        $temporary = (string)($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($temporary)) {
            throw ApiException::badRequest('Archive upload failed.', 'upload_failed');
        }
        if ((int)filesize($temporary) > (int)$limits['maxArchiveBytes']) {
            throw ApiException::payloadTooLarge("Archive exceeds {$limits['maxArchiveBytes']} bytes.");
        }

        $installed = (new ZipInstaller((int)$limits['maxExtractedBytes'], (int)$limits['maxEntries']))
            ->install($temporary, $target);

        return JsonResponse::created(
            ['folder' => $folder, 'files' => $installed['files'], 'bytes' => $installed['bytes']],
            ['Location' => Request::ROUTE_MARKER . "/files/{$params['type']}/{$folder}"]
        );
    }

    /** @param array<string, string> $params */
    public function tree(Request $request, array $params): JsonResponse
    {
        $base = $this->folderPath($params);
        $budget = self::MAX_TREE_ENTRIES;
        return JsonResponse::ok(self::scan($base, '', $budget), ['truncated' => $budget <= 0]);
    }

    /** @param array<string, string> $params */
    public function deleteFolder(Request $request, array $params): JsonResponse
    {
        $base = $this->folderPath($params);
        if (!SafePath::deleteRecursive($base)) {
            throw new RuntimeException("Could not delete folder {$params['folder']}");
        }
        return JsonResponse::noContent();
    }

    /** @param array<string, string> $params */
    public function read(Request $request, array $params): JsonResponse
    {
        [$path, $relative] = $this->filePath($request, $params);
        if (!is_file($path)) {
            throw ApiException::notFound("File '{$relative}' does not exist.");
        }
        $size = (int)filesize($path);
        $limit = $this->context->config->int('maxFileBytes');
        if ($size > $limit) {
            throw ApiException::payloadTooLarge("File is {$size} bytes; the API reads files up to {$limit} bytes.");
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Could not read {$relative}");
        }
        $isText = mb_check_encoding($content, 'UTF-8') && !str_contains($content, "\0");
        return JsonResponse::ok([
            'path' => $relative,
            'size' => $size,
            'modifiedAt' => (int)filemtime($path),
            'encoding' => $isText ? 'utf-8' : 'base64',
            'content' => $isText ? $content : base64_encode($content),
        ]);
    }

    /**
     * Creates or replaces one file. Body: {"content": "...", "encoding": "utf-8"|"base64"}.
     *
     * @param array<string, string> $params
     */
    public function write(Request $request, array $params): JsonResponse
    {
        [$path, $relative] = $this->filePath($request, $params);
        $body = $request->json();
        Input::rejectUnknown($body, ['content', 'encoding']);
        if (!is_string($body['content'] ?? null)) {
            throw Input::invalid('content', 'must be a string');
        }
        $content = $body['content'];
        if (Input::enum($body, 'encoding', ['utf-8', 'base64'], 'utf-8') === 'base64') {
            $content = base64_decode($content, true);
            if ($content === false) {
                throw Input::invalid('content', 'is not valid base64');
            }
        }
        $limit = $this->context->config->int('maxFileBytes');
        if (strlen($content) > $limit) {
            throw ApiException::payloadTooLarge("File content exceeds {$limit} bytes.");
        }
        if (is_dir($path)) {
            throw ApiException::conflict("'{$relative}' is a directory.");
        }

        $existed = is_file($path);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create directory for {$relative}");
        }
        // Write next to the target and rename, so a reader never sees a half-written file.
        $temporary = $directory . DIRECTORY_SEPARATOR . 'gtds-api-' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, $content, LOCK_EX) !== strlen($content) || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException("Could not write {$relative}");
        }
        @chmod($path, 0644);

        $payload = ['path' => $relative, 'size' => strlen($content)];
        return $existed ? JsonResponse::ok($payload) : JsonResponse::created($payload);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): JsonResponse
    {
        [$path, $relative] = $this->filePath($request, $params);
        if (!file_exists($path)) {
            throw ApiException::notFound("'{$relative}' does not exist.");
        }
        if (!SafePath::deleteRecursive($path)) {
            throw new RuntimeException("Could not delete {$relative}");
        }
        return JsonResponse::noContent();
    }

    /**
     * Renames or moves a file or directory inside the folder. Body: {"from": "...", "to": "..."}.
     *
     * @param array<string, string> $params
     */
    public function move(Request $request, array $params): JsonResponse
    {
        $base = $this->folderPath($params);
        $body = $request->json();
        Input::rejectUnknown($body, ['from', 'to']);
        $from = (string)Input::string($body, 'from', 1024, true);
        $to = (string)Input::string($body, 'to', 1024, true);
        $source = SafePath::resolve($base, SafePath::segments($from, 'from'));
        $destination = SafePath::resolve($base, SafePath::segments($to, 'to'));

        if (!file_exists($source)) {
            throw ApiException::notFound("'{$from}' does not exist.");
        }
        if (file_exists($destination)) {
            throw ApiException::conflict("'{$to}' already exists.");
        }
        if (SafePath::isInside($destination, $source)) {
            throw ApiException::validation('A directory cannot be moved into itself.');
        }
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create directory for {$to}");
        }
        if (!rename($source, $destination)) {
            throw new RuntimeException("Could not move {$from} to {$to}");
        }
        return JsonResponse::ok(['from' => $from, 'to' => $to]);
    }

    /** @param array<string, string> $params */
    public function createDirectory(Request $request, array $params): JsonResponse
    {
        $base = $this->folderPath($params);
        $body = $request->json();
        Input::rejectUnknown($body, ['path']);
        $relative = (string)Input::string($body, 'path', 1024, true);
        $path = SafePath::resolve($base, SafePath::segments($relative));
        if (file_exists($path)) {
            throw ApiException::conflict("'{$relative}' already exists.");
        }
        if (!mkdir($path, 0755, true) && !is_dir($path)) {
            throw new RuntimeException("Could not create directory {$relative}");
        }
        return JsonResponse::created(['path' => $relative]);
    }

    /** @return ?string absolute path of the directory holding all folders of this type */
    private function typeRoot(string $type, bool $create): ?string
    {
        if (!isset(self::TYPES[$type])) {
            throw ApiException::notFound("Unknown file area '{$type}'. Use 'landings' or 'whites'.");
        }
        $path = $this->context->trackerRoot . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, get_cache_path(self::TYPES[$type]));
        if (!is_dir($path)) {
            if (!$create) {
                return null;
            }
            if (!mkdir($path, 0755, true) && !is_dir($path)) {
                throw new RuntimeException("Could not create the {$type} directory");
            }
        }
        $real = realpath($path);
        if ($real === false) {
            throw new RuntimeException("Could not resolve the {$type} directory");
        }
        return $real;
    }

    /** @param array<string, string> $params */
    private function folderPath(array $params): string
    {
        $root = $this->typeRoot($params['type'], false);
        $folder = self::folderName($params['folder']);
        $path = $root === null ? null : $root . DIRECTORY_SEPARATOR . $folder;
        if ($path === null || !is_dir($path) || is_link($path)) {
            throw ApiException::notFound("Folder '{$folder}' does not exist.");
        }
        return $path;
    }

    /**
     * @param array<string, string> $params
     * @return array{0: string, 1: string} absolute path and the relative path as given
     */
    private function filePath(Request $request, array $params): array
    {
        $relative = (string)Input::string($request->query(), 'path', 1024, true);
        return [SafePath::resolve($this->folderPath($params), SafePath::segments($relative)), $relative];
    }

    private static function folderName(string $name): string
    {
        $name = trim($name);
        if (preg_match(self::FOLDER_PATTERN, $name) !== 1) {
            throw Input::invalid('folder', 'may contain letters, digits, hyphens, underscores and dots (1-64 characters, not starting with a dot)');
        }
        return $name;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function scan(string $directory, string $prefix, int &$budget): array
    {
        $entries = [];
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (--$budget < 0) {
                break;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $relative = $prefix === '' ? $name : $prefix . '/' . $name;
            if (is_link($path)) {
                continue;
            }
            $entries[] = is_dir($path)
                ? ['name' => $name, 'path' => $relative, 'type' => 'directory', 'children' => self::scan($path, $relative, $budget)]
                : ['name' => $name, 'path' => $relative, 'type' => 'file', 'size' => (int)filesize($path), 'modifiedAt' => (int)filemtime($path)];
        }
        return $entries;
    }
}
