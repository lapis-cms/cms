<?php

declare(strict_types=1);

namespace Lapis\Mcp\Tools;

use Lapis\Audit\AuditLog;
use Lapis\Data\Column;
use Lapis\Data\DataRegistry;
use Lapis\Data\Records;
use Lapis\Data\Table;
use Lapis\Database\Db;
use Lapis\Forms\FormField;
use Lapis\Forms\FormRegistry;
use Lapis\Forms\Submissions;
use Lapis\Http\PageCache;
use Lapis\Mcp\McpArgs;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpException;
use Lapis\Mcp\McpTool;
use Lapis\Sections\SectionRegistry;
use Tempest\Container\Container;
use Throwable;

use function array_map;
use function count;
use function is_scalar;
use function is_string;

/**
 * Built-in MCP tools for inspecting sections, data tables, querying/mutating
 * data records, inspecting forms, and reading form submissions.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,too-many-methods cohesive section, data-table, and form MCP tool provider.
final readonly class SchemaTools
{
    /** Autowired schema, section, data, and form services. */
    // @mago-expect lint:excessive-parameter-list autowired services for schema/data/form MCP tools.
    public function __construct(
        private SectionRegistry $sections,
        private DataRegistry $data,
        private FormRegistry $forms,
        private Submissions $submissions,
        private Container $container,
        private PageCache $cache,
        private AuditLog $audit,
    ) {}

    /** @return list<McpTool> */
    public function tools(): array
    {
        return [...$this->readTools(), ...$this->writeTools()];
    }

    /** @return list<McpTool> */
    private function readTools(): array
    {
        return [
            new McpTool(
                name: 'sections_list',
                description: 'Lists every available <x-sections> section type in components/sections/ with its label, description, category, icon, and file path.',
                properties: [],
                required: [],
                handler: $this->sectionsPayload(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'data_tables',
                description: 'Lists all declared data tables and their columns (types, labels, required flags, options).',
                properties: [],
                required: [],
                handler: $this->tablesPayload(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'data_query',
                description: 'Queries records from a data table with optional search, filters, eager-loaded references, sorting, and pagination.',
                properties: [
                    'table' => ['type' => 'string', 'description' => 'Data table name (from data_tables).'],
                    'search' => ['type' => 'string', 'description' => 'Optional full-text filter across text columns.'],
                    'filters' => ['type' => 'object', 'description' => 'Optional column => value filter map.'],
                    'with' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional Reference column names to eager-load.'],
                    'order_by' => ['type' => 'string', 'description' => 'Optional sort column.'],
                    'direction' => ['type' => 'string', 'description' => 'asc or desc (default asc).'],
                    'limit' => ['type' => 'integer', 'description' => 'Max records (1–200, default 50).'],
                    'offset' => ['type' => 'integer', 'description' => 'Offset for pagination (default 0).'],
                ],
                required: ['table'],
                handler: $this->queryData(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'forms_list',
                description: 'Lists all code-defined and visual Form Builder forms with their fields, steps, and submission counts.',
                properties: [],
                required: [],
                handler: $this->formsPayload(...),
                readOnly: true,
                idempotent: true,
            ),
            new McpTool(
                name: 'submissions_list',
                description: 'Lists recent form submissions for a specific form.',
                properties: [
                    'form' => ['type' => 'string', 'description' => 'Form name (from forms_list).'],
                    'limit' => ['type' => 'integer', 'description' => 'Maximum submissions to return (1–100, default 25).'],
                    'offset' => ['type' => 'integer', 'description' => 'Offset for pagination (default 0).'],
                ],
                required: ['form'],
                handler: $this->listSubmissions(...),
                readOnly: true,
                idempotent: true,
            ),
        ];
    }

    /** @return list<McpTool> */
    private function writeTools(): array
    {
        return [
            new McpTool(
                name: 'data_create',
                description: 'Creates a validated record in a data table and invalidates its cache tag.',
                properties: [
                    'table' => ['type' => 'string', 'description' => 'Data table name.'],
                    'values' => ['type' => 'object', 'description' => 'Column values to insert.'],
                ],
                required: ['table', 'values'],
                handler: $this->createRecord(...),
                readOnly: false,
            ),
            new McpTool(
                name: 'data_update',
                description: 'Updates a validated record in a data table by ID and invalidates its cache tag.',
                properties: [
                    'table' => ['type' => 'string', 'description' => 'Data table name.'],
                    'id' => ['type' => 'integer', 'description' => 'Record ID.'],
                    'values' => ['type' => 'object', 'description' => 'Column values to update.'],
                ],
                required: ['table', 'id', 'values'],
                handler: $this->updateRecord(...),
                readOnly: false,
                idempotent: true,
            ),
            new McpTool(
                name: 'data_delete',
                description: 'Deletes a record from a data table by ID and invalidates its cache tag.',
                properties: [
                    'table' => ['type' => 'string', 'description' => 'Data table name.'],
                    'id' => ['type' => 'integer', 'description' => 'Record ID.'],
                ],
                required: ['table', 'id'],
                handler: $this->deleteRecord(...),
                readOnly: false,
                destructive: true,
            ),
        ];
    }

    /** @return list<array{name: string, label: string, description: string, category: string, icon: string, file: string}> */
    public function listSections(): array
    {
        $items = [];

        foreach ($this->sections->names() as $name) {
            $section = $this->sections->get($name);

            if (null === $section) {
                continue;
            }

            $items[] = [
                'name' => $name,
                'label' => $section->label,
                'description' => $section->description,
                'category' => $section->category,
                'icon' => $section->icon,
                'file' => "components/sections/x-{$name}.view.php",
            ];
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    public function listTables(): array
    {
        $items = [];

        foreach ($this->data->all() as $name => $table) {
            $items[] = self::describeTable($name, $table);
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    public function listForms(): array
    {
        $counts = $this->submissions->counts();
        $items = [];

        foreach ($this->forms->all() as $name => $form) {
            $isCodeDefined = $this->forms->isCodeDefined($name);
            $items[] = [
                'name' => $name,
                'title' => $form->title,
                'source' => $isCodeDefined ? 'file' : 'database',
                'submissions' => $counts[$name] ?? ['total' => 0, 'unread' => 0],
                'steps' => count($form->steps),
                'fields' => array_map(
                    /** @return array<string, mixed> */
                    static fn (FormField $field): array => [
                        'name' => $field->name,
                        'type' => $field->type,
                        'label' => $field->label,
                        'required' => $field->required,
                        'options' => $field->options,
                    ],
                    $form->fields,
                ),
            ];
        }

        return $items;
    }

    /** @return array{sections: list<array{name: string, label: string, description: string, category: string, icon: string, file: string}>} */
    private function sectionsPayload(): array
    {
        return ['sections' => $this->listSections()];
    }

    /** @return array{tables: list<array<string, mixed>>} */
    private function tablesPayload(): array
    {
        return ['tables' => $this->listTables()];
    }

    /** @return array{forms: list<array<string, mixed>>} */
    private function formsPayload(): array
    {
        return ['forms' => $this->listForms()];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on unknown table or invalid query arguments
     */
    private function queryData(array $args): array
    {
        $tableName = McpArgs::requiredString($args, 'table');
        $records = $this->recordsOf($tableName);
        $search = McpArgs::optionalString($args, 'search');

        if (null !== $search && '' !== $search) {
            $records = $records->search($search);
        }

        $filters = McpArgs::map($args, 'filters');

        if ([] !== $filters) {
            $records = $records->filter($filters);
        }

        $with = McpArgs::stringList($args, 'with');

        if ([] !== $with) {
            try {
                $records = $records->with(...$with);
            } catch (Throwable $e) {
                throw McpException::tool($e->getMessage());
            }
        }

        $orderBy = McpArgs::optionalString($args, 'order_by');

        if (null !== $orderBy && '' !== $orderBy) {
            $dirArg = McpArgs::optionalString($args, 'direction');
            $direction = 'desc' === $dirArg ? 'desc' : 'asc';

            try {
                $records = $records->orderBy($orderBy, $direction);
            } catch (Throwable $e) {
                throw McpException::tool($e->getMessage());
            }
        }

        $total = $records->count();
        $rows = $records
            ->limit(McpArgs::int($args, 'limit', default: 50, min: 1, max: 200))
            ->offset(McpArgs::int($args, 'offset', default: 0, min: 0, max: 100_000))
            ->get();

        return ['table' => $tableName, 'total' => $total, 'count' => count($rows), 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on validation or table errors
     */
    private function createRecord(array $args, McpContext $ctx): array
    {
        $tableName = McpArgs::requiredString($args, 'table');
        $values = McpArgs::map($args, 'values');

        try {
            $record = $this->recordsOf($tableName)->create($values);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $idText = is_scalar($record['id'] ?? null) ? (string) $record['id'] : '';
        $this->cache->invalidateTag("data:{$tableName}");
        $this->audit->record('mcp.data_create', "{$tableName} #{$idText}", detail: $ctx->auditDetail(['table' => $tableName, 'id' => $record['id'] ?? null]), userId: $ctx->userId);

        return ['table' => $tableName, 'record' => $record];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on validation or missing record errors
     */
    private function updateRecord(array $args, McpContext $ctx): array
    {
        $tableName = McpArgs::requiredString($args, 'table');
        $id = McpArgs::requiredInt($args, 'id');
        $values = McpArgs::map($args, 'values');

        try {
            $record = $this->recordsOf($tableName)->update($id, $values);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->cache->invalidateTag("data:{$tableName}");
        $this->audit->record('mcp.data_update', "{$tableName} #{$id}", detail: $ctx->auditDetail(['table' => $tableName, 'id' => $id]), userId: $ctx->userId);

        return ['table' => $tableName, 'record' => $record];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on table or delete errors
     */
    private function deleteRecord(array $args, McpContext $ctx): array
    {
        $tableName = McpArgs::requiredString($args, 'table');
        $id = McpArgs::requiredInt($args, 'id');

        try {
            $this->recordsOf($tableName)->delete($id);
        } catch (Throwable $e) {
            throw McpException::tool($e->getMessage());
        }

        $this->cache->invalidateTag("data:{$tableName}");
        $this->audit->record('mcp.data_delete', "{$tableName} #{$id}", detail: $ctx->auditDetail(['table' => $tableName, 'id' => $id]), userId: $ctx->userId);

        return ['table' => $tableName, 'deleted_id' => $id];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on unknown form
     */
    private function listSubmissions(array $args): array
    {
        $name = McpArgs::requiredString($args, 'form');
        $form = $this->forms->get($name);

        if (null === $form) {
            throw McpException::tool("Unknown form '{$name}'.");
        }

        $limit = McpArgs::int($args, 'limit', default: 25, min: 1, max: 100);
        $offset = McpArgs::int($args, 'offset', default: 0, min: 0, max: 100_000);
        $items = $this->submissions->list($name, $limit, $offset);

        return ['form' => $name, 'count' => count($items), 'items' => $items];
    }

    /**
     * Resolves a Records query builder for $tableName or throws a tool error.
     *
     * @throws McpException when the table is not declared
     */
    private function recordsOf(string $tableName): Records
    {
        $table = $this->data->get($tableName);

        if (null === $table) {
            throw McpException::tool("Unknown data table '{$tableName}'.");
        }

        return new Records($table, $this->container->get(Db::class));
    }

    /** @return array<string, mixed> */
    private static function describeTable(string $name, Table $table): array
    {
        return [
            'name' => $name,
            'label' => $table->label,
            'title_column' => $table->title,
            'sortable' => $table->sortable,
            'documents' => $table->documents,
            'columns' => array_map(
                /** @return array<string, mixed> */
                static fn (Column $col): array => [
                    'name' => $col->name,
                    'type' => $col->type,
                    'label' => $col->label,
                    'required' => $col->required,
                    'unique' => $col->unique,
                    'options' => $col->options,
                    'references' => is_string($col->table) ? $col->table : null,
                ],
                $table->columns,
            ),
        ];
    }
}
