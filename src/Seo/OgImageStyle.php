<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Lapis\SiteCodeWasInvalid;

use function preg_match;

/**
 * Colors of the automatic sharing image (pages without their own image):
 *
 *   ogImage: new OgImageStyle(background: '#f6ecdd', color: '#2b2118', accent: '#9a4a1c')
 *   ogImage: false        // no automatic image
 */
final readonly class OgImageStyle
{
    /** A color that is not #rrggbb is a bug in the site's code (SiteCodeWasInvalid). */
    public function __construct(
        public string $background = '#1d2233',
        public string $color = '#ffffff',
        public string $accent = '#7189ee',
    ) {
        foreach (['background' => $background, 'color' => $color, 'accent' => $accent] as $name => $value) {
            $matched = 1 === preg_match('/^#[0-9a-f]{6}$/i', $value);

            if (! $matched) {
                throw new SiteCodeWasInvalid("OgImageStyle {$name}: a #rrggbb color, got {$value}");
            }
        }
    }
}
