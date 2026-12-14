<?php

declare(strict_types=1);

namespace Lapis\Locale;

use Closure;
use InvalidArgumentException;
use Lapis\Content\BlockRepository;
use Lapis\LapisConfig;
use Tempest\Container\Singleton;
use Tempest\Intl\IntlConfig;
use Tempest\Intl\Locale;

use function array_keys;
use function explode;
use function ltrim;
use function preg_match;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function substr;
use function trim;

/**
 * The content language of the current request. Single-language sites: always
 * the site's locale, and every URL is left as it is.
 *
 * @api For templates, plugins and the site's code.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,too-many-methods per-request locale state, URL prefixing, global scope and Tempest Intl sync.
final class LocaleContext
{
    /** Active content locale for the current request, null until switched (defaults to config->locale). */
    private ?string $current = null;

    /** The site's configuration and Tempest's translator configuration. */
    public function __construct(
        private readonly LapisConfig $config,
        private readonly IntlConfig $intl,
    ) {}

    /**
     * The language content is read and written in now.
     *
     * @mutation-free
     */
    public function current(): string
    {
        return $this->current ?? $this->config->locale;
    }

    /**
     * The site's own language: `locale` in lapis.config.php.
     *
     * @mutation-free
     */
    public function default(): string
    {
        return $this->config->locale;
    }

    /**
     * Whether the language (default: the current one) is the default.
     *
     * @mutation-free
     */
    public function isDefault(?string $locale = null): bool
    {
        return ($locale ?? $this->current()) === $this->config->locale;
    }

    /**
     * Whether the site has more than one content language.
     *
     * @mutation-free
     */
    public function isMultilingual(): bool
    {
        return $this->config->isMultilingual();
    }

    /**
     * @return non-empty-array<string, string> the content languages as code => display name
     *
     * @mutation-free
     */
    public function locales(): array
    {
        return $this->config->activeLocales();
    }

    /**
     * Make another language the current one and sync Tempest's IntlConfig so translate() matches.
     *
     * @throws InvalidArgumentException when the locale is not configured
     */
    public function switch(string $locale): void
    {
        if (! $this->config->hasLocale($locale)) {
            throw new InvalidArgumentException("Unknown locale '{$locale}'.");
        }

        $this->current = $locale;
        $this->intl->currentLocale = self::toTempestLocale($locale);
    }

    /**
     * The URL path in the language (default: the current one): about -> /en/about.
     * External URLs and fragments are returned unchanged; query strings and fragments are preserved.
     *
     * @throws InvalidArgumentException when the locale is not configured
     */
    public function url(string $path, ?string $locale = null): string
    {
        $target = $locale ?? $this->current();

        if (! $this->config->hasLocale($target)) {
            throw new InvalidArgumentException("Unknown locale '{$target}'.");
        }

        $hasScheme = 1 === preg_match('#^[a-z][a-z0-9+.-]*:#i', $path);
        $isExternal = str_starts_with($path, '#') || str_starts_with($path, '//') || $hasScheme;

        if ($isExternal) {
            return $path;
        }

        $suffix = '';
        $clean = $path;

        foreach (['#', '?'] as $marker) {
            $parts = explode($marker, $clean, limit: 2);
            $rest = $parts[1] ?? null;

            if (null === $rest) {
                continue;
            }

            $clean = $parts[0];
            $suffix = "{$marker}{$rest}{$suffix}";
        }

        $trimmed = trim($clean, characters: '/');
        $needsPrefix = $this->isMultilingual() && (! $this->isDefault($target) || $this->config->prefixDefaultLocale);

        if (! $needsPrefix) {
            return "/{$trimmed}{$suffix}";
        }

        $prefixed = '' === $trimmed ? "/{$target}" : "/{$target}/{$trimmed}";

        return $prefixed . $suffix;
    }

    /**
     * Splits a leading locale segment from an incoming request path.
     *
     * @return array{locale: string, path: string, prefixed: bool}
     *
     * @mutation-free
     */
    public function stripPrefix(string $path): array
    {
        $trimmed = trim($path, characters: '/');

        if (! $this->isMultilingual() || '' === $trimmed) {
            return ['locale' => $this->config->locale, 'path' => $trimmed, 'prefixed' => false];
        }

        foreach (array_keys($this->locales()) as $locale) {
            if ($trimmed === $locale) {
                return ['locale' => $locale, 'path' => '', 'prefixed' => true];
            }

            if (str_starts_with($trimmed, "{$locale}/")) {
                return ['locale' => $locale, 'path' => ltrim(substr($trimmed, offset: strlen($locale)), characters: '/'), 'prefixed' => true];
            }
        }

        return ['locale' => $this->config->locale, 'path' => $trimmed, 'prefixed' => false];
    }

    /**
     * The block scope of the global blocks: 'global' in the default language, 'global:en' elsewhere.
     *
     * @throws InvalidArgumentException when the locale is not configured
     */
    public function globalScope(?string $locale = null): string
    {
        $target = $locale ?? $this->current();

        if (! $this->config->hasLocale($target)) {
            throw new InvalidArgumentException("Unknown locale '{$target}'.");
        }

        return ! $this->isMultilingual() || $this->isDefault($target) ? BlockRepository::GLOBAL : "global:{$target}";
    }

    /**
     * Run the callback in another language, then go back (also when it throws).
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     *
     * @throws InvalidArgumentException when the locale is not configured
     */
    public function runInLocale(string $locale, Closure $callback): mixed
    {
        $previousLocale = $this->current;
        $previousIntl = $this->intl->currentLocale;
        $this->switch($locale);

        try {
            return $callback();
        } finally {
            $this->current = $previousLocale;
            $this->intl->currentLocale = $previousIntl;
        }
    }

    /**
     * Tempest's Locale for a code: pt-br -> pt_BR, primary language fallback, else English.
     *
     * @pure
     */
    public static function toTempestLocale(string $locale): Locale
    {
        $normalized = str_replace('-', replace: '_', subject: $locale);

        $parts = explode('_', $normalized, limit: 2);
        $region = $parts[1] ?? null;

        if (null !== $region) {
            $normalized = "{$parts[0]}_" . strtoupper($region);
        }

        return Locale::tryFrom($normalized) ?? Locale::tryFrom(substr($normalized, offset: 0, length: 2)) ?? Locale::ENGLISH;
    }
}
