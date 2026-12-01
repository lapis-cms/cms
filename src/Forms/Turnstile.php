<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Assets\HttpFetcher;
use Lapis\Support\Html;
use Override;
use SensitiveParameter;

use function array_filter;

/**
 * Cloudflare Turnstile for forms (optional, on top of the built-in spam checks):
 *
 *   captcha: new Turnstile(siteKey: env('TURNSTILE_SITE_KEY'), secret: env('TURNSTILE_SECRET'))
 *   captcha: Turnstile::fromEnv()      // the same, the usual way
 *
 * Keep the secret in .env, not in lapis.config.php. Without both values it is off.
 */
final readonly class Turnstile implements Captcha
{
    /** The site key and the secret. */
    public function __construct(
        public ?string $siteKey,
        #[SensitiveParameter]
        public ?string $secret,
    ) {}

    /** The keys from .env; the arguments name the variables. */
    public static function fromEnv(string $siteKeyIn = 'TURNSTILE_SITE_KEY', string $secretIn = 'TURNSTILE_SECRET'): self
    {
        return new self(CaptchaKeys::env($siteKeyIn), CaptchaKeys::env($secretIn));
    }

    /**
     * Whether both keys are there.
     *
     * @mutation-free
     */
    #[Override]
    public function enabled(): bool
    {
        return ($this->siteKey ?? '') !== '' && ($this->secret ?? '') !== '';
    }

    /** The widget's element and Cloudflare's script. */
    #[Override]
    public function widget(): string
    {
        return (
            '<div class="cf-turnstile" data-sitekey="'
            . Html::e((string) $this->siteKey)
            . '"></div>'
            . '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'
        );
    }

    /** @param array<array-key, mixed> $input */
    #[Override]
    public function verify(array $input, ?string $ip, HttpFetcher $http): ?bool
    {
        $response = CaptchaKeys::field($input, 'cf-turnstile-response');

        if ('' === $response) {
            return false;
        }

        $result = $http->postJson('https://challenges.cloudflare.com/turnstile/v0/siteverify', array_filter([
            'secret' => (string) $this->secret,
            'response' => $response,
            'remoteip' => $ip,
        ]));

        return $result->verdict();
    }
}
