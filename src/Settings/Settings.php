<?php

declare(strict_types=1);

namespace Lapis\Settings;

use Lapis\Database\Db;
use Lapis\Events\SettingsSaved;
use Lapis\LapisConfig;
use Lapis\Plugins\PluginRegistry;
use Tempest\Container\Singleton;

use function array_diff_key;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function json_decode;
use function json_encode;
use function strval;
use function Tempest\EventBus\event;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Global site settings. Available in every view as `$site`:
 *
 *   {{ $site->site_name }}   or   {{ $site->get('site_name', 'fallback') }}
 */
#[Singleton]
final class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $values = null;

    /** The settings' table, the site's configuration and the plugins' fields. */
    public function __construct(
        private readonly Db $db,
        private readonly LapisConfig $config,
        private readonly PluginRegistry $plugins,
    ) {}

    /** @return array<string, Field> the site's own fields, then the plugins' */
    public function fields(): array
    {
        return [...$this->config->settings, ...array_diff_key($this->plugins->settings, $this->config->settings)];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if (null === $this->values) {
            $stored = [];
            /** @var list<array{key: string, value: ?string}> $rows */
            $rows = $this->db->all('SELECT "key", value FROM settings');

            foreach ($rows as $row) {
                /** @var mixed $value */
                $value = json_decode($row['value'] ?? 'null', associative: true);
                $stored[$row['key']] = $value;
            }

            $values = [];

            foreach ($this->fields() as $key => $field) {
                $values[$key] = array_key_exists($key, $stored) ? $stored[$key] : $field->default;
            }

            // Keep values of settings that are not declared (anymore) accessible.
            $this->values = $values + $stored;
        }

        return $this->values;
    }

    /** A setting's value, or the default when it is empty. */
    public function get(string $key, mixed $default = null): mixed
    {
        /** @var mixed $value */
        $value = $this->all()[$key] ?? null;

        return null === $value || '' === $value ? $default : $value;
    }

    /** A setting in a template: {{ $site->site_name }}. */
    public function __get(string $key): mixed
    {
        return $this->get($key);
    }

    /** Whether a setting has a value ($site->x ?? '…' in a template). */
    public function __isset(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * Saves declared settings only; unknown keys are ignored.
     *
     * @param array<array-key, mixed> $input
     */
    public function save(array $input): void
    {
        $now = Db::now();

        $this->db->transaction(function () use ($input, $now): void {
            foreach ($this->fields() as $key => $field) {
                if (! array_key_exists($key, $input)) {
                    continue;
                }

                $this->db->upsert(
                    'settings',
                    ['key' => $key, 'value' => json_encode($field->normalize($input[$key]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => $now],
                    ['key'],
                    ['value', 'updated_at'],
                );
            }
        });

        $this->values = null;
        event(new SettingsSaved(array_values(array_intersect(array_map(strval(...), array_keys($input)), array_keys($this->fields())))));
    }
}
