<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Assets\HttpFetcher;
use Lapis\Support\Html;
use Override;
use SensitiveParameter;

/**
 * Friendly Captcha (friendlycaptcha.com, v2 API), no puzzles and no cookies:
 *
 *   captcha: FriendlyCaptcha::fromEnv(),        // FRIENDLY_CAPTCHA_SITE_KEY, FRIENDLY_CAPTCHA_API_KEY in .env
 *   captcha: FriendlyCaptcha::fromEnv(eu: true), // the EU endpoint
 */
final readonly class FriendlyCaptcha implements Captcha
{
    /** The widget script, pinned to a major version on jsDelivr. */
    public const string SCRIPT = 'https://cdn.jsdelivr.net/npm/@friendlycaptcha/sdk@1/site.min.js';

    /** The site key, the API key, and whether the EU endpoint is used. */
    public function __construct(
        public ?string $siteKey,
        #[SensitiveParameter]
        public ?string $apiKey,
        public bool $eu = false,
    ) {}

    /** The keys from .env (the arguments name the variables). */
    public static function fromEnv(bool $eu = false, string $siteKeyIn = 'FRIENDLY_CAPTCHA_SITE_KEY', string $apiKeyIn = 'FRIENDLY_CAPTCHA_API_KEY'): self
    {
        return new self(CaptchaKeys::env($siteKeyIn), CaptchaKeys::env($apiKeyIn), $eu);
    }

    /**
     * Whether both keys are there.
     *
     * @mutation-free
     */
    #[Override]
    public function enabled(): bool
    {
        return ($this->siteKey ?? '') !== '' && ($this->apiKey ?? '') !== '';
    }

    /** The widget's element and the SDK's script. */
    #[Override]
    public function widget(): string
    {
        return (
            '<div class="frc-captcha" data-sitekey="'
            . Html::e((string) $this->siteKey)
            . '"'
            . ($this->eu ? ' data-api-endpoint="eu"' : '')
            . '></div>'
            . '<script type="module" src="'
            . self::SCRIPT
            . '" async defer></script>'
        );
    }

    /** @param array<array-key, mixed> $input */
    #[Override]
    public function verify(array $input, ?string $ip, HttpFetcher $http): ?bool
    {
        $response = CaptchaKeys::field($input, 'frc-captcha-response');

        if ('' === $response) {
            return false;
        }

        $host = $this->eu ? 'eu.frcapi.com' : 'global.frcapi.com';

        return $http->postJson(
            "https://{$host}/api/v2/captcha/siteverify",
            ['response' => $response, 'sitekey' => (string) $this->siteKey],
            ['X-API-Key' => (string) $this->apiKey],
        )->verdict();
    }
}
