<?php

declare(strict_types=1);

namespace Lapis\Settings;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Events\SettingsSaved;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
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
// @mago-expect lint:cyclomatic-complexity,too-many-methods the settings store: per-language reads and writes of the same fields.
final class Settings
{
    /** @var array<string, array<string, mixed>> the values per content language, loaded when first read */
    private array $valuesByLocale = [];

    /** The settings' table, the site's configuration, the plugins' fields and the content language. */
    public function __construct(
        private readonly Db $db,
        private readonly LapisConfig $config,
        private readonly PluginRegistry $plugins,
        private readonly LocaleContext $locales,
    ) {}

    /** @return array<string, Field> the site's own fields, then the plugins' */
    public function fields(): array
    {
        return [...$this->config->settings, ...array_diff_key($this->plugins->settings, $this->config->settings)];
    }

    /**
     * The values in a content language (default: the current one). A translatable setting
     * falls back to the default language's value, then to the field's default.
     *
     * @return array<string, mixed>
     */
    public function all(?string $locale = null): array
    {
        $target = $this->target($locale);

        if (array_key_exists($target, $this->valuesByLocale)) {
            return $this->valuesByLocale[$target];
        }

        $stored = $this->load('SELECT "key", value FROM settings', []);
        $isTranslating = $this->translating($target);
        $translated = $isTranslating ? $this->load('SELECT "key", value FROM setting_translations WHERE locale = ?', [$target]) : [];
        $values = [];

        foreach ($this->fields() as $key => $field) {
            $own = $field->translatable && array_key_exists($key, $translated);

            $values[$key] = match (true) {
                $own => $translated[$key],
                array_key_exists($key, $stored) => $stored[$key],
                default => $field->default,
            };
        }

        // Keep values of settings that are not declared (anymore) accessible.
        return $this->valuesByLocale[$target] = $values + $stored;
    }

    /** A setting's value, or the default when it is empty. */
    public function get(string $key, mixed $default = null, ?string $locale = null): mixed
    {
        /** @var mixed $value */
        $value = $this->all($locale)[$key] ?? null;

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
     * Saves declared settings only; unknown keys are ignored. In a non-default language
     * only translatable settings are saved (an empty value there resumes the fallback).
     *
     * @param array<array-key, mixed> $input
     *
     * @throws InvalidArgumentException the language is not configured
     */
    public function save(array $input, ?string $locale = null): void
    {
        $target = $this->target($locale);

        if (! array_key_exists($target, $this->locales->locales())) {
            throw new InvalidArgumentException("Unknown locale '{$target}'.");
        }

        $translating = $this->translating($target);
        $now = Db::now();

        $this->db->transaction(function () use ($input, $now, $target, $translating): void {
            foreach ($this->fields() as $key => $field) {
                if (! array_key_exists($key, $input)) {
                    continue;
                }

                /** @var mixed $value */
                $value = $field->normalize($input[$key]);

                if (! $translating || ! $field->translatable) {
                    $this->db->upsert('settings', ['key' => $key, 'value' => self::encode($value), 'updated_at' => $now], ['key'], ['value', 'updated_at']);
                    continue;
                }

                if (null === $value || '' === $value) {
                    $this->db->run('DELETE FROM setting_translations WHERE "key" = ? AND locale = ?', [$key, $target]);
                    continue;
                }

                $this->db->upsert(
                    'setting_translations',
                    ['key' => $key, 'locale' => $target, 'value' => self::encode($value), 'updated_at' => $now],
                    ['key', 'locale'],
                    ['value', 'updated_at'],
                );
            }
        });

        $this->valuesByLocale = [];
        event(new SettingsSaved(array_values(array_intersect(array_map(strval(...), array_keys($input)), array_keys($this->fields())))));
    }

    /** @mutation-free */
    private function target(?string $locale): string
    {
        return $locale ?? $this->locales->current();
    }

    /**
     * Whether the language has its own translated values (not the default one, and the site is multilingual).
     *
     * @mutation-free
     */
    private function translating(string $target): bool
    {
        return $this->locales->isMultilingual() && ! $this->locales->isDefault($target);
    }

    /** @pure */
    private static function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<string> $bindings
     *
     * @return array<string, mixed> key => decoded value
     */
    private function load(string $sql, array $bindings): array
    {
        $values = [];
        /** @var list<array{key: string, value: ?string}> $rows */
        $rows = $this->db->all($sql, $bindings);

        foreach ($rows as $row) {
            /** @var mixed $value */
            $value = json_decode($row['value'] ?? 'null', associative: true);
            $values[$row['key']] = $value;
        }

        return $values;
    }
}
