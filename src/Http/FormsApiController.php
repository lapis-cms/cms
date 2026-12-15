<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Forms\Form;
use Lapis\Forms\FormField;
use Lapis\Forms\FormRegistry;
use Lapis\Forms\GdprService;
use Lapis\Forms\SubmissionFiles;
use Lapis\Forms\Submissions;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function array_map;
use function array_values;
use function count;
use function ctype_digit;
use function file_get_contents;
use function gmdate;
use function mb_strtolower;
use function preg_match;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;
use function trim;

/** Editor API of the "Submissions" panel and admin GDPR lookup/export/erasure endpoints. */
// @mago-expect lint:cyclomatic-complexity submissions, file downloads, and admin GDPR endpoints share the forms API controller.
final readonly class FormsApiController
{
    /** The editor API's checks, the forms, their submissions, private uploaded files and GDPR operations. */
    public function __construct(
        private EditorApi $api,
        private FormRegistry $forms,
        private Submissions $submissions,
        private SubmissionFiles $files,
        private GdprService $gdpr,
    ) {}

    /** The site's forms, with how many submissions each has (and how many unread). */
    #[Get('/_lapis/api/forms')]
    public function forms(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $counts = $this->submissions->counts();

        return new Json(['items' => array_values(array_map(
            /** @return array<string, mixed> */
            static fn (Form $form): array => [
                'name' => $form->name,
                'title' => $form->title,
                'retention' => $form->retentionDays,
                'fields' => array_values(array_map(
                    /** @return array{name: string, label: string, type: string} */
                    static fn (FormField $f): array => ['name' => $f->name, 'label' => $f->label, 'type' => $f->type],
                    $form->fields,
                )),
                'total' => $counts[$form->name]['total'] ?? 0,
                'unread' => $counts[$form->name]['unread'] ?? 0,
            ],
            $this->forms->all(),
        ))]);
    }

    /** A page of a form's submissions, the newest first. */
    #[Get('/_lapis/api/forms/submissions')]
    public function submissions(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $form = (string) ($request->query['form'] ?? '');

        return new Json(['items' => $this->submissions->list($form, 50, (int) ($request->query['offset'] ?? 0))]);
    }

    /** Marks a submission read or unread. */
    #[Post('/_lapis/api/forms/read')]
    public function read(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $this->submissions->markRead((int) ($request->body['id'] ?? 0), EditorApi::flag($request, 'read', default: true));

        return new Json(['ok' => true]);
    }

    /** Deletes a submission. */
    #[Post('/_lapis/api/forms/delete')]
    public function delete(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $this->submissions->delete((int) ($request->body['id'] ?? 0));

        return new Json(['ok' => true]);
    }

    /** A form's submissions as CSV. */
    #[Get('/_lapis/api/forms/export')]
    public function export(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $form = $this->forms->get((string) ($request->query['form'] ?? ''));

        if (null === $form) {
            return EditorApi::error(translate('lapis.http.no_such_form'), Status::NOT_FOUND);
        }

        return new Ok($this->submissions->csv($form))
            ->addHeader('Content-Type', 'text/csv; charset=utf-8')
            ->addHeader('Content-Disposition', 'attachment; filename="' . $form->name . '-' . gmdate('Y-m-d', now()->getTimestamp()->getSeconds()) . '.csv"')
            ->addHeader('Cache-Control', 'no-store');
    }

    /** Downloads a private file uploaded with a form submission (editors only). */
    #[Get('/_lapis/api/forms/{form}/submissions/{id}/file/{field}')]
    public function file(Request $request, string $form, string $id, string $field): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $validParams = 1 === preg_match('/^[a-z0-9][a-z0-9_-]*$/', $form) && ctype_digit($id) && 1 === preg_match('/^[a-z][a-z0-9_]*$/', $field);

        if (! $validParams) {
            return EditorApi::error(translate('lapis.common.no_such_file'), Status::NOT_FOUND);
        }

        $submission = $this->submissions->find($form, (int) $id);
        $meta = null === $submission ? null : SubmissionFiles::metadata($submission['data'][$field] ?? null);
        $path = null === $meta ? null : $this->files->resolve($meta['stored']);

        if (null === $meta || null === $path) {
            return EditorApi::error(translate('lapis.common.no_such_file'), Status::NOT_FOUND);
        }

        return new Ok((string) file_get_contents($path))
            ->addHeader('Content-Type', $meta['mime'])
            ->addHeader('Content-Disposition', 'attachment; filename="' . SubmissionFiles::safeDownloadName($meta['original']) . '"')
            ->addHeader('X-Content-Type-Options', 'nosniff')
            ->addHeader('Cache-Control', 'private, no-store');
    }

    /** Finds all form submissions matching an e-mail address across all forms (admins only). */
    #[Get('/_lapis/api/gdpr')]
    public function gdprLookup(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $email = EditorApi::string($request, 'email');

        try {
            $normalized = GdprService::normalizeEmail($email);
            $items = $this->gdpr->findByEmail($normalized);
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        return new Json([
            'email' => $normalized,
            'count' => count($items),
            'items' => $items,
        ]);
    }

    /** Downloads all matching submissions for an e-mail address as JSON or CSV (admins only). */
    #[Get('/_lapis/api/gdpr/export')]
    public function gdprExport(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $email = EditorApi::string($request, 'email');
        $format = mb_strtolower(trim(EditorApi::string($request, 'format', default: 'json')));

        try {
            $content = $this->gdpr->exportByEmail($email, $format);
            $hash = GdprService::emailHash($email);
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        $contentType = 'json' === $format ? 'application/json' : 'text/csv; charset=utf-8';

        return new Ok($content)
            ->addHeader('Content-Type', $contentType)
            ->addHeader('Content-Disposition', "attachment; filename=\"gdpr-{$hash}.{$format}\"")
            ->addHeader('Cache-Control', 'private, no-store');
    }

    /** Permanently erases all matching submissions for an e-mail address across all forms (admins only). */
    #[Post('/_lapis/api/gdpr/erase')]
    public function gdprErase(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $email = EditorApi::string($request, 'email');

        try {
            $result = $this->gdpr->eraseByEmail($email);
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        return new Json([
            'ok' => true,
            'deleted' => $result['deleted'],
            'forms' => $result['forms'],
        ]);
    }
}
