<?php

declare(strict_types=1);

namespace Lapis;

use Lapis\Settings\Field;

use function is_file;
use function Tempest\env;

/**
 * Project level configuration, returned from `lapis.config.php` in the project root.
 */
final class LapisConfig
{
    /** An image size that is no ImageSize is a bug in lapis.config.php (SiteCodeWasInvalid). */
    // @mago-expect lint:excessive-parameter-list the site's configuration, written with named arguments in lapis.config.php: every option has a default.
    public function __construct(
        /** Language of the site (used for <html lang> and the editor UI). */
        public string $locale = 'en',

        /**
         * Global settings editable from the toolbar.
         * @var array<string, Field>
         */
        public array $settings = [],

        /**
         * Human readable names of page types. Types are also discovered from
         * template file names (`[slug].post.php`, `_types/post.php`).
         * @var array<string, string>
         */
        public array $pageTypes = ['page' => 'Page'],

        /** Serve rendered pages from storage/cache/pages for anonymous visitors. */
        public ?bool $pageCache = null,

        /** Session lifetime for logged in editors. */
        public int $sessionDays = 14,

        /** Max upload size in megabytes. */
        public int $maxUploadMb = 16,

        /**
         * Allowed upload extensions.
         * @var list<string>
         */
        public array $uploadExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'pdf'],

        /**
         * Installed plugins are on by default; switch one off by name:
         * ['opening-hours' => false]. See `./lapis plugins`.
         * @var array<string, bool>
         */
        public array $plugins = [],

        /** How many automatic backups (`./lapis backup`, `backup:daily`) to keep. */
        public int $backupKeep = 14,

        /** Days the audit log (who published or changed what) is kept. */
        public int $auditLogDays = 365,

        /**
         * Named image sizes for <x-block type="image" size="portrait">:
         * ['portrait' => new ImageSize(440, 528, fit: 'cover', quality: 82)]
         * @var array<string, Media\ImageSize>
         */
        public array $imageSizes = [],

        /** Images without a size are still re-encoded (no metadata), at most this wide. */
        public int $imageMaxWidth = 2000,

        /** Uploaded originals bigger than this (either side, px) are scaled down on upload. 0 = never. */
        public int $uploadMaxDimension = 6000,

        /** Structured data for the home page, filled from the settings: new SchemaOrg(type: 'LocalBusiness'). */
        public Seo\SchemaOrg $schema = new Seo\SchemaOrg(),

        /**
         * Page types that are articles (BlogPosting, og:type article).
         * @var list<string>
         */
        public array $articleTypes = ['post'],

        /**
         * robots.txt lines added after the defaults; outside production robots.txt always disallows everything.
         * @var list<string>
         */
        public array $robots = [],

        /** Colors of the automatic sharing image (pages without their own): new OgImageStyle(…); false: none. */
        public Seo\OgImageStyle|false $ogImage = new Seo\OgImageStyle(),

        /** Ping search engines (IndexNow) after publishing; only in production with an https BASE_URI. */
        public bool $indexNow = true,

        /** A captcha for forms (optional): Turnstile::fromEnv(), HCaptcha::fromEnv(), ReCaptcha::fromEnv(version: 3), FriendlyCaptcha::fromEnv(). */
        public ?Forms\Captcha $captcha = null,
    ) {
        // Checked: lapis.config.php is the site's code, not typed by anything.
        /** @var mixed $size */
        foreach ($imageSizes as $name => $size) {
            if (! $size instanceof Media\ImageSize) {
                throw new SiteCodeWasInvalid("lapis.config.php imageSizes['{$name}']: use new ImageSize(width, height, fit: 'cover') (Lapis\\Media\\ImageSize).");
            }
        }
    }

    /** Whether guests get pages from the page cache: pageCache, or else in production. */
    public function pageCacheEnabled(): bool
    {
        if (null !== $this->pageCache) {
            return $this->pageCache;
        }

        return env('ENVIRONMENT', default: 'local') === 'production';
    }

    /**
     * The site's lapis.config.php, or the defaults without one. One that
     * returns something else is a bug in it (SiteCodeWasInvalid).
     */
    public static function load(Paths $paths): self
    {
        $file = $paths->root('lapis.config.php');
        $given = is_file($file);

        return $given ? self::checked(require $file) : new self();
    }

    /** The file's result, which must be a LapisConfig. */
    private static function checked(mixed $config): self
    {
        return $config instanceof self ? $config : throw new SiteCodeWasInvalid('lapis.config.php must return an instance of ' . self::class);
    }
}
