<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Database\Db;
use Tempest\Container\Singleton;

use function array_map;
use function count;
use function fopen;
use function fputcsv;
use function fwrite;
use function gmdate;
use function is_array;
use function is_bool;
use function is_scalar;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function preg_match;
use function rewind;
use function stream_get_contents;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;

use const JSON_UNESCAPED_UNICODE;

/** Stored form submissions (no IP address, no user agent). */
#[Singleton]
// @mago-expect lint:too-many-methods the form_submissions table: store, list, read, delete, prune and CSV export of the same rows.
final readonly class Submissions
{
    /** The database and private submission file storage. */
    public function __construct(
        private Db $db,
        private SubmissionFiles $files,
    ) {}

    /** @param array<string, mixed> $values */
    public function store(string $form, array $values): int
    {
        return $this->db->insert('form_submissions', [
            'form' => $form,
            'data' => json_encode($values, JSON_UNESCAPED_UNICODE),
            'created_at' => Db::now(),
        ]);
    }

    /** @return list<array{id: int, form: string, data: array<array-key, mixed>, created_at: string, read: bool}> newest first */
    public function list(string $form, int $limit = 50, int $offset = 0): array
    {
        /** @var list<array{id: int|string, form: string, data: string, created_at: string, read_at: ?string}> $rows */
        $rows = $this->db->all(
            "SELECT id, form, data, created_at, read_at FROM form_submissions WHERE form = ? ORDER BY id DESC{$this->db->limit(max(1, min($limit, 500)), max(0, $offset))}",
            [$form],
        );

        return array_map(self::row(...), $rows);
    }

    /** @return array<string, array{total: int, unread: int}> */
    public function counts(): array
    {
        $counts = [];

        /** @var list<array{form: string, total: int|string, unread: int|string|null}> $rows */
        $rows = $this->db->all('SELECT form, COUNT(*) AS total, SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) AS unread FROM form_submissions GROUP BY form');

        foreach ($rows as $row) {
            $counts[$row['form']] = ['total' => (int) $row['total'], 'unread' => (int) $row['unread']];
        }

        return $counts;
    }

    // @mago-expect lint:no-boolean-flag-parameter read or unread, as the editor sends it.
    /** Marks a submission read, or unread. */
    public function markRead(int $id, bool $read = true): void
    {
        $this->db->run('UPDATE form_submissions SET read_at = ? WHERE id = ?', [$read ? Db::now() : null, $id]);
    }

    /** @return array{id: int, form: string, data: array<array-key, mixed>, created_at: string, read: bool}|null */
    public function find(string $form, int $id): ?array
    {
        /** @var array{id: int|string, form: string, data: string, created_at: string, read_at: ?string}|null $row */
        $row = $this->db->first(
            'SELECT id, form, data, created_at, read_at FROM form_submissions WHERE form = ? AND id = ?',
            [$form, $id],
        );

        return null === $row ? null : self::row($row);
    }

    /** Deletes a submission and any private files uploaded with it. */
    public function delete(int $id): void
    {
        /** @var array{data: string}|null $row */
        $row = $this->db->first('SELECT data FROM form_submissions WHERE id = ?', [$id]);
        $this->db->run('DELETE FROM form_submissions WHERE id = ?', [$id]);

        if (null !== $row) {
            $this->files->deleteForSubmissionData(self::data($row['data']));
        }
    }

    /** Deletes submissions older than $days and any private files uploaded with them. */
    public function prune(string $form, int $days): int
    {
        $before = gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds() - ($days * 86_400));
        /** @var list<array{data: string}> $rows */
        $rows = $this->db->all('SELECT data FROM form_submissions WHERE form = ? AND created_at < ?', [$form, $before]);
        $this->db->run('DELETE FROM form_submissions WHERE form = ? AND created_at < ?', [$form, $before]);

        foreach ($rows as $row) {
            $this->files->deleteForSubmissionData(self::data($row['data']));
        }

        return count($rows);
    }

    /** CSV for spreadsheets: UTF-8 with BOM, semicolons (what Excel expects in Hungarian locale). */
    public function csv(Form $form): string
    {
        $out = fopen('php://temp', mode: 'r+');
        fwrite($out, data: "\xEF\xBB\xBF");
        fputcsv(
            $out,
            [translate('lapis.forms.submitted_utc'), ...array_map(static fn (FormField $f): string => $f->label, $form->fields)],
            separator: ';',
            enclosure: '"',
            escape: '',
        );
        /** @var list<array{data: string, created_at: string}> $rows */
        $rows = $this->db->all('SELECT data, created_at FROM form_submissions WHERE form = ? ORDER BY id', [$form->name]);

        foreach ($rows as $row) {
            $data = self::data($row['data']);
            $cells = array_map(
                static function (FormField $f) use ($data): string {
                    $value = self::cell($data[$f->name] ?? '');

                    // No formulas in a spreadsheet from visitor input.
                    $formula = 1 === preg_match('/^[=+\-@\t\r]/', $value);

                    return $formula ? "'{$value}" : $value;
                },
                $form->fields,
            );

            fputcsv($out, [$row['created_at'], ...$cells], separator: ';', enclosure: '"', escape: '');
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** A stored value as a spreadsheet cell shows it. */
    private static function cell(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? translate('lapis.common.yes') : translate('lapis.common.no');
        }

        $meta = SubmissionFiles::metadata($value);

        if (null !== $meta) {
            return $meta['original'];
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<array-key, mixed> */
    private static function data(string $json): array
    {
        /** @var mixed $data */
        $data = json_decode($json, associative: true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array{id: int|string, form: string, data: string, created_at: string, read_at: ?string} $row
     * @return array{id: int, form: string, data: array<array-key, mixed>, created_at: string, read: bool}
     */
    private static function row(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'form' => $row['form'],
            'data' => self::data($row['data']),
            'created_at' => $row['created_at'],
            'read' => null !== $row['read_at'],
        ];
    }
}
