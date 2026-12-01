<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\Support\Html;
use Lapis\Validation\ValueType;
use Tempest\Container\Singleton;
use Tempest\Support\Paginator\PaginatedData;

use function array_filter;
use function array_key_exists;
use function array_values;
use function end;
use function in_array;
use function is_scalar;
use function is_string;
use function range;
use function reset;
use function Tempest\Intl\translate;
use function trim;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal Renders the <x-pagination> component.
 */
// @mago-expect lint:cyclomatic-complexity the <x-pagination> renderer: options, prev/next links and page window with ellipses.
#[Singleton]
final readonly class PaginationRenderer
{
    /** Attributes consumed by the component itself rather than forwarded to <nav>. */
    private const array RESERVED = ['pages', 'param', 'preserve', 'label', 'previous', 'next', 'class', 'aria-label'];

    /** The view helper for building page URLs. */
    public function __construct(
        private Cms $cms,
    ) {}

    /**
     * Renders accessible pagination markup for multi-page results, or '' when
     * everything fits on one page.
     *
     * @param PaginatedData<mixed> $pages
     * @param array<string, mixed> $attributes
     */
    public function render(PaginatedData $pages, array $attributes = []): string
    {
        if ($pages->totalPages <= 1) {
            return '';
        }

        $param = self::nonEmptyString($attributes['param'] ?? null) ?? 'page';
        $preserve = array_key_exists('preserve', $attributes) ? ValueType::yes($attributes['preserve']) : true;
        $label = self::nonEmptyString($attributes['label'] ?? null) ?? self::nonEmptyString($attributes['aria-label'] ?? null) ?? translate('lapis.pagination.label');
        $prevLabel = self::nonEmptyString($attributes['previous'] ?? null) ?? translate('lapis.pagination.previous');
        $nextLabel = self::nonEmptyString($attributes['next'] ?? null) ?? translate('lapis.pagination.next');
        $extraClass = is_string($attributes['class'] ?? null) ? trim($attributes['class']) : '';

        $navAttributes = [
            'class' => 'lapis-pagination' . ('' === $extraClass ? '' : " {$extraClass}"),
            'aria-label' => $label,
            ...array_filter(
                $attributes,
                static fn (mixed $v, string $k): bool => ! in_array($k, self::RESERVED, strict: true) && is_scalar($v),
                ARRAY_FILTER_USE_BOTH,
            ),
        ];

        $prev = $this->step('prev', $pages->hasPrevious ? $pages->previousPage : null, $prevLabel, $param, $preserve);
        $next = $this->step('next', $pages->hasNext ? $pages->nextPage : null, $nextLabel, $param, $preserve);

        $list = '';

        foreach (self::items($pages) as $item) {
            $list .= $this->pageItem($item, $pages->currentPage, $param, $preserve);
        }

        return '<nav' . Html::attributes($navAttributes) . ">{$prev}<ol class=\"lapis-pagination-pages\">{$list}</ol>{$next}</nav>";
    }

    /** Renders the previous or next link, or a disabled span when at an end. */
    private function step(string $direction, ?int $targetPage, string $label, string $param, bool $preserve): string
    {
        $text = Html::e($label);

        if (null === $targetPage) {
            return "<span class=\"lapis-pagination-{$direction}\" aria-disabled=\"true\">{$text}</span>";
        }

        $url = Html::e($this->cms->pageUrl($targetPage, $param, $preserve));

        return "<a class=\"lapis-pagination-{$direction}\" href=\"{$url}\" rel=\"{$direction}\">{$text}</a>";
    }

    /** Renders a single page number link or ellipsis list item. */
    private function pageItem(?int $item, int $currentPage, string $param, bool $preserve): string
    {
        if (null === $item) {
            return '<li><span class="lapis-pagination-ellipsis" aria-hidden="true">&hellip;</span></li>';
        }

        $current = $item === $currentPage ? ' aria-current="page"' : '';
        $url = Html::e($this->cms->pageUrl($item, $param, $preserve));
        $pageLabel = Html::e(translate('lapis.pagination.page_n', page: $item));

        return "<li><a href=\"{$url}\"{$current} aria-label=\"{$pageLabel}\">{$item}</a></li>";
    }

    /**
     * Page numbers with null markers for ellipses when the window skips pages.
     *
     * @param PaginatedData<mixed> $pages
     * @return list<int|null>
     */
    private static function items(PaginatedData $pages): array
    {
        $total = $pages->totalPages;
        $range = [] === $pages->pageRange ? range(1, $total) : array_values($pages->pageRange);
        $first = reset($range);
        $last = end($range);
        $items = [];

        if ($first > 1) {
            $items[] = 1;

            if ($first > 2) {
                $items[] = null;
            }
        }

        foreach ($range as $number) {
            $items[] = $number;
        }

        if ($last < $total) {
            if ($last < ($total - 1)) {
                $items[] = null;
            }

            $items[] = $total;
        }

        return $items;
    }

    /** Trimmed non-empty string, null for anything else. */
    private static function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return '' === $trimmed ? null : $trimmed;
    }
}
