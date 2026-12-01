<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Assets\HttpFetcher;
use Lapis\Support\Html;
use Override;
use SensitiveParameter;

use function array_filter;

/**
 * hCaptcha (hcaptcha.com):
 *
 *   captcha: HCaptcha::fromEnv(),       // HCAPTCHA_SITE_KEY, HCAPTCHA_SECRET in .env
 */
final readonly class HCaptcha implements Captcha
{
    /** The site key and the secret. */
    public function __construct(
        public ?string $siteKey,
        #[SensitiveParameter]
        public ?string $secret,
    ) {}

    /** The keys from .env (the arguments name the variables). */
    public static function fromEnv(string $siteKeyIn = 'HCAPTCHA_SITE_KEY', string $secretIn = 'HCAPTCHA_SECRET'): self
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

    /** The widget's element and hCaptcha's script. */
    #[Override]
    public function widget(): string
    {
        return '<div class="h-captcha" data-sitekey="' . Html::e((string) $this->siteKey) . '"></div><script src="https://js.hcaptcha.com/1/api.js" async defer></script>';
    }

    /** @param array<array-key, mixed> $input */
    #[Override]
    public function verify(array $input, ?string $ip, HttpFetcher $http): ?bool
    {
        $response = CaptchaKeys::field($input, 'h-captcha-response');

        if ('' === $response) {
            return false;
        }

        return $http->postForm('https://api.hcaptcha.com/siteverify', array_filter([
            'secret' => (string) $this->secret,
            'response' => $response,
            'sitekey' => (string) $this->siteKey,
            'remoteip' => (string) $ip,
        ]))->verdict();
    }
}
