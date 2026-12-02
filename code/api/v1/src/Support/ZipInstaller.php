<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Support;

use RuntimeException;
use GreenTds\ManagementApi\Http\ApiException;
use ZipArchive;

/**
 * Unpacks an uploaded landing archive into a new folder.
 *
 * The archive is validated in full before anything is written, extracted into
 * a temporary sibling directory and moved into place only when complete.
 */
final class ZipInstaller
{
    private const INDEX_FILES = ['index.php', 'index.html'];
    private const UNIX_SYMLINK = 0120000;
    private const UNIX_TYPE_MASK = 0170000;

    public function __construct(
        private readonly int $maxExtractedBytes,
        private readonly int $maxEntries,
    ) {
    }

    /**
     * @return array{files: int, bytes: int}
     */
    public function install(string $archivePath, string $targetDirectory): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw ApiException::unavailable('ZIP support is not available on this server.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw ApiException::validation('The uploaded file is not a readable ZIP archive.');
        }

        try {
            $plan = $this->plan($zip);
            $staging = $targetDirectory . '.upload-' . bin2hex(random_bytes(6));
            if (!mkdir($staging, 0755)) {
                throw new RuntimeException('Could not create a staging directory for the upload');
            }
            try {
                $written = $this->extract($zip, $plan, $staging);
                if (!rename($staging, $targetDirectory)) {
                    throw new RuntimeException('Could not move the extracted archive into place');
                }
            } catch (\Throwable $exception) {
                SafePath::deleteRecursive($staging);
                throw $exception;
            }
            return ['files' => count($plan), 'bytes' => $written];
        } finally {
            $zip->close();
        }
    }

    /**
     * Decides which entries are extracted and where.
     *
     * @return array<int, list<string>> zip index => destination path segments
     */
    private function plan(ZipArchive $zip): array
    {
        if ($zip->numFiles > $this->maxEntries) {
            throw ApiException::validation("Archive has more than {$this->maxEntries} entries.");
        }

        $files = [];
        $declaredBytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                throw ApiException::validation('Archive is corrupted.');
            }
            $name = (string)$stat['name'];
            if (str_ends_with($name, '/')) {
                continue; // directories are created on demand
            }
            $segments = explode('/', $name);
            if (in_array('..', $segments, true) || in_array('.', $segments, true) || str_contains($name, '\\')) {
                throw ApiException::validation("Archive contains an unsafe path: {$name}");
            }
            // Finder metadata and hidden files are dropped, as the admin panel does.
            if ($segments[0] === '__MACOSX' || array_filter($segments, static fn(string $s): bool => $s !== '' && $s[0] === '.') !== []) {
                continue;
            }
            if (self::isSymlink($zip, $index)) {
                throw ApiException::validation("Archive contains a symbolic link ({$name}); links are not allowed.");
            }
            try {
                $files[$index] = SafePath::segments($name, 'archive');
            } catch (ApiException) {
                throw ApiException::validation("Archive contains an unsafe path: {$name}");
            }
            $declaredBytes += (int)$stat['size'];
            if ($declaredBytes > $this->maxExtractedBytes) {
                throw ApiException::validation("Archive unpacks to more than {$this->maxExtractedBytes} bytes.");
            }
        }
        if ($files === []) {
            throw ApiException::validation('Archive is empty.');
        }

        if (self::hasRootIndex($files)) {
            return $files;
        }
        // Accept "one wrapping directory" archives and strip that directory.
        $roots = array_unique(array_map(static fn(array $segments): string => $segments[0], $files));
        $nested = array_map(static fn(array $segments): array => array_slice($segments, 1), $files);
        if (count($roots) === 1 && !in_array([], $nested, true) && self::hasRootIndex($nested)) {
            return $nested;
        }
        throw ApiException::validation('Archive must contain index.php or index.html at its root (or inside a single top-level directory).');
    }

    /**
     * @param array<int, list<string>> $plan
     */
    private function extract(ZipArchive $zip, array $plan, string $staging): int
    {
        $written = 0;
        foreach ($plan as $index => $segments) {
            $destination = $staging . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException('Could not create a directory while extracting the archive');
            }
            $source = $zip->getStream((string)$zip->getNameIndex($index));
            $target = fopen($destination, 'xb');
            if ($source === false || $target === false) {
                throw ApiException::validation('Archive entry could not be read: ' . implode('/', $segments));
            }
            try {
                // Count real bytes: the sizes declared in the archive are not trusted.
                while (!feof($source)) {
                    $chunk = fread($source, 1 << 16);
                    if ($chunk === false) {
                        throw ApiException::validation('Archive entry is corrupted: ' . implode('/', $segments));
                    }
                    $written += strlen($chunk);
                    if ($written > $this->maxExtractedBytes) {
                        throw ApiException::validation("Archive unpacks to more than {$this->maxExtractedBytes} bytes.");
                    }
                    if (fwrite($target, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('Disk write failed while extracting the archive');
                    }
                }
            } finally {
                fclose($source);
                fclose($target);
            }
            @chmod($destination, 0644);
        }
        return $written;
    }

    /** @param array<int, list<string>> $files */
    private static function hasRootIndex(array $files): bool
    {
        foreach ($files as $segments) {
            if (count($segments) === 1 && in_array($segments[0], self::INDEX_FILES, true)) {
                return true;
            }
        }
        return false;
    }

    private static function isSymlink(ZipArchive $zip, int $index): bool
    {
        $system = 0;
        $attributes = 0;
        if (!$zip->getExternalAttributesIndex($index, $system, $attributes)) {
            return false;
        }
        return $system === ZipArchive::OPSYS_UNIX
            && ((($attributes >> 16) & self::UNIX_TYPE_MASK) === self::UNIX_SYMLINK);
    }
}
