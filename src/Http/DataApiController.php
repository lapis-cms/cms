<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Data\Column;
use Lapis\Data\DataRegistry;
use Lapis\Data\DataValidationFailed;
use Lapis\Data\Records;
use Lapis\Data\Table;
use Lapis\Database\Db;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Status;
use Tempest\Http\Upload;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function gmdate;
use function is_scalar;
use function natcasesort;
use function strlen;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;

/** Editor API of the "Data" panel: the records of the site's data tables. */
// @mago-expect lint:cyclomatic-complexity the editor's data table endpoints, one short action per route.
final readonly class DataApiController
{
    /** The biggest CSV the import takes. */
    private const int MAX_IMPORT_BYTES = 5_242_880;

    /** The editor API's checks, the data tables and the database. */
    public function __construct(
        private EditorApi $api,
        private DataRegistry $registry,
        private Db $db,
    ) {}

    /** The data tables with their columns, for the editor. */
    #[Get('/_lapis/api/data')]
    public function tables(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        return new Json(['items' => array_values(array_map(
            /** @return array<string, mixed> */
            fn (Table $table): array => [
                'name' => $table->name,
                'label' => translate($table->label),
                'title' => $table->titleColumn(),
                'sortable' => $table->sortable,
                'columns' => array_values(array_map(
                    /** @return array<string, mixed> */
                    fn (Column $c): array => 'reference' === $c->type ? [...$c->toArray(), 'options' => $this->referenceOptions($c)] : $c->toArray(),
                    $table->columns,
                )),
                'count' => new Records($table, $this->db)->count(),
            ],
            $this->registry->all(),
        ))]);
    }

    /** A page of a table's rows, searched, filtered and sorted. */
    #[Get('/_lapis/api/data/records')]
    public function list(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $records = $this->recordsOf(EditorApi::string($request, 'table'));

        if (null === $records) {
            return EditorApi::error(translate('lapis.http.no_such_data_table'), Status::NOT_FOUND);
        }

        return new Json(
            $records
                ->search(EditorApi::string($request, 'q'))
                ->filter(EditorApi::array($request, 'filter'))
                ->paginate(EditorApi::int($request, 'page', 1), 50)
                ->toArray(),
        );
    }

    /** Creates or updates a row: the row, or the validation errors. */
    #[Post('/_lapis/api/data/save')]
    public function save(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $records = $this->recordsOf((string) ($request->body['table'] ?? ''));
        $values = EditorApi::array($request, 'values');
        $id = null === ($request->body['id'] ?? null) ? null : (int) $request->body['id'];

        if (null === $records) {
            return EditorApi::error(translate('lapis.http.no_such_data_table'), Status::NOT_FOUND);
        }

        try {
            $record = null === $id ? $records->create($values) : $records->update($id, $values);
        } catch (DataValidationFailed $failure) {
            return EditorApi::error($failure->errors['_'] ?? translate('lapis.common.please_check_fields_marked_in'), Status::UNPROCESSABLE_CONTENT, [
                'errors' => $failure->errors,
            ]);
        }

        return new Json(['ok' => true, 'record' => $record]);
    }

    /** Deletes a row. */
    #[Post('/_lapis/api/data/delete')]
    public function delete(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $records = $this->recordsOf((string) ($request->body['table'] ?? ''));

        if (null === $records) {
            return EditorApi::error(translate('lapis.http.no_such_data_table'), Status::NOT_FOUND);
        }

        $records->delete((int) ($request->body['id'] ?? 0));

        return new Json(['ok' => true]);
    }

    /** Saves the order of a sortable table's rows. */
    #[Post('/_lapis/api/data/reorder')]
    public function reorder(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $records = $this->recordsOf((string) ($request->body['table'] ?? ''));

        if (null === $records) {
            return EditorApi::error(translate('lapis.http.no_such_data_table'), Status::NOT_FOUND);
        }

        $records->reorder(array_values(array_filter(EditorApi::array($request, 'ids'), is_int(...))));

        return new Json(['ok' => true]);
    }

    /** A table's rows as CSV (re-importable). */
    #[Get('/_lapis/api/data/export')]
    public function export(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $records = $this->recordsOf((string) ($request->query['table'] ?? ''));

        if (null === $records) {
            return EditorApi::error(translate('lapis.http.no_such_data_table'), Status::NOT_FOUND);
        }

        return new Ok($records->exportCsv())
            ->addHeader('Content-Type', 'text/csv; charset=utf-8')
            ->addHeader('Content-Disposition', 'attachment; filename="' . $records->table->name . '-' . gmdate('Y-m-d', now()->getTimestamp()->getSeconds()) . '.csv"')
            ->addHeader('Cache-Control', 'private, no-store');
    }

    /** Adds the rows of an uploaded CSV file (field "file") or of the CSV request body; all or nothing. */
    #[Post('/_lapis/api/data/import')]
    public function import(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $records = $this->recordsOf((string) ($request->query['table'] ?? $request->body['table'] ?? ''));

        if (null === $records) {
            return EditorApi::error(translate('lapis.http.no_such_data_table'), Status::NOT_FOUND);
        }

        $file = $request->files['file'] ?? null;
        $csv = $file instanceof Upload ? (string) $file->getStream() : (string) $request->raw;

        if ('' === $csv) {
            return EditorApi::error(translate('lapis.http.no_file_was_uploaded'));
        }

        if (strlen($csv) > self::MAX_IMPORT_BYTES) {
            return EditorApi::error(translate('lapis.http.csv_too_large'), Status::CONTENT_TOO_LARGE);
        }

        try {
            $result = $records->importCsv($csv);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        if ([] !== $result['errors']) {
            return EditorApi::error(translate('lapis.http.csv_has_errors'), Status::UNPROCESSABLE_CONTENT, $result);
        }

        return new Json(['ok' => true, ...$result]);
    }

    /**
     * The picker's choices of a reference column: the target's ids and titles.
     *
     * @return array<int, string> id => title
     */
    private function referenceOptions(Column $column): array
    {
        $target = $this->registry->get((string) $column->table);

        if (null === $target) {
            return [];
        }

        $display = $column->display ?? $target->titleColumn();
        $options = [];

        // shortcut: the first 1000 records, fine for editor-sized tables; add a search endpoint for bigger ones.
        /** @var array<array-key, array<string, mixed>> $records */
        $records = array_column(new Records($target, $this->db)->limit(1000)->get(), null, 'id');

        foreach ($records as $id => $record) {
            /** @var mixed $title */
            $title = $record[$display] ?? null;
            $options[(int) $id] = is_scalar($title) && '' !== (string) $title ? (string) $title : "#{$id}";
        }

        natcasesort($options);

        return $options;
    }

    /** The rows of a table, null for an unknown table. */
    private function recordsOf(string $table): ?Records
    {
        $definition = $this->registry->get($table);

        return null === $definition ? null : new Records($definition, $this->db);
    }
}
