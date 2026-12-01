<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Forms\Form;
use Lapis\Forms\FormField;
use Lapis\Forms\FormRegistry;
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
use function gmdate;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;

/** Editor API of the "Submissions" panel. */
final readonly class FormsApiController
{
    /** The editor API's checks, the forms and their submissions. */
    public function __construct(
        private EditorApi $api,
        private FormRegistry $forms,
        private Submissions $submissions,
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
}
