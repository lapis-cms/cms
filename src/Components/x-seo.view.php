<?php
/**
 * Everything search engines and social sites read about the page:
 * <title>, description, canonical, robots, Open Graph, Twitter, JSON-LD.
 *
 *   <x-seo />   or   <x-seo title="Custom" description="…" image="/uploads/x.jpg" />
 *
 * Per page: editor → Page → Search engines. See Lapis\Seo\Seo.
 */

use function Lapis\cms;

// Only real attributes: Tempest also exposes the page's variables (a $title in the page would win otherwise).
$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }
$__seo = \Tempest\Container\get(\Lapis\Seo\Seo::class)->forPage(cms()->page, $__attributes['title'] ?? null, $__attributes['description'] ?? null, $__attributes['image'] ?? null);
$__json = static fn (array $data) => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<title>{{ $__seo['title'] }}</title>
<meta name="description" :if="$__seo['description']" :content="$__seo['description']">
<link rel="canonical" :href="$__seo['canonical']">
<meta name="robots" :if="$__seo['robots']" :content="$__seo['robots']">
<meta :foreach="$__seo['og'] as $__property => $__content" :property="$__property" :content="$__content">
<meta :foreach="$__seo['ogLocaleAlternates'] as $__ogAlt" property="og:locale:alternate" :content="$__ogAlt">
<link :foreach="$__seo['alternates'] as $__alt" rel="alternate" :hreflang="$__alt['hreflang']" :href="$__alt['href']">
<meta name="twitter:card" :content="$__seo['twitter:card']">
<?php foreach ($__seo['jsonLd'] as $__data): ?>
<script type="application/ld+json">{!! $__json($__data) !!}</script>
<?php endforeach; ?>
