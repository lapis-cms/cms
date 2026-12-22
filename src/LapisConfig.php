<?php

declare(strict_types=1);

namespace Lapis;

use Lapis\Settings\Field;

use function array_key_exists;
use function count;
use function is_file;
use function is_string;
use function preg_match;
use function Tempest\env;
use function trim;

/**
 * Project level configuration, returned from `lapis.config.php` in the project root.
 */
// @mago-expect lint:cyclomatic-complexity every option of lapis.config.php is checked here, where the site's mistakes are reported.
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

        /**
         * Where backups are copied off the server too (optional): S3Target::fromEnv() (S3, R2, MinIO, B2…),
         * SftpTarget::fromEnv(), or an OffsiteTarget of your own. It keeps backupKeep automatic backups there too.
         */
        public ?Backup\OffsiteTarget $backupOffsite = null,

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

        /**
         * Content languages (`['hu' => 'Magyar', 'en' => 'English']`); `locale` is the default one.
         * Empty: a single-language site.
         *
         * @var array<string, string>
         */
        public array $locales = [],

        /** Give the default language a URL prefix too (/en/about), not only the others (/de/about). */
        public bool $prefixDefaultLocale = false,

        /** Language of the editor UI; null: `locale`. Switching the content language never changes it. */
        public ?string $editorLocale = null,

        /**
         * Match individual pages across languages (translation groups, hreflang pairing, and editor link/unlink UI).
         * False by default: switching languages goes straight to the target language's home page.
         */
        public bool $linkTranslations = false,

        /**
         * Reverse proxies (Nginx, a load balancer, Cloudflare) whose X-Forwarded-For / X-Forwarded-Proto are believed:
         * IPs, IPv4/IPv6 CIDRs ('10.0.0.0/8'), 'private' (the app's own network) or '*' (any peer, e.g. behind a CDN).
         * Null: the comma-separated TRUSTED_PROXIES in .env. None: the connecting address is the client, headers are ignored.
         *
         * @var list<string>|null
         */
        public ?array $trustedProxies = null,

        /** The name authenticator apps list two-factor accounts under; null: the site's name setting, else "Lapis". */
        public ?string $twoFactorIssuer = null,

        /**
         * Error and failed backup notifications (e-mail / webhook): ErrorNotifications::fromEnv()
         * when null (reads ERROR_NOTIFY_TO, ERROR_NOTIFY_WEBHOOK, ERROR_NOTIFY_COOLDOWN from .env),
         * or false to disable.
         */
        public ErrorNotifications|false|null $errorNotifications = null,

        /**
         * IPv4/IPv6 addresses or CIDR ranges allowed to reach the editor and login (`/_lapis/*`).
         * null (or empty): everyone. Default: the comma-separated EDITOR_ALLOWED_IPS.
         *
         * @var list<string>|null
         */
        public ?array $editorAllowedIps = null,

        /** Markdown file (relative to the site root) with the agency's help for editors, shown under Help; null: help.md if it exists. */
        public ?string $editorHelp = null,

        /** Send a security e-mail alert when a user signs in from a previously unseen IP address (when mail is configured). */
        public bool $notifyNewSignInIp = true,

        /**
         * Endpoints that get content, data, form and page events as signed JSON POSTs, retried until delivered:
         * [new Webhook('https://hooks.example.com/lapis', events: ['content.published'], secret: env('WEBHOOK_SECRET'))]
         *
         * @var list<Webhooks\Webhook>
         */
        public array $webhooks = [],

        /** Require an admin to approve editor drafts before they go live (editors submit for review instead of publishing). */
        public bool $requireApproval = false,
    ) {
        $this->editorAllowedIps ??= Http\IpAllowList::fromEnv();

        // Checked: lapis.config.php is the site's code, not typed by anything.
        /** @var mixed $size */
        foreach ($imageSizes as $name => $size) {
            if (! $size instanceof Media\ImageSize) {
                throw new SiteCodeWasInvalid("lapis.config.php imageSizes['{$name}']: use new ImageSize(width, height, fit: 'cover') (Lapis\\Media\\ImageSize).");
            }
        }

        /** @var mixed $webhook */
        foreach ($webhooks as $index => $webhook) {
            if (! $webhook instanceof Webhooks\Webhook) {
                throw new SiteCodeWasInvalid("lapis.config.php webhooks[{$index}]: use new Webhook(url: 'https://…', events: ['content.published']) (Lapis\\Webhooks\\Webhook).");
            }
        }

        $this->validateLocales();
        $this->trustedProxies();
        Http\IpAllowList::validate($this->editorAllowedIps);
    }

    /**
     * The proxies to trust: `trustedProxies`, or else TRUSTED_PROXIES from .env.
     *
     * @return list<string>
     *
     * @throws SiteCodeWasInvalid an entry that is no IP, CIDR, 'private' or '*'
     */
    public function trustedProxies(): array
    {
        return Http\TrustedProxies::parse($this->trustedProxies);
    }

    /**
     * More than one content language.
     *
     * @mutation-free
     */
    public function isMultilingual(): bool
    {
        return count($this->locales) > 1;
    }

    /**
     * The content languages as code => display name: `locales`, or just `locale` for a single-language site.
     *
     * @return non-empty-array<string, string>
     *
     * @mutation-free
     */
    public function activeLocales(): array
    {
        return [] === $this->locales ? [$this->locale => $this->locale] : $this->locales;
    }

    /**
     * Whether the code is one of the content languages.
     *
     * @mutation-free
     */
    public function hasLocale(string $locale): bool
    {
        return array_key_exists($locale, $this->activeLocales());
    }

    /**
     * The editor UI's language: editorLocale, or else `locale`.
     *
     * @mutation-free
     */
    public function effectiveEditorLocale(): string
    {
        return $this->editorLocale ?? $this->locale;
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

    /** Locale codes look like hu, en, pt-br with non-empty display names; `locale` is one of `locales`. */
    private function validateLocales(): void
    {
        $pattern = '/^[a-z]{2}(-[a-z]{2})?$/';

        /** @var mixed $name */
        foreach ($this->locales as $code => $name) {
            $validCode = 1 === preg_match($pattern, $code);
            $validName = is_string($name) && '' !== trim($name);

            if (! $validCode || ! $validName) {
                throw new SiteCodeWasInvalid(
                    "lapis.config.php locales['{$code}']: locale code must match xx or xx-yy (e.g. 'en', 'pt-br') with a non-empty display name.",
                );
            }
        }

        if ([] !== $this->locales && ! array_key_exists($this->locale, $this->locales)) {
            throw new SiteCodeWasInvalid("lapis.config.php locale '{$this->locale}' must be a key in locales.");
        }

        if (null !== $this->editorLocale) {
            $validEditor = 1 === preg_match($pattern, $this->editorLocale);

            if (! $validEditor) {
                throw new SiteCodeWasInvalid("lapis.config.php editorLocale '{$this->editorLocale}': must match xx or xx-yy (e.g. 'en', 'pt-br').");
            }
        }
    }

    /** The file's result, which must be a LapisConfig. */
    private static function checked(mixed $config): self
    {
        return $config instanceof self ? $config : throw new SiteCodeWasInvalid('lapis.config.php must return an instance of ' . self::class);
    }
}
