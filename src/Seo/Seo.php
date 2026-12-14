<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Mail\MailStatus;
use Lapis\Settings\Settings;
use Lapis\Support\SafeUrl;
use Lapis\Support\Value;
use Lapis\Validation\ValueType;
use Lapis\View\Cms;
use Tempest\Container\Singleton;

use function array_filter;
use function array_key_exists;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function ltrim;
use function mb_substr;
use function str_replace;
use function str_starts_with;
use function strip_tags;
use function strlen;
use function strtoupper;
use function Tempest\Container\get;
use function Tempest\Intl\translate;
use function trim;
use function ucfirst;

/**
 * What a page tells search engines and social sites: title, description,
 * canonical URL, robots, Open Graph, JSON-LD. Used by <x-seo />.
 *
 * Absolute URLs come from BASE_URI only. Without it they stay relative:
 * building them from the Host header would let anyone poison the page cache.
 *
 * Per-page overrides live in the page's meta (editor: Page → Search engines):
 * seo_title, og_title, og_description, image, canonical, noindex, nofollow, sitemap_exclude.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods a page's head tags: title, description, canonical, Open Graph and JSON-LD, read by the <x-seo> component.
final readonly class Seo
{
    /** Meta keys the editor may set, with their type. */
    public const array META = [
        'seo_title' => 'text',
        'og_title' => 'text',
        'og_description' => 'text',
        'image' => 'url',
        'canonical' => 'url',
        'noindex' => 'bool',
        'nofollow' => 'bool',
        'sitemap_exclude' => 'bool',
        'in_menu' => 'bool',
        'menu_label' => 'text',
    ];

    /** The view helper, the settings, the config, the site's base URL, the pages and the locales. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private Cms $cms,
        private Settings $settings,
        private LapisConfig $config,
        private MailStatus $site,
        private PageRepository $pages,
        private LocaleContext $locales,
    ) {}

    /**
     * Cleans page meta from the editor: known keys, right types; null or '' removes a key.
     *
     * @param array<array-key, mixed> $meta
     * @return array<array-key, mixed>
     */
    public static function cleanMeta(array $meta): array
    {
        $clean = [];

        /** @var mixed $value */
        foreach ($meta as $key => $value) {
            $clean[$key] = match (self::META[$key] ?? null) {
                null => $value, // other features' keys pass through
                'bool' => ValueType::yes($value) ? true : null,
                // '' is no address; '0' is one (?: would drop it)
                'url' => self::nonEmpty(is_string($value) ? SafeUrl::normalize($value) ?? '' : ''),
                default => self::nonEmpty(is_string($value) ? mb_substr(trim(strip_tags($value)), start: 0, length: 300) : ''),
            };
        }

        return $clean;
    }

    /** The text, null if empty. */
    private static function nonEmpty(string $text): ?string
    {
        return '' === $text ? null : $text;
    }

    /** The site's base URL, '' when BASE_URI is not set. */
    public function base(): string
    {
        return $this->site->baseUri();
    }

    /** Absolute URL when BASE_URI is known, otherwise the path as it is. */
    public function absolute(string $url): string
    {
        $base = $this->base();

        return '' !== $base && str_starts_with($url, '/') && ! str_starts_with($url, '//') ? $base . $url : $url;
    }

    /** @return array<string, mixed> everything <x-seo> prints */
    public function forPage(?Page $page, ?string $title = null, ?string $description = null, ?string $image = null): array
    {
        $siteName = Value::text($this->settings->get('site_name', ''));
        $pageTitle = $title ?? self::nonEmpty(Value::text($page?->meta('seo_title'))) ?? $this->cms->title();
        $description ??= self::nonEmpty($page->description ?? '') ?? Value::text($this->settings->get('site_description', ''));
        $image ??= self::nonEmpty(Value::text($page?->meta('image'))) ?? self::nonEmpty(Value::text($this->settings->get('og_image')));
        $ogTitle = self::nonEmpty(Value::text($page?->meta('og_title')));

        // No image of its own: a generated one with the title.
        if (null === $image && false !== $this->config->ogImage) {
            $image = get(OgImage::class)->url($ogTitle ?? self::nonEmpty($page->title ?? '') ?? $siteName, '' === $page?->path ? '' : $siteName);
        }
        $image = self::nonEmpty($image ?? '');
        $url = $page?->url() ?? $this->locales->url('');
        $locale = self::nonEmpty($page->locale ?? '') ?? $this->locales->current();
        $translations = null !== $page && $this->locales->isMultilingual() ? $this->translations($page, $locale) : ['alternates' => [], 'ogLocaleAlternates' => []];

        $robots = array_filter([
            null !== $page && ! $page->isPublished() || ValueType::yes($page?->meta('noindex')) ? 'noindex' : null,
            ValueType::yes($page?->meta('nofollow')) ? 'nofollow' : null,
        ]);

        return [
            'title' => $pageTitle,
            'description' => $description,
            'canonical' => $this->absolute(self::nonEmpty(Value::text($page?->meta('canonical'))) ?? $url),
            'robots' => [] === $robots ? null : implode(', ', $robots),
            'og' => array_filter([
                'og:type' => null !== $page && $this->isArticle($page) ? 'article' : 'website',
                'og:site_name' => self::nonEmpty($siteName),
                'og:title' => $ogTitle ?? $pageTitle,
                'og:description' => self::nonEmpty(Value::text($page?->meta('og_description'))) ?? self::nonEmpty($description),
                'og:url' => $this->absolute($url),
                'og:image' => null === $image ? null : $this->absolute($this->ogImage($image)),
                'og:locale' => self::ogLocale($locale),
            ]),
            ...$translations,
            'twitter:card' => null === $image ? 'summary' : 'summary_large_image',
            'jsonLd' => $this->jsonLd($page, $pageTitle, $description, $image),
        ];
    }

    /** og:locale format: en -> en_US, hu -> hu_HU, pt-br -> pt_BR. */
    private static function ogLocale(string $locale): string
    {
        $parts = explode('_', str_replace('-', replace: '_', subject: $locale), limit: 2);
        $region = $parts[1] ?? null;

        return match (true) {
            null !== $region => "{$parts[0]}_" . strtoupper($region),
            'en' === $parts[0] => 'en_US',
            strlen($parts[0]) === 2 => $parts[0] . '_' . strtoupper($parts[0]),
            default => $parts[0],
        };
    }

    /**
     * hreflang links (published translations only, plus x-default) and the other og:locale values.
     *
     * @return array{alternates: list<array{hreflang: string, href: string}>, ogLocaleAlternates: list<string>}
     */
    private function translations(Page $page, string $locale): array
    {
        if (! $this->config->linkTranslations && '' !== $page->path) {
            return ['alternates' => [], 'ogLocaleAlternates' => []];
        }
        $stored = $this->pages->translations($page);
        $default = $this->locales->default();
        $links = [];
        $others = [];
        $x = null;

        foreach ($this->cms->alternates($page) as $alt) {
            // Drafts are visible to editors in the switcher, never to search engines.
            $live = $alt['exists'] && ! ($page->exists() && ! ($stored[$alt['locale']] ?? null)?->isPublished());

            if (! $live) {
                continue;
            }

            $href = $this->absolute($alt['url']);
            $links[] = ['hreflang' => $alt['locale'], 'href' => $href];
            $x = $alt['locale'] === $default ? $href : $x;

            if ($alt['locale'] !== $locale) {
                $others[] = self::ogLocale($alt['locale']);
            }
        }

        if ([] === $links) {
            return ['alternates' => [], 'ogLocaleAlternates' => []];
        }

        $links[] = ['hreflang' => 'x-default', 'href' => $x ?? $this->absolute($this->locales->url('', $default))];

        return ['alternates' => $links, 'ogLocaleAlternates' => $others];
    }

    /**
     * Whether the page's type is one of the article types (BlogPosting in JSON-LD).
     *
     * @mutation-free
     */
    public function isArticle(Page $page): bool
    {
        return in_array($page->type, $this->config->articleTypes, strict: true);
    }

    /** Uploaded images become 1200×630 variants, the size social sites expect. */
    private function ogImage(string $image): string
    {
        if (str_starts_with($image, '/uploads/' . OgImage::DIR . '/')) {
            return $image;
        }

        return $this->cms->imageVariant($image, '1200x630')['src'] ?? $image;
    }

    /** @return list<array<string, mixed>> */
    private function jsonLd(?Page $page, string $_title, string $description, ?string $image): array
    {
        $graph = [];
        $home = $this->absolute($this->locales->url(''));
        $siteName = self::nonEmpty(Value::text($this->settings->get('site_name')));

        if (null === $page || '' === $page->path) {
            $graph[] = array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => $siteName,
                'url' => $home,
            ]);

            $organization = $this->organization();

            if (null !== $organization) {
                $graph[] = $organization;
            }
        }

        if (null !== $page && '' !== $page->path) {
            $graph[] = $this->breadcrumbs($page);
        }

        if (null !== $page && $this->isArticle($page)) {
            $graph[] = array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'BlogPosting',
                'headline' => mb_substr($page->title, start: 0, length: 110),
                'description' => self::nonEmpty($description),
                'image' => null === $image ? null : $this->absolute($this->ogImage($image)),
                'datePublished' => null === $page->publishedAt ? null : str_replace(' ', replace: 'T', subject: $page->publishedAt) . 'Z',
                'dateModified' => null === $page->updatedAt ? null : str_replace(' ', replace: 'T', subject: $page->updatedAt) . 'Z',
                'mainEntityOfPage' => $this->absolute($page->url()),
                'publisher' => null === $siteName ? null : ['@type' => 'Organization', 'name' => $siteName],
            ]);
        }

        return $graph;
    }

    /**
     * Organization (or LocalBusiness etc., see LapisConfig::$schema) from the settings.
     *
     * @return array<string, mixed>|null
     */
    private function organization(): ?array
    {
        $schema = $this->config->schema;
        $map = $schema->properties ?? SchemaOrg::DEFAULT_PROPERTIES;
        $data = ['@context' => 'https://schema.org', '@type' => $schema->type, 'url' => $this->absolute($this->locales->url(''))];

        foreach ($map as $property => $setting) {
            $value = trim(Value::text($this->settings->get($setting)));

            if ('' === $value) {
                continue;
            }

            $data[$property] = in_array($property, ['logo', 'image'], strict: true) ? $this->absolute($value) : $value;
        }

        /** @var mixed $value */
        foreach ($schema->extra as $property => $value) {
            $data[$property] = $value;
        }

        return array_key_exists('name', $data) ? $data : null;
    }

    /** @return array<string, mixed> */
    private function breadcrumbs(Page $page): array
    {
        $locale = self::nonEmpty($page->locale) ?? $this->locales->current();
        $items = [['name' => self::nonEmpty(Value::text($this->settings->get('site_name'))) ?? translate('lapis.common.home'), 'url' => $this->locales->url('', $locale)]];
        $path = '';

        foreach (explode('/', $page->path) as $segment) {
            $path = ltrim("{$path}/{$segment}", characters: '/');
            $record = $path === $page->path ? $page : $this->pages->findByPath($path, $locale);
            $items[] = ['name' => self::nonEmpty($record->title ?? '') ?? ucfirst(str_replace('-', replace: ' ', subject: $segment)), 'url' => $this->locales->url($path, $locale)];
        }

        $list = [];

        foreach ($items as $i => $item) {
            $list[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $item['name'], 'item' => $this->absolute($item['url'])];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $list,
        ];
    }
}
