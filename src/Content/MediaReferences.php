<?php

declare(strict_types=1);

namespace Lapis\Content;

use Generator;
use Lapis\Data\Column;
use Lapis\Data\DataRegistry;
use Lapis\Data\Table;
use Lapis\Database\Db;
use Lapis\Validation\ValueType;

use function array_fill;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function in_array;
use function is_scalar;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr;
use function Tempest\Intl\translate;

/**
 * @internal Every place a page can show an uploaded file: blocks (published
 * and draft), settings, page properties (the sharing image), data tables and
 * document collections. The media library asks it where a file is used
 * (before deleting it) and has it rewrite the address when a replacement
 * changes the file's format.
 *
 * Addresses are found in both JSON spellings: "/uploads/…" and "\/uploads\/…"
 * (JSON may escape slashes, and a plugin's or a hand-written value may do so).
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods where a file is used: one query per place a URL can be stored (blocks, settings, data tables, drafts).
final readonly class MediaReferences
{
    /** The database and the data tables (their image columns). */
    public function __construct(
        private Db $db,
        private DataRegistry $data,
    ) {}

    /**
     * How many places show each address, in one pass over every place instead of one search per file.
     * Counts the same places as of() (trashed pages leave out their blocks).
     *
     * shortcut: reads each place's values into memory one table at a time, fine for a site's content, page it if a table gets huge.
     *
     * @param list<string> $urls
     * @return array<string, int> by address
     */
    public function counts(array $urls): array
    {
        $counts = array_fill_keys($urls, value: 0);
        $needles = [];

        foreach ($urls as $url) {
            $needles[$url] = [$url, self::escapedSlashes($url)];
        }

        foreach ($this->texts() as $text) {
            if (! str_contains($text, 'uploads/')) {
                continue;
            }

            foreach ($needles as $url => [$plain, $escaped]) {
                $found = str_contains($text, $plain) || str_contains($text, $escaped);

                if (! $found) {
                    continue;
                }

                $counts[$url] = ($counts[$url] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * One text per place a file can be used (a block, a setting, a page's properties, a record).
     *
     * @return Generator<int, string>
     */
    private function texts(): Generator
    {
        $trashed = array_map(
            /** @param array<string, mixed> $page */
            static fn (array $page): string => 'page:' . (string) ($page['id'] ?? ''),
            $this->db->all('SELECT id FROM pages WHERE deleted_at IS NOT NULL'),
        );

        foreach ($this->db->all('SELECT scope, value, draft FROM blocks') as $block) {
            if (in_array((string) ($block['scope'] ?? ''), $trashed, strict: true)) {
                continue;
            }

            yield (string) ($block['value'] ?? '') . ' ' . (string) ($block['draft'] ?? '');
        }

        foreach ($this->db->all('SELECT value FROM settings') as $setting) {
            yield (string) ($setting['value'] ?? '');
        }

        foreach ($this->db->all('SELECT meta FROM pages WHERE deleted_at IS NULL') as $page) {
            yield (string) ($page['meta'] ?? '');
        }

        foreach ($this->tables() as [$table, $columns]) {
            $name = $table->sqlName();
            $select = $table->documents
                ? "\"data\" FROM \"{$name}\" WHERE \"collection\" = ?"
                : implode(', ', array_map(static fn (string $column): string => "\"{$column}\"", $columns)) . " FROM \"{$name}\"";

            foreach ($this->db->all("SELECT {$select}", $table->documents ? [$table->name] : []) as $record) {
                yield implode(' ', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $record));
            }
        }
    }

    /** @return list<array{kind: string, label: string, url: ?string, draft?: bool}> */
    public function of(string $url): array
    {
        [$like, $likeEscaped] = self::needles($url);

        return [
            ...$this->inBlocks($like),
            ...$this->inSettings($like),
            ...$this->inPages($like, $likeEscaped),
            ...$this->inData($like, $likeEscaped),
        ];
    }

    /** @return list<array{kind: string, label: string, url: ?string, draft: bool}> */
    private function inBlocks(string $like): array
    {
        $usages = [];

        foreach ($this->db->all("SELECT scope, name, value LIKE ? ESCAPE '!' AS live, draft LIKE ? ESCAPE '!' AS draft FROM blocks WHERE value LIKE ? ESCAPE '!' OR draft LIKE ? ESCAPE '!'", [
            $like,
            $like,
            $like,
            $like,
        ]) as $block) {
            $scope = (string) ($block['scope'] ?? '');
            $global = 'global' === $scope;
            $page = str_starts_with($scope, 'page:') ? $this->db->first('SELECT title, path, deleted_at FROM pages WHERE id = ?', [(int) substr($scope, offset: 5)]) : null;

            if (null !== $page && null !== ($page['deleted_at'] ?? null)) {
                continue;
            }

            $usages[] = [
                'kind' => 'block',
                'label' => ($global ? translate('lapis.common.every_page') : (string) ($page['title'] ?? $scope)) . ' · ' . (string) ($block['name'] ?? ''),
                'url' => $global || null === $page ? null : '/' . (string) ($page['path'] ?? ''),
                'draft' => ValueType::yes($block['draft'] ?? null) && ! ValueType::yes($block['live'] ?? null),
            ];
        }

        return $usages;
    }

    /** @return list<array{kind: string, label: string, url: null}> */
    private function inSettings(string $like): array
    {
        return array_map(
            /**
             * @param array<string, mixed> $setting
             * @return array{kind: string, label: string, url: null}
             */
            static fn (array $setting): array => ['kind' => 'setting', 'label' => translate('lapis.content.setting', name: (string) ($setting['key'] ?? '')), 'url' => null],
            $this->db->all("SELECT \"key\" FROM settings WHERE value LIKE ? ESCAPE '!'", [$like]),
        );
    }

    /** @return list<array{kind: string, label: string, url: string}> */
    private function inPages(string $like, string $likeEscaped): array
    {
        return array_map(
            /**
             * @param array<string, mixed> $page
             * @return array{kind: string, label: string, url: string}
             */
            static fn (array $page): array => [
                'kind' => 'page',
                'label' => translate('lapis.content.title_sharing_image', title: (string) ($page['title'] ?? '')),
                'url' => '/' . (string) ($page['path'] ?? ''),
            ],
            $this->db->all("SELECT title, path FROM pages WHERE deleted_at IS NULL AND (meta LIKE ? ESCAPE '!' OR meta LIKE ? ESCAPE '!')", [$like, $likeEscaped]),
        );
    }

    /** @return list<array{kind: string, label: string, url: null}> */
    private function inData(string $like, string $likeEscaped): array
    {
        $usages = [];

        foreach ($this->tables() as [$table, $columns]) {
            [$where, $bindings] = self::condition($table, $columns, $like, $likeEscaped);
            $title = $table->documents ? $this->db->json('"data"', $table->titleColumn()) : "\"{$table->titleColumn()}\"";

            foreach ($this->db->all("SELECT {$title} AS title FROM \"{$table->sqlName()}\" WHERE {$where}", $bindings) as $record) {
                $usages[] = [
                    'kind' => 'data',
                    'label' => translate('lapis.content.data_table_record', table: translate($table->label), record: (string) ($record['title'] ?? '')),
                    'url' => null,
                ];
            }
        }

        return $usages;
    }

    /** Points every reference to $old at $new. */
    public function rewrite(string $old, string $new): void
    {
        $this->db->transaction(function () use ($old, $new): void {
            $places = [
                ['blocks',   'value', ''],
                ['blocks',   'draft', ''],
                ['settings', 'value', ''],
                ['pages',    'meta',  ''],
            ];

            foreach ($this->tables() as [$table, $columns]) {
                foreach ($table->documents ? ['data'] : $columns as $column) {
                    $places[] = [$table->sqlName(), $column, $table->documents ? $table->name : ''];
                }
            }

            foreach ($places as [$sqlTable, $column, $collection]) {
                // Both spellings: as written, and with JSON's escaped slashes.
                foreach ([[$old, $new], [self::escapedSlashes($old), self::escapedSlashes($new)]] as [$from, $to]) {
                    $this->db->run(
                        "UPDATE \"{$sqlTable}\" SET \"{$column}\" = REPLACE(\"{$column}\", ?, ?) WHERE \"{$column}\" LIKE ? ESCAPE '!'"
                        . ('' === $collection ? '' : ' AND "collection" = ?'),
                        [$from, $to, '%' . self::likeEscape($from) . '%', ...('' === $collection ? [] : [$collection])],
                    );
                }
            }
        });
    }

    /**
     * The data tables that exist in the database, with their columns that can hold an address.
     *
     * @return list<array{0: Table, 1: list<string>}>
     */
    private function tables(): array
    {
        $existing = $this->db->tables();
        $tables = [];

        foreach ($this->data->all() as $table) {
            $columns = array_keys(array_filter($table->columns, static fn (Column $column): bool => $column->canHoldAddress()));

            if ([] !== $columns && in_array($table->sqlName(), $existing, strict: true)) {
                $tables[] = [$table, $columns];
            }
        }

        return $tables;
    }

    /**
     * The WHERE of a table's records that mention the address.
     *
     * @param list<string> $columns
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function condition(Table $table, array $columns, string $like, string $likeEscaped): array
    {
        if ($table->documents) {
            return ["\"collection\" = ? AND (\"data\" LIKE ? ESCAPE '!' OR \"data\" LIKE ? ESCAPE '!')", [$table->name, $like, $likeEscaped]];
        }

        return [
            implode(' OR ', array_map(static fn (string $column): string => "\"{$column}\" LIKE ? ESCAPE '!'", $columns)),
            array_fill(0, count($columns), $like),
        ];
    }

    /** @return array{0: string, 1: string} LIKE patterns for the address as written and with escaped slashes */
    private static function needles(string $url): array
    {
        return ['%' . self::likeEscape($url) . '%', '%' . self::likeEscape(self::escapedSlashes($url)) . '%'];
    }

    /** A URL as json_encode writes it by default: slashes escaped. */
    private static function escapedSlashes(string $value): string
    {
        return str_replace('/', replace: '\\/', subject: $value);
    }

    /** A value for LIKE, its wildcards escaped. */
    private static function likeEscape(string $value): string
    {
        return Db::escapeLike($value);
    }
}
