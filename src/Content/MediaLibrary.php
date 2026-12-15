<?php

declare(strict_types=1);

namespace Lapis\Content;

use finfo;
use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Events\MediaDeleted;
use Lapis\Events\MediaReplaced;
use Lapis\Events\MediaUpdated;
use Lapis\Events\MediaUploaded;
use Lapis\LapisConfig;
use Lapis\Media\ImageProcessor;
use Lapis\Media\ImageSize;
use Lapis\Media\Variants;
use Lapis\Paths;
use Lapis\Support\SvgSanitizer;
use RuntimeException;
use Tempest\Container\Singleton;
use Tempest\Http\Upload;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_push;
use function array_unique;
use function bin2hex;
use function chmod;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function getimagesize;
use function gmdate;
use function implode;
use function in_array;
use function intval;
use function is_file;
use function max;
use function mb_substr;
use function min;
use function pathinfo;
use function random_bytes;
use function rename;
use function round;
use function sprintf;
use function str_starts_with;
use function strip_tags;
use function strtolower;
use function substr;
use function Tempest\Clock\now;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function trim;
use function unlink;

use const FILEINFO_MIME_TYPE;
use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;
use const UPLOAD_ERR_OK;

/**
 * Files uploaded by editors, stored in storage/uploads/{year}/{month}/.
 * The original stays as uploaded (only an oversized image is scaled down
 * once, see uploadMaxDimension); pages show variants (Lapis\Media\Variants).
 *
 * @phpstan-type UploadRow array{id: int|string, path: string, original_name: string, mime: string, size: int|string, width: int|string|null, height: int|string|null, alt: ?string, caption: ?string, focus_x: float|int|string|null, focus_y: float|int|string|null, created_at: string, updated_at: ?string}
 * @phpstan-type MediaItem array{id: int, url: string, path: string, name: string, mime: string, size: int, width: ?int, height: ?int, alt: string, caption: string, focus: array{float, float}, created_at: string, updated_at: ?string}
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the uploads table and its files: storing, replacing and deleting share the checks, paths and variants of a file.
final readonly class MediaLibrary
{
    /** The MIME types uploads may have, by extension. */
    private const array MIME = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'svg' => ['image/svg+xml', 'text/xml', 'text/plain', 'application/xml'],
        'pdf' => ['application/pdf'],
    ];

    /** MIME types refused for custom upload extensions not listed in MIME above. */
    private const array UNSAFE_MIME = [
        'text/x-php',
        'application/x-httpd-php',
        'application/x-php',
        'text/html',
        'application/xhtml+xml',
        'application/javascript',
        'text/javascript',
        'application/x-sh',
        'text/x-shellscript',
        'application/x-executable',
        'application/x-dosexec',
    ];

    /** The database, the site's folders, the config, where files are used, and the image processor. */
    public function __construct(
        private Db $db,
        private Paths $paths,
        private LapisConfig $config,
        private MediaReferences $references,
        private ImageProcessor $images,
    ) {}

    /**
     * @return MediaItem the stored file
     *
     * @throws RuntimeException the upload is refused
     */
    public function store(Upload $upload): array
    {
        [$tmp, $mime, $extension, $original] = $this->prepare($upload);

        $relative = $this->newPath($original, $extension);
        $this->place($tmp, $relative);

        [$width, $height] = self::dimensions($this->paths->uploads($relative), $mime);

        $id = $this->db->insert('uploads', [
            'path' => $relative,
            'original_name' => $original,
            'mime' => $mime,
            'size' => (int) filesize($this->paths->uploads($relative)),
            'width' => $width,
            'height' => $height,
            'created_at' => Db::now(),
        ]);

        $file = $this->get($id);
        event(new MediaUploaded($file));

        return $file;
    }

    /**
     * New file for an existing record: every page that shows it gets the new
     * one, variants are rebuilt. Same extension: same URL; otherwise the
     * references are rewritten wherever pages show it (MediaReferences).
     *
     * @return MediaItem
     *
     * @throws RuntimeException no such file, or the upload is refused
     */
    public function replace(int $id, Upload $upload): array
    {
        $row = $this->find($id) ?? throw new RuntimeException(translate('lapis.common.no_such_file'));
        [$tmp, $mime, $extension, $original] = $this->prepare($upload);

        $oldPath = $row['path'];
        $oldExtension = pathinfo($oldPath, PATHINFO_EXTENSION);
        $newPath = strtolower($oldExtension) === ('jpeg' === $extension ? 'jpg' : $extension)
            ? $oldPath
            : $this->newPath($original, $extension);

        $this->deleteVariants($oldPath);
        $this->place($tmp, $newPath);

        if ($newPath !== $oldPath) {
            $this->references->rewrite("/uploads/{$oldPath}", "/uploads/{$newPath}");
            $old = $this->paths->uploads($oldPath);
            is_file($old) && unlink($old);
        }

        [$width, $height] = self::dimensions($this->paths->uploads($newPath), $mime);

        $this->db->update(
            'uploads',
            [
                'path' => $newPath,
                'original_name' => $original,
                'mime' => $mime,
                'size' => (int) filesize($this->paths->uploads($newPath)),
                'width' => $width,
                'height' => $height,
                'updated_at' => Db::now(),
            ],
            'id = ?',
            [$id],
        );

        $item = $this->get($id);
        event(new MediaReplaced($item)); // empties the page cache (FlushPageCache)

        return $item;
    }

    /**
     * @param array{alt?: string, caption?: string, focus_x?: float, focus_y?: float} $changes
     * @return MediaItem
     *
     * @throws RuntimeException no such file
     */
    public function update(int $id, array $changes): array
    {
        $values = [];

        if (array_key_exists('alt', $changes)) {
            $values['alt'] = mb_substr(trim(strip_tags($changes['alt'])), start: 0, length: 500);
        }

        if (array_key_exists('caption', $changes)) {
            $values['caption'] = mb_substr(trim(strip_tags($changes['caption'])), start: 0, length: 500);
        }

        if (array_key_exists('focus_x', $changes)) {
            $values['focus_x'] = round(min(max($changes['focus_x'], 0.0), 1.0), precision: 3);
        }

        if (array_key_exists('focus_y', $changes)) {
            $values['focus_y'] = round(min(max($changes['focus_y'], 0.0), 1.0), precision: 3);
        }

        $item = $this->get($id);

        if ([] === $values) {
            return $item;
        }

        $this->db->update('uploads', [...$values, 'updated_at' => Db::now()], 'id = ?', [$id]);
        $item = $this->get($id);
        event(new MediaUpdated($item, array_keys($values))); // a moved focus point empties the page cache (FlushPageCache)

        return $item;
    }

    /**
     * Deletes the file, its variants and the record.
     *
     * @throws RuntimeException no such file
     */
    public function delete(int $id): void
    {
        $row = $this->find($id) ?? throw new RuntimeException(translate('lapis.common.no_such_file'));

        $this->deleteVariants($row['path']);
        $file = $this->paths->uploads($row['path']);
        is_file($file) && unlink($file);
        $this->db->run('DELETE FROM uploads WHERE id = ?', [$id]);
        event(new MediaDeleted(['id' => $id, 'name' => $row['original_name'], 'url' => "/uploads/{$row['path']}"]));
    }

    /** @return UploadRow|null */
    public function find(int $id): ?array
    {
        /** @var UploadRow|null */
        return $this->db->first('SELECT * FROM uploads WHERE id = ?', [$id]);
    }

    /** @return UploadRow|null */
    public function findByPath(string $relative): ?array
    {
        /** @var UploadRow|null */
        return $this->db->first('SELECT * FROM uploads WHERE path = ?', [$relative]);
    }

    /**
     * @return MediaItem
     *
     * @throws RuntimeException no such file
     */
    private function get(int $id): array
    {
        return $this->item($this->find($id) ?? throw new RuntimeException(translate('lapis.common.no_such_file')));
    }

    /**
     * How many places show each file, in one pass over the content (MediaReferences::counts).
     *
     * @return array<int, int> by upload id
     */
    public function usageCounts(): array
    {
        /** @var list<array{id: int|string, path: string}> $rows */
        $rows = $this->db->all('SELECT id, path FROM uploads');
        $counts = $this->references->counts(array_map(
            /** @param array{id: int|string, path: string} $row */
            static fn (array $row): string => "/uploads/{$row['path']}",
            $rows,
        ));
        $byId = [];

        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $counts["/uploads/{$row['path']}"] ?? 0;
        }

        return $byId;
    }

    /**
     * Deletes several files by path. Files in use stay unless $force, and come back with where they are used.
     *
     * @param list<string> $paths
     * @return array{deleted: list<string>, skipped: list<array{path: string, reason: string, usages: list<array{kind: string, label: string, url: ?string, draft?: bool}>}>}
     *
     * @throws RuntimeException a file vanished while deleting
     */
    // @mago-expect lint:no-boolean-flag-parameter the bulk delete's force switch, like the single delete's.
    public function deleteMany(array $paths, bool $force): array
    {
        $counts = $this->usageCounts();
        $deleted = [];
        $skipped = [];

        foreach (array_unique($paths) as $path) {
            $row = $this->findByPath($path);

            if (null === $row) {
                $skipped[] = ['path' => $path, 'reason' => 'not_found', 'usages' => []];

                continue;
            }

            if (! $force && ($counts[(int) $row['id']] ?? 0) > 0) {
                $skipped[] = ['path' => $path, 'reason' => 'in_use', 'usages' => $this->usages((int) $row['id'])];

                continue;
            }

            $this->delete((int) $row['id']); // records it in the audit log (MediaDeleted)
            $deleted[] = $path;
        }

        return ['deleted' => $deleted, 'skipped' => $skipped];
    }

    /**
     * @param list<int>|null $ids only these files (null: all)
     * @return list<MediaItem>
     */
    public function list(int $limit = 200, ?string $kind = null, string $search = '', ?array $ids = null): array
    {
        if ([] === $ids) {
            return [];
        }

        $bindings = [];
        $where = match ($kind) {
            'image' => ["mime LIKE 'image/%'"],
            'document' => ["mime NOT LIKE 'image/%'"],
            default => [],
        };

        if (null !== $ids) {
            $where[] = 'id IN (' . implode(', ', array_map(intval(...), $ids)) . ')';
        }

        if (($search = trim($search)) !== '') {
            $where[] = "({$this->db->likeAnyCase('original_name')} OR {$this->db->likeAnyCase('alt')} OR {$this->db->likeAnyCase('caption')})";
            $pattern = '%' . Db::escapeLike($search) . '%';
            array_push($bindings, $pattern, $pattern, $pattern);
        }

        $sql = 'SELECT * FROM uploads' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT ' . max(1, min($limit, 1000));

        /** @var list<UploadRow> $rows */
        $rows = $this->db->all($sql, $bindings);

        return array_map($this->item(...), $rows);
    }

    /**
     * Where a file is shown: blocks (published or draft), settings, page
     * properties, data tables and document collections (MediaReferences).
     *
     * @return list<array{kind: string, label: string, url: ?string, draft?: bool}>
     */
    public function usages(int $id): array
    {
        $row = $this->find($id);

        return null === $row ? [] : $this->references->of("/uploads/{$row['path']}");
    }

    /**
     * @param UploadRow $row
     * @return MediaItem
     */
    public function item(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'url' => "/uploads/{$row['path']}",
            'path' => $row['path'],
            'name' => $row['original_name'],
            'mime' => $row['mime'],
            'size' => (int) $row['size'],
            'width' => null === $row['width'] ? null : (int) $row['width'],
            'height' => null === $row['height'] ? null : (int) $row['height'],
            'alt' => $row['alt'] ?? '',
            'caption' => $row['caption'] ?? '',
            'focus' => [(float) ($row['focus_x'] ?? 0.5), (float) ($row['focus_y'] ?? 0.5)],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string} [tmp file, mime, extension, client file name]
     *
     * @throws RuntimeException the upload is refused
     */
    private function prepare(Upload $upload): array
    {
        $failed = $upload->getError() !== UPLOAD_ERR_OK;

        if ($failed) {
            throw new RuntimeException(translate('lapis.content.upload_failed_error_code_code', code: $upload->getError()));
        }

        $tooBig = (int) $upload->getSize() > ($this->config->maxUploadMb * 1024 * 1024);

        if ($tooBig) {
            throw new RuntimeException(translate('lapis.content.file_too_large_max_mb', mb: $this->config->maxUploadMb));
        }

        $original = (string) $upload->getClientFilename();
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));

        if (! in_array($extension, $this->config->uploadExtensions, strict: true)) {
            throw new RuntimeException(translate('lapis.content.file_type_not_allowed_extension', extension: $extension));
        }

        $tmp = $this->paths->cache('upload-' . bin2hex(random_bytes(8)));
        $upload->moveTo($tmp);
        $ready = false;

        try {
            $actualSize = filesize($tmp);

            if (false !== $actualSize && $actualSize > ($this->config->maxUploadMb * 1024 * 1024)) {
                throw new RuntimeException(translate('lapis.content.file_too_large_max_mb', mb: $this->config->maxUploadMb));
            }

            $mime = (string) new finfo(FILEINFO_MIME_TYPE)->file($tmp);
            $allowed = self::MIME[$extension] ?? null;

            if (null !== $allowed && ! in_array($mime, $allowed, strict: true)) {
                throw new RuntimeException(translate('lapis.content.file_content_not_match_extension'));
            }

            if (null === $allowed && in_array($mime, self::UNSAFE_MIME, strict: true)) {
                throw new RuntimeException(translate('lapis.content.file_content_not_match_extension'));
            }

            if ('svg' === $extension) {
                file_put_contents($tmp, SvgSanitizer::clean((string) file_get_contents($tmp)));
                $mime = 'image/svg+xml';
            }

            $this->limitDimensions($tmp, $mime);
            $ready = true;
        } finally {
            $exists = is_file($tmp);

            if (! $ready && $exists) {
                unlink($tmp);
            }
        }

        return [$tmp, $mime, $extension, $original];
    }

    /**
     * A huge original (e.g. straight from a camera) is scaled down once, upright.
     *
     * @throws RuntimeException too large for this server
     */
    private function limitDimensions(string $file, string $mime): void
    {
        $supported = $this->images->supports($mime);
        $info = $supported ? getimagesize($file) : false;

        if (false === $info) {
            return;
        }

        // Pages need variants of it; refuse what this server cannot even open.
        $fits = ImageProcessor::fits($info[0], $info[1], rotate: ImageProcessor::needsRotation($file, $mime));

        if (! $fits) {
            throw new RuntimeException(sprintf(
                translate('lapis.content.image_too_large_server_s'),
                self::megapixels($info[0] * $info[1]),
                $info[0],
                $info[1],
                self::megapixels((int) ((ImageProcessor::maxMegapixels() ?? 0) * 1_000_000)),
            ));
        }

        $max = $this->config->uploadMaxDimension;

        if ('image/gif' === $mime || $max <= 0 || max($info[0], $info[1]) <= $max) {
            return;
        }

        try {
            $resized = $this->images->resize($this->images->load($file), new ImageSize($max, $max, 'contain'));
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException("uploadMaxDimension {$max}: {$exception->getMessage()}", previous: $exception);
        }
        $this->images->save(
            $resized,
            $file,
            match ($mime) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/avif' => 'avif',
                default => 'jpeg',
            },
            90,
        );
    }

    /** A new upload path: year/month/slug-random.ext. */
    private function newPath(string $original, string $extension): string
    {
        $name = PageRepository::slugify(pathinfo($original, PATHINFO_FILENAME));
        $name = '' === $name ? 'file' : $name;

        return (
            gmdate('Y/m', now()->getTimestamp()->getSeconds())
            . '/'
            . substr($name, offset: 0, length: 60)
            . '-'
            . bin2hex(random_bytes(3))
            . '.'
            . ('jpeg' === $extension ? 'jpg' : $extension)
        );
    }

    /** Moves a file into uploads/, readable by the web server. */
    private function place(string $tmp, string $relative): void
    {
        $target = $this->paths->uploads($relative);
        create_directory_for_file($target, permissions: 0o775);
        rename($tmp, $target);
        chmod($target, permissions: 0o644);
    }

    /** Deletes the variants of an upload. */
    private function deleteVariants(string $relative): void
    {
        foreach (Variants::filesOf($this->paths, $relative) as $file) {
            unlink($file);
        }
    }

    /** @return array{0: ?int, 1: ?int} */
    private static function dimensions(string $file, string $mime): array
    {
        $size = str_starts_with($mime, 'image/') && 'image/svg+xml' !== $mime ? getimagesize($file) : false;

        return false === $size ? [null, null] : [$size[0], $size[1]];
    }

    /** Pixels as megapixels, e.g. 12.3. */
    private static function megapixels(int $pixels): string
    {
        return (string) round($pixels / 1_000_000, precision: 1);
    }
}
