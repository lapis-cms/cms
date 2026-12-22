<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Audit\AuditLog;
use Lapis\Forms\CustomFormRepository;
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
use Tempest\Router\Delete;
use Tempest\Router\Get;
use Tempest\Router\Post;
use Tempest\Router\Put;

use function array_key_exists;
use function array_map;
use function array_values;
use function count;
use function ctype_digit;
use function file_get_contents;
use function gmdate;
use function ksort;
use function mb_strtolower;
use function preg_match;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;
use function trim;

/** Editor API of the "Submissions" panel, visual Form Builder, and admin GDPR lookup/export/erasure endpoints. */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods submissions, file downloads, visual form builder CRUD, and admin GDPR endpoints share the forms API controller.
final readonly class FormsApiController
{
    /** The editor API's checks, the forms, custom forms, their submissions, private uploaded files, GDPR, cache and audit log. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private EditorApi $api,
        private FormRegistry $forms,
        private CustomFormRepository $customForms,
        private Submissions $submissions,
        private SubmissionFiles $files,
        private GdprService $gdpr,
        private PageCache $cache,
        private AuditLog $log,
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

    /** Lists all form definitions (code-defined and custom DB-stored) for the admin Form Builder. */
    #[Get('/_lapis/api/forms/definitions')]
    public function definitions(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $customByName = [];

        foreach ($this->customForms->allRaw() as $record) {
            $customByName[$record['name']] = $record;
        }

        $items = [];

        foreach ($this->forms->all() as $name => $form) {
            $isCode = $this->forms->isCodeDefined($name);

            if (! $isCode && array_key_exists($name, $customByName)) {
                $items[$name] = self::serializeCustomForm($customByName[$name]);

                continue;
            }

            $items[$name] = self::serializeCodeForm($form);
        }

        ksort($items);

        return new Json(['items' => array_values($items)]);
    }

    /** Creates a new custom DB-stored form definition (admins only). */
    #[Post('/_lapis/api/forms/definitions')]
    public function createDefinition(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $name = EditorApi::string($request, 'name');
        $title = EditorApi::string($request, 'title');

        try {
            $slug = CustomFormRepository::validateName($name);
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        $isCode = $this->forms->isCodeDefined($slug);

        if ($isCode) {
            return EditorApi::error(translate('lapis.http.form_name_code_defined', name: $slug), Status::UNPROCESSABLE_CONTENT);
        }

        $exists = $this->customForms->exists($slug);

        if ($exists) {
            return EditorApi::error(translate('lapis.http.form_name_taken', name: $slug), Status::UNPROCESSABLE_CONTENT);
        }

        try {
            $record = $this->customForms->create($slug, $title, self::definitionPayload($request));
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        $this->forms->forget($slug);
        $this->cache->flush();
        $this->log->record('form.created', $record['title'], detail: ['name' => $slug]);

        return new Json(['ok' => true, 'form' => self::serializeCustomForm($record)]);
    }

    /** Updates an existing custom DB-stored form definition (admins only). */
    #[Post('/_lapis/api/forms/definitions/{name}')]
    #[Put('/_lapis/api/forms/definitions/{name}')]
    public function updateDefinition(Request $request, string $name): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $isCode = $this->forms->isCodeDefined($name);

        if ($isCode) {
            return EditorApi::error(translate('lapis.http.form_code_defined_readonly'), Status::UNPROCESSABLE_CONTENT);
        }

        $exists = $this->customForms->exists($name);

        if (! $exists) {
            return EditorApi::error(translate('lapis.http.no_such_form'), Status::NOT_FOUND);
        }

        $title = EditorApi::string($request, 'title');

        try {
            $record = $this->customForms->update($name, $title, self::definitionPayload($request));
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        $this->forms->forget($name);
        $this->cache->flush();
        $this->log->record('form.updated', $record['title'], detail: ['name' => $name]);

        return new Json(['ok' => true, 'form' => self::serializeCustomForm($record)]);
    }

    /** Deletes a custom DB-stored form definition, keeping existing submissions intact (admins only). */
    #[Post('/_lapis/api/forms/definitions/{name}/delete')]
    #[Delete('/_lapis/api/forms/definitions/{name}')]
    public function deleteDefinition(Request $request, string $name): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $isCode = $this->forms->isCodeDefined($name);

        if ($isCode) {
            return EditorApi::error(translate('lapis.http.form_code_defined_readonly'), Status::UNPROCESSABLE_CONTENT);
        }

        $existing = $this->customForms->find($name);

        if (null === $existing) {
            return EditorApi::error(translate('lapis.http.no_such_form'), Status::NOT_FOUND);
        }

        $this->customForms->delete($name);
        $this->forms->forget($name);
        $this->cache->flush();
        $this->log->record('form.deleted', $existing['title'], detail: ['name' => $name]);

        return new Json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private static function definitionPayload(Request $request): array
    {
        return [
            'submit' => EditorApi::input($request, 'submit'),
            'successText' => EditorApi::input($request, 'successText'),
            'notify' => EditorApi::input($request, 'notify'),
            'fields' => EditorApi::array($request, 'fields'),
        ];
    }

    /**
     * @param array{id: int, name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: array<array-key, mixed>, created_at: string, updated_at: string} $record
     * @return array{source: 'custom', id: int, name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: array<array-key, mixed>, created_at: string, updated_at: string}
     */
    private static function serializeCustomForm(array $record): array
    {
        return [
            'source' => 'custom',
            ...$record,
        ];
    }

    /** @return array{source: 'code', name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: list<array<string, mixed>>} */
    private static function serializeCodeForm(Form $form): array
    {
        return [
            'source' => 'code',
            'name' => $form->name,
            'title' => $form->title,
            'submit' => $form->submit,
            'successText' => $form->successText,
            'notify' => $form->notify[0] ?? null,
            'fields' => array_values(array_map(
                /** @return array<string, mixed> */
                static fn (FormField $f): array => [
                    'name' => $f->name,
                    'type' => $f->type,
                    'label' => $f->label,
                    'required' => $f->required,
                    'help' => $f->help,
                    'options' => $f->options,
                    'showWhen' => $f->showWhen,
                ],
                $form->fields,
            )),
        ];
    }
}
