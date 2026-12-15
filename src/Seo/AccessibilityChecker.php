<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Dom\Element;
use Dom\HTMLDocument;
use Lapis\Settings\Fields\Color;
use Lapis\Settings\Settings;
use Tempest\Container\Singleton;

use function array_key_exists;
use function count;
use function in_array;
use function is_string;
use function mb_substr;
use function number_format;
use function preg_match;
use function sprintf;
use function str_contains;
use function strtolower;
use function Tempest\Intl\translate;
use function trim;

use const LIBXML_NOERROR;

/**
 * Server-side HTML accessibility analyzer for the editor's page checks panel.
 *
 * @api
 */
#[Singleton]
// @mago-expect lint:too-many-methods,cyclomatic-complexity,kan-defect seven independent WCAG page checks with small focused helpers.
final readonly class AccessibilityChecker
{
    /** Input types that do not require an associated label. */
    private const array EXCLUDED_INPUT_TYPES = ['hidden', 'submit', 'button', 'reset', 'image'];

    /** Setting key fragments that represent a page background color. */
    private const array BACKGROUND_COLOR_KEYS = ['background', 'bg', 'surface'];

    /** Setting key fragments that represent a foreground or text color. */
    private const array FOREGROUND_COLOR_KEYS = ['color', 'text', 'foreground', 'ink', 'primary', 'accent'];

    /** The global site settings (used to inspect Color fields for contrast). */
    public function __construct(
        private Settings $settings,
    ) {}

    /**
     * Analyzes an HTML document for common WCAG accessibility issues.
     *
     * @param array<string, string>|null $siteColors optional override of site Color settings (key => color); null reads Color fields from Settings
     * @return list<array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}>
     */
    public function analyze(string $html, ?array $siteColors = null): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $colors = $siteColors ?? $this->siteColors();

        return [
            $this->checkHtmlLang($document),
            $this->checkImages($document),
            $this->checkHeadings($document),
            $this->checkInteractive($document),
            $this->checkFormLabels($document),
            $this->checkContrast($document, $colors),
            $this->checkLandmarks($document),
        ];
    }

    /**
     * Checks that `<html lang="...">` is present and non-empty.
     *
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private function checkHtmlLang(HTMLDocument $document): array
    {
        $htmlElement = $document->documentElement;
        $lang = $htmlElement instanceof Element ? trim($htmlElement->getAttribute('lang') ?? '') : '';

        if ('' !== $lang) {
            return self::result('html-lang', 'ok', translate('lapis.a11y.html_lang_ok', lang: $lang));
        }

        return self::result('html-lang', 'bad', translate('lapis.a11y.html_lang_missing'), translate('lapis.a11y.html_lang_hint'));
    }

    /**
     * Checks `<img>` elements for missing `alt` attributes and filename-like `alt` text.
     * Note: `alt=""` on decorative images is valid and passes.
     *
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private function checkImages(HTMLDocument $document): array
    {
        $missing = 0;
        $filenames = [];

        foreach ($document->querySelectorAll('img') as $node) {
            if (! $node instanceof Element) {
                continue;
            }

            $inEditor = self::inEditor($node);

            if ($inEditor) {
                continue;
            }

            $hasAlt = $node->hasAttribute('alt');

            if (! $hasAlt) {
                $missing++;

                continue;
            }

            $alt = trim($node->getAttribute('alt') ?? '');
            $filenameLike = '' !== $alt && self::looksLikeFilename($alt);

            if ($filenameLike) {
                $filenames[] = mb_substr($alt, start: 0, length: 60);
            }
        }

        if ($missing > 0) {
            return self::result(
                'image-alt',
                'bad',
                translate('lapis.a11y.images_missing_alt', count: $missing),
                translate('lapis.a11y.images_missing_alt_hint'),
                $filenames,
            );
        }

        if ([] !== $filenames) {
            return self::result(
                'image-alt',
                'warn',
                translate('lapis.a11y.images_filename_alt', count: count($filenames)),
                translate('lapis.a11y.images_filename_alt_hint'),
                $filenames,
            );
        }

        return self::result('image-alt', 'ok', translate('lapis.a11y.images_ok'));
    }

    /**
     * Checks heading hierarchy for empty headings and skipped heading levels (e.g. h1 -> h3).
     *
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private function checkHeadings(HTMLDocument $document): array
    {
        $previous = 0;
        $empty = 0;
        $skipped = [];

        foreach ($document->querySelectorAll('h1, h2, h3, h4, h5, h6') as $node) {
            if (! $node instanceof Element) {
                continue;
            }

            $inEditor = self::inEditor($node);

            if ($inEditor) {
                continue;
            }

            $level = (int) $node->tagName[1];
            $text = trim($node->textContent ?? '');
            $hasLabel = '' !== $text || self::hasAccessibleLabel($node);

            if (! $hasLabel) {
                $empty++;
            }

            if ($previous > 0 && $level > ($previous + 1)) {
                $skipped[] = sprintf('h%d -> h%d', $previous, $level);
            }

            $previous = $level;
        }

        if ($empty > 0) {
            return self::result(
                'heading-hierarchy',
                'bad',
                translate('lapis.a11y.headings_empty', count: $empty),
                translate('lapis.a11y.headings_empty_hint'),
                $skipped,
            );
        }

        if ([] !== $skipped) {
            return self::result(
                'heading-hierarchy',
                'warn',
                translate('lapis.a11y.headings_skipped', count: count($skipped)),
                translate('lapis.a11y.headings_skipped_hint'),
                $skipped,
            );
        }

        return self::result('heading-hierarchy', 'ok', translate('lapis.a11y.headings_ok'));
    }

    /**
     * Checks `<a>` and `<button>` elements for an accessible name.
     *
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private function checkInteractive(HTMLDocument $document): array
    {
        $total = 0;

        foreach ($document->querySelectorAll('a, button') as $node) {
            if (! $node instanceof Element) {
                continue;
            }

            $inEditor = self::inEditor($node);

            if ($inEditor) {
                continue;
            }

            $named = self::hasAccessibleName($node);

            if ($named) {
                continue;
            }

            $total++;
        }

        if ($total > 0) {
            return self::result(
                'empty-interactive',
                'bad',
                translate('lapis.a11y.empty_interactive', count: $total),
                translate('lapis.a11y.empty_interactive_hint'),
            );
        }

        return self::result('empty-interactive', 'ok', translate('lapis.a11y.interactive_ok'));
    }

    /**
     * Checks visible form controls (`<input>`, `<select>`, `<textarea>`) for an associated label.
     *
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private function checkFormLabels(HTMLDocument $document): array
    {
        $labelFors = [];

        foreach ($document->querySelectorAll('label[for]') as $label) {
            if (! $label instanceof Element) {
                continue;
            }

            $inEditor = self::inEditor($label);

            if ($inEditor) {
                continue;
            }

            $for = trim($label->getAttribute('for') ?? '');

            if ('' !== $for) {
                $labelFors[$for] = true;
            }
        }

        $unlabelled = 0;

        foreach ($document->querySelectorAll('input, select, textarea') as $node) {
            if (! $node instanceof Element) {
                continue;
            }

            $inEditor = self::inEditor($node);

            if ($inEditor) {
                continue;
            }

            if ('input' === strtolower($node->tagName)) {
                $type = strtolower(trim($node->getAttribute('type') ?? 'text'));

                if (in_array($type, self::EXCLUDED_INPUT_TYPES, strict: true)) {
                    continue;
                }
            }

            $labelled = self::isLabelledControl($node, $labelFors);

            if ($labelled) {
                continue;
            }

            $unlabelled++;
        }

        if ($unlabelled > 0) {
            return self::result(
                'form-labels',
                'bad',
                translate('lapis.a11y.form_labels_missing', count: $unlabelled),
                translate('lapis.a11y.form_labels_hint'),
            );
        }

        return self::result('form-labels', 'ok', translate('lapis.a11y.form_labels_ok'));
    }

    /**
     * Checks inline `style` color/background pairs and site Color settings against WCAG AA 4.5:1.
     *
     * @param array<string, string> $siteColors
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private function checkContrast(HTMLDocument $document, array $siteColors): array
    {
        $failures = [];

        foreach ($document->querySelectorAll('[style]') as $node) {
            if (! $node instanceof Element) {
                continue;
            }

            $inEditor = self::inEditor($node);

            if ($inEditor) {
                continue;
            }

            $pair = Contrast::extractInlinePair($node->getAttribute('style') ?? '');

            if (null === $pair) {
                continue;
            }

            $ratio = Contrast::ratio($pair['foreground'], $pair['background']);

            if (null !== $ratio && $ratio < Contrast::AA_NORMAL) {
                $failures[] = sprintf('%s / %s (%s:1)', $pair['foreground'], $pair['background'], number_format($ratio, decimals: 2));
            }
        }

        foreach ($this->siteColorFailures($siteColors) as $failure) {
            $failures[] = $failure;
        }

        if ([] !== $failures) {
            return self::result(
                'color-contrast',
                'bad',
                translate('lapis.a11y.contrast_low', count: count($failures)),
                translate('lapis.a11y.contrast_low_hint'),
                $failures,
            );
        }

        return self::result('color-contrast', 'ok', translate('lapis.a11y.contrast_ok'));
    }

    /**
     * Checks for the presence of a `<main>` landmark (or `[role="main"]`).
     *
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private function checkLandmarks(HTMLDocument $document): array
    {
        foreach ($document->querySelectorAll('main, [role="main"]') as $node) {
            if (! $node instanceof Element) {
                continue;
            }

            $inEditor = self::inEditor($node);

            if (! $inEditor) {
                return self::result('main-landmark', 'ok', translate('lapis.a11y.main_landmark_ok'));
            }
        }

        return self::result('main-landmark', 'warn', translate('lapis.a11y.main_landmark_missing'), translate('lapis.a11y.main_landmark_hint'));
    }

    /**
     * Reads all Color fields from global site settings.
     *
     * @return array<string, string>
     */
    private function siteColors(): array
    {
        $colors = [];

        foreach ($this->settings->fields() as $key => $field) {
            if (! $field instanceof Color) {
                continue;
            }

            /** @var mixed $value */
            $value = $this->settings->get($key);

            if (is_string($value) && '' !== trim($value)) {
                $colors[$key] = trim($value);
            }
        }

        return $colors;
    }

    /**
     * Checks detectable foreground/background Color setting pairs against WCAG AA 4.5:1.
     *
     * @param array<string, string> $siteColors
     * @return list<string>
     */
    private function siteColorFailures(array $siteColors): array
    {
        $backgrounds = [];
        $foregrounds = [];

        foreach ($siteColors as $key => $value) {
            $lower = strtolower($key);

            if (self::matchesAny($lower, self::BACKGROUND_COLOR_KEYS)) {
                $backgrounds[$key] = $value;

                continue;
            }

            if (self::matchesAny($lower, self::FOREGROUND_COLOR_KEYS)) {
                $foregrounds[$key] = $value;
            }
        }

        $failures = [];

        foreach ($backgrounds as $bgKey => $bgColor) {
            foreach ($foregrounds as $fgKey => $fgColor) {
                $ratio = Contrast::ratio($fgColor, $bgColor);

                if (null !== $ratio && $ratio < Contrast::AA_NORMAL) {
                    $failures[] = sprintf('%s (%s) / %s (%s) (%s:1)', $fgKey, $fgColor, $bgKey, $bgColor, number_format($ratio, decimals: 2));
                }
            }
        }

        return $failures;
    }

    /**
     * Whether a string contains any of the given substrings.
     *
     * @param list<string> $needles
     *
     * @pure
     */
    private static function matchesAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** Whether an element sits inside the injected Lapis editor toolbar. */
    private static function inEditor(Element $element): bool
    {
        return null !== $element->closest('#lapis-editor');
    }

    /** Whether an alt string looks like an unedited camera or image filename. */
    private static function looksLikeFilename(string $alt): bool
    {
        $hasExtension = 1 === preg_match('/\.(jpe?g|png|gif|webp|svg|avif|bmp|tiff?)$/i', $alt);

        if ($hasExtension) {
            return true;
        }

        return 1 === preg_match('/^(img|dsc|dscn|pxl|screenshot|screen[\s_-]?shot|photo|image)[_\-\s]?\d+/i', $alt);
    }

    /** Whether an element has an aria-label, aria-labelledby, or an inner `<img alt="...">`. */
    private static function hasAccessibleLabel(Element $element): bool
    {
        $ariaLabel = trim($element->getAttribute('aria-label') ?? '');
        $ariaLabelledBy = trim($element->getAttribute('aria-labelledby') ?? '');

        if ('' !== $ariaLabel || '' !== $ariaLabelledBy) {
            return true;
        }

        foreach ($element->querySelectorAll('img[alt]') as $img) {
            if (! $img instanceof Element) {
                continue;
            }

            $alt = trim($img->getAttribute('alt') ?? '');

            if ('' !== $alt) {
                return true;
            }
        }

        return false;
    }

    /** Whether a link or button has an accessible name (text, aria-label, aria-labelledby, title, or inner `<img alt>`). */
    private static function hasAccessibleName(Element $element): bool
    {
        $text = trim($element->textContent ?? '');

        if ('' !== $text) {
            return true;
        }

        $title = trim($element->getAttribute('title') ?? '');

        if ('' !== $title) {
            return true;
        }

        return self::hasAccessibleLabel($element);
    }

    /**
     * Whether a form control has an associated label or ARIA label.
     *
     * @param array<string, true> $labelFors
     */
    private static function isLabelledControl(Element $control, array $labelFors): bool
    {
        $ariaLabel = trim($control->getAttribute('aria-label') ?? '');
        $ariaLabelledBy = trim($control->getAttribute('aria-labelledby') ?? '');

        if ('' !== $ariaLabel || '' !== $ariaLabelledBy) {
            return true;
        }

        $wrappingLabel = $control->closest('label');

        if (null !== $wrappingLabel) {
            return true;
        }

        $id = trim($control->getAttribute('id') ?? '');

        return '' !== $id && array_key_exists($id, $labelFors);
    }

    /**
     * Builds a uniform check result payload.
     *
     * @param 'ok'|'warn'|'bad' $status
     * @param list<string> $details
     * @return array{id: string, category: 'accessibility', status: 'ok'|'warn'|'bad', message: string, hint: ?string, details: list<string>}
     */
    private static function result(string $id, string $status, string $message, ?string $hint = null, array $details = []): array
    {
        return [
            'id' => $id,
            'category' => 'accessibility',
            'status' => $status,
            'message' => $message,
            'hint' => $hint,
            'details' => $details,
        ];
    }
}
