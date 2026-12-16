<?php

declare(strict_types=1);

namespace Lapis\Forms;

use finfo;
use Lapis\Forms\Fields\File;
use Lapis\LapisConfig;
use Lapis\Paths;
use Tempest\Container\Singleton;
use Tempest\Http\Upload;

use function array_filter;
use function basename;
use function bin2hex;
use function chmod;
use function dirname;
use function filesize;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function mb_substr;
use function min;
use function pathinfo;
use function preg_replace;
use function random_bytes;
use function realpath;
use function rename;
use function rmdir;
use function round;
use function scandir;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function Tempest\Intl\translate;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function trim;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const FILEINFO_MIME_TYPE;
use const PATHINFO_EXTENSION;
use const UPLOAD_ERR_FORM_SIZE;
use const UPLOAD_ERR_INI_SIZE;
use const UPLOAD_ERR_NO_FILE;
use const UPLOAD_ERR_OK;

/**
 * Validates, stores privately (outside public/), resolves and prunes files
 * uploaded through form File fields.
 *
 * @phpstan-type FileMetadata array{stored: string, original: string, size: int, mime: string}
 * @phpstan-type StagedFile array{tmp: string, extension: string, original: string, size: int, mime: string}
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods private form file lifecycle: validation, staging, commit, safe resolution and deletion.
final readonly class SubmissionFiles
{
    /** Allowed real MIME types per extension. */
    private const array MIME = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'doc' => ['application/msword', 'application/CDFV2'],
        'xls' => ['application/vnd.ms-excel', 'application/CDFV2'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'rtf' => ['text/rtf', 'application/rtf'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
    ];

    /** Extensions refused regardless of form configuration. */
    private const array UNSAFE_EXTENSIONS = [
        'php',
        'phtml',
        'phar',
        'html',
        'htm',
        'xhtml',
        'svg',
        'svgz',
        'js',
        'mjs',
        'sh',
        'bash',
        'exe',
        'bat',
        'cmd',
        'com',
        'dll',
        'msi',
    ];

    /** MIME types refused regardless of extension. */
    private const array UNSAFE_MIME = [
        'text/x-php',
        'application/x-httpd-php',
        'application/x-php',
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'text/xml',
        'application/xml',
        'application/javascript',
        'text/javascript',
        'application/x-sh',
        'text/x-shellscript',
        'application/x-executable',
        'application/x-dosexec',
        'application/x-elf',
        'application/x-mach-binary',
    ];

    /** The site's folders and upload limits. */
    public function __construct(
        private Paths $paths,
        private LapisConfig $config,
    ) {}

    /**
     * Validates every shown File field in the form and stages valid uploads into cache/.
     *
     * @param array<array-key, mixed> $files
     * @param array<array-key, mixed> $input
     * @return array{0: array<string, StagedFile>, 1: array<string, string>} [staged files by field, errors by field]
     */
    public function stage(Form $form, array $files, array $input = []): array
    {
        $staged = [];
        $errors = [];

        foreach ($form->fileFields() as $name => $field) {
            if (! $form->shows($name, $input)) {
                continue;
            }
            /** @var mixed $upload */
            $upload = $files[$name] ?? null;
            $uploadError = $upload instanceof Upload ? $upload->getError() : UPLOAD_ERR_NO_FILE;

            if (! $upload instanceof Upload || UPLOAD_ERR_NO_FILE === $uploadError) {
                if ($field->required) {
                    $errors[$name] = translate('lapis.forms.please_choose_file');
                }

                continue;
            }

            [$item, $error] = $this->stageOne($field, $upload);

            if (null !== $error) {
                $errors[$name] = $error;

                continue;
            }

            if (null !== $item) {
                $staged[$name] = $item;
            }
        }

        return [$staged, $errors];
    }

    /**
     * Moves staged files into private storage under storage/forms/<form>/<uuid>/<random>.<ext>.
     *
     * @param array<string, StagedFile> $staged
     * @return array<string, FileMetadata>
     */
    public function commit(string $formName, array $staged): array
    {
        if ([] === $staged) {
            return [];
        }

        $folder = bin2hex(random_bytes(16));
        $stored = [];

        foreach ($staged as $field => $item) {
            $relative = $formName . '/' . $folder . '/' . bin2hex(random_bytes(16)) . '.' . $item['extension'];
            $target = $this->paths->formFiles($relative);

            create_directory_for_file($target, permissions: 0o775);
            rename($item['tmp'], $target);
            chmod($target, permissions: 0o644);

            $stored[$field] = [
                'stored' => $relative,
                'original' => $item['original'],
                'size' => $item['size'],
                'mime' => $item['mime'],
            ];
        }

        return $stored;
    }

    /**
     * Removes any staged temporary files (when validation fails or submission is cancelled).
     *
     * @param array<string, StagedFile> $staged
     */
    public function cleanup(array $staged): void
    {
        foreach ($staged as $item) {
            $exists = is_file($item['tmp']);

            if (! $exists) {
                continue;
            }

            unlink($item['tmp']);
        }
    }

    /**
     * Resolves a stored relative path to its absolute file path inside storage/forms/,
     * returning null if missing or outside the private directory.
     */
    public function resolve(string $stored): ?string
    {
        if ('' === $stored || str_contains($stored, '..') || str_contains($stored, '\\') || str_contains($stored, "\0") || str_starts_with($stored, '/')) {
            return null;
        }

        $root = realpath($this->paths->formFiles());
        $path = realpath($this->paths->formFiles($stored));
        $isFile = false !== $path && is_file($path);

        if (false === $root || false === $path || ! str_starts_with($path, $root . DIRECTORY_SEPARATOR) || ! $isFile) {
            return null;
        }

        return $path;
    }

    /**
     * Deletes every stored file referenced by a submission's data array.
     *
     * @param array<array-key, mixed> $data
     */
    public function deleteForSubmissionData(array $data): void
    {
        $root = realpath($this->paths->formFiles());

        if (false === $root) {
            return;
        }

        /** @var mixed $value */
        foreach ($data as $value) {
            $meta = self::metadata($value);

            if (null === $meta) {
                continue;
            }

            $path = $this->resolve($meta['stored']);

            if (null === $path) {
                continue;
            }

            unlink($path);
            $this->pruneEmptyDirs(dirname($path), $root);
        }
    }

    /**
     * Extracts validated file metadata from a submission field value, or null.
     *
     * @return FileMetadata|null
     */
    public static function metadata(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        /** @var mixed $stored */
        $stored = $value['stored'] ?? null;
        /** @var mixed $original */
        $original = $value['original'] ?? null;
        /** @var mixed $size */
        $size = $value['size'] ?? null;
        /** @var mixed $mime */
        $mime = $value['mime'] ?? null;

        if (! is_string($stored) || ! is_string($original) || ! is_int($size) || ! is_string($mime) || '' === $stored) {
            return null;
        }

        return [
            'stored' => $stored,
            'original' => $original,
            'size' => $size,
            'mime' => $mime,
        ];
    }

    /** Effective max size in MB for a File field (capped by config->maxUploadMb). */
    public function effectiveMaxMb(File $field): int
    {
        return min($field->maxMb, $this->config->maxUploadMb);
    }

    /** Safe ASCII-friendly filename for Content-Disposition: attachment. */
    public static function safeDownloadName(string $original): string
    {
        $clean = (string) preg_replace('/[^\x20-\x7E]/', replacement: '_', subject: basename($original));
        $clean = str_replace(['"', '\\', '/', ';', "\r", "\n"], replace: '_', subject: $clean);
        $clean = trim($clean, characters: " .\t");

        return '' === $clean ? 'download' : mb_substr($clean, start: 0, length: 120);
    }

    /** Human-readable file size (e.g. "42 kB", "1.5 MB"). */
    public static function formatSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes} B";
        }

        if ($bytes < (1024 * 1024)) {
            return (string) round($bytes / 1024) . ' kB';
        }

        return (string) round($bytes / (1024 * 1024), precision: 1) . ' MB';
    }

    /**
     * Validates and stages one uploaded file.
     *
     * @return array{0: ?StagedFile, 1: ?string} [staged, error]
     */
    private function stageOne(File $field, Upload $upload): array
    {
        $maxMb = $this->effectiveMaxMb($field);
        $maxBytes = $maxMb * 1024 * 1024;
        $types = strtoupper(implode(', ', $field->accept));
        $errorCode = $upload->getError();

        if (UPLOAD_ERR_INI_SIZE === $errorCode || UPLOAD_ERR_FORM_SIZE === $errorCode) {
            return [null, translate('lapis.forms.file_too_large', mb: $maxMb)];
        }

        if (UPLOAD_ERR_OK !== $errorCode) {
            return [null, translate('lapis.forms.upload_failed')];
        }

        $clientName = (string) $upload->getClientFilename();
        $extension = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));

        if ('' === $extension || in_array($extension, self::UNSAFE_EXTENSIONS, strict: true) || ! in_array($extension, $field->accept, strict: true)) {
            return [null, translate('lapis.forms.file_type_not_allowed', types: $types)];
        }

        $reportedSize = $upload->getSize();

        if (null !== $reportedSize && $reportedSize > $maxBytes) {
            return [null, translate('lapis.forms.file_too_large', mb: $maxMb)];
        }

        $tmp = $this->paths->cache('form-upload-' . bin2hex(random_bytes(8)));
        create_directory_for_file($tmp, permissions: 0o775);
        $upload->moveTo($tmp);

        return $this->inspectStagedFile($field, $tmp, $extension, $clientName);
    }

    /**
     * Checks actual size and real MIME type on disk, removing $tmp if rejected.
     *
     * @return array{0: ?StagedFile, 1: ?string} [staged, error]
     */
    private function inspectStagedFile(File $field, string $tmp, string $extension, string $clientName): array
    {
        $maxMb = $this->effectiveMaxMb($field);
        $types = strtoupper(implode(', ', $field->accept));
        $exists = is_file($tmp);
        $actualSize = $exists ? filesize($tmp) : false;

        if (false === $actualSize || 0 === $actualSize) {
            $exists && unlink($tmp);

            return [null, translate('lapis.forms.upload_failed')];
        }

        if ($actualSize > ($maxMb * 1024 * 1024)) {
            unlink($tmp);

            return [null, translate('lapis.forms.file_too_large', mb: $maxMb)];
        }

        $mime = (string) new finfo(FILEINFO_MIME_TYPE)->file($tmp);
        $allowedMimes = self::MIME[$extension] ?? null;

        if ('' === $mime || in_array($mime, self::UNSAFE_MIME, strict: true) || null !== $allowedMimes && ! in_array($mime, $allowedMimes, strict: true)) {
            unlink($tmp);

            return [null, translate('lapis.forms.file_type_not_allowed', types: $types)];
        }

        return [
            [
                'tmp' => $tmp,
                'extension' => $extension,
                'original' => self::sanitizeOriginalName($clientName, $extension),
                'size' => $actualSize,
                'mime' => $mime,
            ],
            null,
        ];
    }

    /** Sanitizes the client-provided filename for storage in submission metadata. */
    private static function sanitizeOriginalName(string $name, string $extension): string
    {
        $base = basename(str_replace('\\', replace: '/', subject: $name));
        $clean = (string) preg_replace('/[\x00-\x1F\x7F"\/\\\\<>:|?*]+/', replacement: '', subject: $base);
        $clean = trim((string) preg_replace('/\s+/', replacement: ' ', subject: $clean), characters: ' .');

        if ('' === $clean || '.' === $clean || '..' === $clean) {
            return "file.{$extension}";
        }

        return mb_substr($clean, start: 0, length: 120);
    }

    /** Removes empty parent directories up to (but not including) $root. */
    private function pruneEmptyDirs(string $dir, string $root): void
    {
        while ($dir !== $root && str_starts_with($dir, $root . DIRECTORY_SEPARATOR)) {
            $isDir = is_dir($dir);

            if (! $isDir) {
                break;
            }

            $entries = scandir($dir);
            $remaining = false === $entries ? null : array_filter($entries, static fn (string $e): bool => '.' !== $e && '..' !== $e);

            if (null === $remaining || [] !== $remaining) {
                break;
            }

            rmdir($dir);
            $dir = dirname($dir);
        }
    }
}
