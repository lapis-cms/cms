<?php

declare(strict_types=1);

namespace Lapis\Routing;

use function array_key_exists;
use function array_map;
use function array_slice;
use function count;
use function implode;
use function is_scalar;
use function sprintf;
use function str_contains;
use function str_pad;
use function trim;

/**
 * One route derived from a file in /pages.
 *
 *   pages/index.php              → /
 *   pages/contact.php            → /contact              (static)
 *   pages/blog/index.php         → /blog                 (static)
 *   pages/blog/[slug].php        → /blog/{slug}          (needs a page record)
 *   pages/blog/[slug].post.php   → same route, used for pages of type "post"
 *   pages/docs/[...path].php     → /docs/{path…}         (catch-all, needs a page record)
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect a page file's route: matching, building and the template of a type.
final readonly class FileRoute
{
    /** A page file's route: its segments, base template and type variants. */
    public function __construct(
        /** @var list<array{0: 'static'|'param'|'catchall', 1: string}> */
        public array $segments,
        /** Base template; null if only type variants exist. */
        public ?string $file,
        /** @var array<string, string> type => template file */
        public array $variants = [],
    ) {}

    /**
     * Whether every segment is static (no parameter).
     *
     * @mutation-free
     */
    public function isStatic(): bool
    {
        foreach ($this->segments as [$kind]) {
            if ('static' !== $kind) {
                return false;
            }
        }

        return true;
    }

    /** The route as written, e.g. blog/[slug]. */
    public function pattern(): string
    {
        $parts = array_map(
            /** @param array{0: 'static'|'param'|'catchall', 1: string} $s */
            static fn (array $s): string => match ($s[0]) {
                'static' => $s[1],
                'param' => "[{$s[1]}]",
                'catchall' => "[...{$s[1]}]",
            },
            $this->segments,
        );

        return '/' . implode('/', $parts);
    }

    /**
     * The URL path for these parameters (null when one is missing or unsafe).
     *
     * @param array<string, mixed> $params
     */
    public function build(array $params): ?string
    {
        $parts = [];

        foreach ($this->segments as [$kind, $name]) {
            if ('static' === $kind) {
                $parts[] = $name;

                continue;
            }

            /** @var mixed $param */
            $param = $params[$name] ?? null;

            if (! is_scalar($param)) {
                return null;
            }

            $value = trim((string) $param, characters: '/');

            // A [param] is one segment; a [...catchall] may hold several.
            if ('' === $value || str_contains($value, '..') || 'param' === $kind && str_contains($value, '/')) {
                return null;
            }

            $parts[] = $value;
        }

        return implode('/', $parts);
    }

    /** Sort key: static segments first, then params, catch-alls last; longer before shorter. */
    public function rank(): string
    {
        $rank = '';

        foreach ($this->segments as [$kind]) {
            $rank .= match ($kind) {
                'static' => '0',
                'param' => '1',
                'catchall' => '2',
            };
        }

        return sprintf('%s%02d', str_pad($rank, length: 32, pad_string: '0'), 99 - count($this->segments));
    }

    /**
     * @param list<string> $path
     * @return array<string, string>|null Matched parameters
     * @mutation-free
     */
    public function match(array $path): ?array
    {
        $params = [];

        foreach ($this->segments as $index => [$kind, $value]) {
            if ('catchall' === $kind) {
                $rest = array_slice($path, $index);

                if ([] === $rest) {
                    return null;
                }

                $params[$value] = implode('/', $rest);

                return $params;
            }

            if (! array_key_exists($index, $path)) {
                return null;
            }

            if ('static' === $kind && $path[$index] !== $value) {
                return null;
            }

            if ('param' === $kind) {
                $params[$value] = $path[$index];
            }
        }

        return count($path) === count($this->segments) ? $params : null;
    }

    /** The template of a page type, else the base template. */
    public function template(?string $type): ?string
    {
        return (null === $type ? null : $this->variants[$type] ?? null) ?? $this->file;
    }
}
