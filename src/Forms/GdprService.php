<?php

declare(strict_types=1);

namespace Lapis\Forms;

use InvalidArgumentException;
use Lapis\Audit\AuditLog;
use Lapis\Auth\User;
use Lapis\Database\Db;
use Tempest\Container\Singleton;

use function array_chunk;
use function array_fill;
use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function explode;
use function filter_var;
use function fopen;
use function fputcsv;
use function fwrite;
use function gmdate;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strtolower;
use function mb_substr;
use function preg_match;
use function rewind;
use function stream_get_contents;
use function substr;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;
use function trim;

use const FILTER_VALIDATE_EMAIL;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * GDPR lookup, export (JSON/CSV) and erasure across all form submissions by e-mail address.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods GDPR lookup, JSON/CSV export with formula neutralization, and audited erasure across form_submissions.
final readonly class GdprService
{
    /** The database and the audit log. */
    public function __construct(
        private Db $db,
        private AuditLog $log,
    ) {}

    /**
     * Trims, lowercases and validates an e-mail address.
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeEmail(string $email): string
    {
        $normalized = mb_strtolower(trim($email));

        if ('' === $normalized || false === filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException(translate('lapis.common.enter_valid_e_mail_address'));
        }

        return $normalized;
    }

    /**
     * Short deterministic hash of an e-mail address for export filenames (no PII in filenames).
     *
     * @throws InvalidArgumentException
     */
    public static function emailHash(string $email): string
    {
        return substr(hash('sha256', self::normalizeEmail($email)), offset: 0, length: 12);
    }

    /**
     * Finds all form submissions across all forms that contain the given e-mail address
     * in any decoded JSON field (case-insensitive exact match after trimming).
     *
     * @return list<array{id: int, form: string, created_at: string, ip: ?string, data: array<array-key, mixed>}>
     *
     * @throws InvalidArgumentException
     */
    public function findByEmail(string $email): array
    {
        $normalized = self::normalizeEmail($email);

        /** @var list<array{id: int|string, form: string, data: string, created_at: string}> $rows */
        $rows = $this->db->all('SELECT id, form, data, created_at FROM form_submissions ORDER BY id DESC');
        $matches = [];

        foreach ($rows as $row) {
            $data = self::decodeData($row['data']);

            if (! self::matchesEmail($data, $normalized)) {
                continue;
            }

            $matches[] = [
                'id' => (int) $row['id'],
                'form' => $row['form'],
                'created_at' => $row['created_at'],
                'ip' => null,
                'data' => $data,
            ];
        }

        return $matches;
    }

    /**
     * Exports all matching submissions for an e-mail address as pretty JSON or spreadsheet CSV
     * (UTF-8 BOM, semicolon delimiter, formula-injection neutralized).
     *
     * @throws InvalidArgumentException
     */
    public function exportByEmail(string $email, string $format = 'json'): string
    {
        $normalized = self::normalizeEmail($email);
        $format = mb_strtolower(trim($format));

        if (! in_array($format, ['json', 'csv'], strict: true)) {
            throw new InvalidArgumentException(translate('lapis.common.choose_one_options'));
        }

        $matches = $this->findByEmail($normalized);

        if ('json' === $format) {
            return (string) json_encode(
                [
                    'email' => $normalized,
                    'exported_at' => gmdate('Y-m-d\TH:i:s\Z', now()->getTimestamp()->getSeconds()),
                    'count' => count($matches),
                    'submissions' => $matches,
                ],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        }

        return self::buildCsv($matches);
    }

    /**
     * Permanently deletes all matching submissions across all forms and records a single audit log entry.
     *
     * @return array{deleted: int, forms: array<string, int>}
     *
     * @throws InvalidArgumentException
     */
    public function eraseByEmail(string $email, ?User $actor = null): array
    {
        $normalized = self::normalizeEmail($email);
        $matches = $this->findByEmail($normalized);
        $forms = [];
        $ids = [];

        foreach ($matches as $item) {
            $ids[] = $item['id'];
            $forms[$item['form']] = ($forms[$item['form']] ?? 0) + 1;
        }

        foreach (array_chunk($ids, length: 200) as $chunk) {
            $placeholders = implode(', ', array_fill(start_index: 0, count: count($chunk), value: '?'));
            $this->db->run("DELETE FROM form_submissions WHERE id IN ({$placeholders})", $chunk);
        }

        $deleted = count($ids);
        $actorId = $actor instanceof User ? (int) $actor->id->value : null;

        $this->log->record(
            action: 'gdpr.erased',
            subject: self::redactEmail($normalized),
            url: null,
            detail: [
                'deleted' => $deleted,
                'forms' => $forms,
                'email_hash' => hash('sha256', $normalized),
            ],
            userId: $actorId,
        );

        return ['deleted' => $deleted, 'forms' => $forms];
    }

    /**
     * @param list<array{id: int, form: string, created_at: string, ip: ?string, data: array<array-key, mixed>}> $matches
     */
    private static function buildCsv(array $matches): string
    {
        $fields = [];

        foreach ($matches as $item) {
            foreach (array_keys($item['data']) as $key) {
                $name = (string) $key;

                if (! array_key_exists($name, $fields)) {
                    $fields[$name] = true;
                }
            }
        }

        $fieldNames = array_keys($fields);

        $out = fopen('php://temp', mode: 'r+');
        fwrite($out, data: "\xEF\xBB\xBF");
        fputcsv(
            $out,
            [
                'ID',
                translate('lapis.forms.form'),
                translate('lapis.forms.submitted_utc'),
                ...array_map(self::neutralize(...), $fieldNames),
            ],
            separator: ';',
            enclosure: '"',
            escape: '',
        );

        foreach ($matches as $item) {
            $cells = array_map(
                static fn (string $field): string => self::neutralize(self::formatCell($item['data'][$field] ?? '')),
                $fieldNames,
            );

            fputcsv(
                $out,
                [
                    (string) $item['id'],
                    self::neutralize($item['form']),
                    $item['created_at'],
                    ...$cells,
                ],
                separator: ';',
                enclosure: '"',
                escape: '',
            );
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** Neutralizes spreadsheet formula triggers (=, +, -, @, tab, CR) in a CSV cell. */
    private static function neutralize(string $value): string
    {
        $formula = 1 === preg_match('/^[=+\-@\t\r]/', $value);

        return $formula ? "'{$value}" : $value;
    }

    /** Formats a decoded submission value for a CSV cell. */
    private static function formatCell(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? translate('lapis.common.yes') : translate('lapis.common.no');
        }

        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<array-key, mixed> */
    private static function decodeData(string $json): array
    {
        /** @var mixed $data */
        $data = json_decode($json, associative: true);

        return is_array($data) ? $data : [];
    }

    /**
     * @pure
     *
     * @param array<array-key, mixed> $data
     */
    private static function matchesEmail(array $data, string $normalized): bool
    {
        foreach (array_keys($data) as $key) {
            if (is_string($data[$key] ?? null) && mb_strtolower(trim($data[$key])) === $normalized) {
                return true;
            }

            if (is_array($data[$key] ?? null) && self::matchesEmail($data[$key], $normalized)) {
                return true;
            }
        }

        return false;
    }

    /** Masks the local part of an e-mail address so erased PII is not kept in the audit log. */
    private static function redactEmail(string $normalized): string
    {
        $parts = explode('@', $normalized, limit: 2);
        $prefix = mb_substr($parts[0], start: 0, length: 1);
        $domain = $parts[1] ?? '';

        return "{$prefix}***@{$domain}";
    }
}
