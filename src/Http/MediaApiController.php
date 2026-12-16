<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Content\MediaLibrary;
use Lapis\View\Cms;
use RuntimeException;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Http\Upload;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function array_filter;
use function array_keys;
use function array_values;
use function count;
use function is_numeric;
use function is_scalar;
use function is_string;
use function str_contains;
use function str_starts_with;
use function Tempest\Intl\translate;

/**
 * The media library: uploads, alt texts and focus points, replacing and deleting files.
 * Editor endpoints: EditorApi checks the sign-in, and the X-Lapis-Token header on writes.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect the editor's media endpoints, one short action per route.
final readonly class MediaApiController
{
    /** The editor API's checks, the media library and the view helper (image URLs). */
    public function __construct(
        private EditorApi $api,
        private MediaLibrary $media,
        private Cms $cms,
    ) {}

    /** Uploads a file into the media library. */
    #[Post('/_lapis/api/upload')]
    public function upload(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $file = $request->files['file'] ?? null;

        if (! $file instanceof Upload) {
            return EditorApi::error(translate('lapis.http.no_file_was_uploaded'));
        }

        try {
            return new Json(['ok' => true, 'file' => $this->media->store($file)]);
        } catch (RuntimeException $exception) {
            return EditorApi::error($exception->getMessage());
        }
    }

    /** The media library, filtered by kind and searched. */
    #[Get('/_lapis/api/media')]
    public function media(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        /** @var mixed $kind */
        $kind = EditorApi::input($request, 'kind');
        $counts = $this->media->usageCounts();
        $unusedIds = array_keys(array_filter($counts, static fn (int $uses): bool => 0 === $uses));
        $flagged = EditorApi::flag($request, 'unused');
        $filter = EditorApi::string($request, 'filter');
        $onlyUnused = $flagged || 'unused' === $filter;
        $items = $this->media->list(
            kind: is_string($kind) ? $kind : null,
            search: EditorApi::string($request, 'q'),
            ids: $onlyUnused ? $unusedIds : null,
        );

        foreach ($items as &$item) {
            // Small square thumbnails instead of full originals in the grid.
            $item['thumb'] = $this->cms->imageVariant($item['url'], '216x216')['src'] ?? $item['url'];
            $item['usage_count'] = $counts[$item['id']] ?? 0;
            $item['used'] = $item['usage_count'] > 0;
        }

        return new Json(['items' => $items, 'unused_count' => count($unusedIds)]);
    }

    /** Several files at once: the unused ones, and with force the ones in use too. Answers what was deleted and what stayed. */
    #[Post('/_lapis/api/media/bulk-delete')]
    public function mediaBulkDelete(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $paths = array_values(array_filter(EditorApi::array($request, 'paths'), is_string(...)));

        foreach ($paths as $path) {
            // Every path comes from the library (findByPath), but a traversal is refused outright, before anything is deleted.
            if (str_contains($path, '..') || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
                return EditorApi::error(translate('lapis.http.invalid_file_path'));
            }
        }

        if ([] === $paths) {
            return EditorApi::error(translate('lapis.http.no_files_selected'));
        }

        try {
            $result = $this->media->deleteMany($paths, force: EditorApi::flag($request, 'force'));
        } catch (RuntimeException $exception) {
            return EditorApi::error($exception->getMessage(), Status::NOT_FOUND);
        }

        return new Json(['ok' => true, ...$result, 'deleted_count' => count($result['deleted']), 'skipped_count' => count($result['skipped'])]);
    }

    /** One file with the places it is used in. */
    #[Get('/_lapis/api/media/item')]
    public function mediaItem(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $row = $this->media->find(EditorApi::int($request, 'id'));

        return (
            null === $row
                ? EditorApi::error(translate('lapis.common.no_such_file'), Status::NOT_FOUND)
                : new Json(['item' => $this->media->item($row), 'usages' => $this->media->usages((int) $row['id'])])
        );
    }

    /** Alt text, caption, focus point. */
    #[Post('/_lapis/api/media/update')]
    public function mediaUpdate(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $id = EditorApi::int($request, 'id');
        $changes = [];

        foreach (['alt', 'caption'] as $field) {
            /** @var mixed $value */
            $value = $request->body[$field] ?? null;

            if (is_scalar($value)) {
                $changes[$field] = (string) $value;
            }
        }

        foreach (['focus_x', 'focus_y'] as $field) {
            /** @var mixed $value */
            $value = $request->body[$field] ?? null;

            if (is_numeric($value)) {
                $changes[$field] = (float) $value;
            }
        }

        try {
            $item = $this->media->update($id, $changes);
        } catch (RuntimeException $exception) {
            return EditorApi::error($exception->getMessage(), Status::NOT_FOUND);
        }

        return new Json(['ok' => true, 'item' => $item]);
    }

    /** Refuses while the file is in use, unless force is set. */
    #[Post('/_lapis/api/media/delete')]
    public function mediaDelete(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $id = EditorApi::int($request, 'id');

        $missing = $this->media->find($id) === null;

        if ($missing) {
            return EditorApi::error(translate('lapis.common.no_such_file'), Status::NOT_FOUND);
        }

        $usages = $this->media->usages($id);

        $inUse = [] !== $usages && ! EditorApi::flag($request, 'force');

        if ($inUse) {
            return EditorApi::error(translate('lapis.http.file_still_in_use_so'), Status::CONFLICT, ['usages' => $usages]);
        }

        try {
            $this->media->delete($id);
        } catch (RuntimeException $exception) {
            return EditorApi::error($exception->getMessage(), Status::NOT_FOUND);
        }

        return new Json(['ok' => true]);
    }

    /** A new file in place of an old one, everywhere it is used. */
    #[Post('/_lapis/api/media/replace')]
    public function mediaReplace(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $file = $request->files['file'] ?? null;

        if (! $file instanceof Upload) {
            return EditorApi::error(translate('lapis.http.no_file_was_uploaded'));
        }

        try {
            $item = $this->media->replace(EditorApi::int($request, 'id'), $file);
        } catch (RuntimeException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'item' => $item]);
    }
}
