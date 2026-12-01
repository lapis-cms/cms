<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Assets\HttpFetcher;
use Lapis\Support\Html;
use Override;
use SensitiveParameter;

use function array_filter;
use function is_float;
use function is_int;
use function json_encode;

use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * Google reCAPTCHA (google.com/recaptcha):
 *
 *   captcha: ReCaptcha::fromEnv(),                 // v2: the "I'm not a robot" box
 *   captcha: ReCaptcha::fromEnv(version: 3),       // v3: no box, a score from 0 to 1
 *   captcha: ReCaptcha::fromEnv(version: 3, minScore: 0.7),
 *
 * RECAPTCHA_SITE_KEY and RECAPTCHA_SECRET in .env (v2 and v3 keys differ).
 */
final readonly class ReCaptcha implements Captcha
{
    /** The action v3 asks for and checks. */
    public const string ACTION = 'lapis_form';

    /** @param 2|3 $version */
    public function __construct(
        public ?string $siteKey,
        #[SensitiveParameter]
        public ?string $secret,
        public int $version = 2,
        public float $minScore = 0.5,
    ) {}

    /** @param 2|3 $version */
    public static function fromEnv(int $version = 2, float $minScore = 0.5, string $siteKeyIn = 'RECAPTCHA_SITE_KEY', string $secretIn = 'RECAPTCHA_SECRET'): self
    {
        return new self(CaptchaKeys::env($siteKeyIn), CaptchaKeys::env($secretIn), $version, $minScore);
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

    /** v2: the box and Google's script; v3: a hidden field, the script, and the token fetched on submit. */
    #[Override]
    public function widget(): string
    {
        $key = (string) $this->siteKey;

        if (3 !== $this->version) {
            return '<div class="g-recaptcha" data-sitekey="' . Html::e($key) . '"></div><script src="https://www.google.com/recaptcha/api.js" async defer></script>';
        }

        // v3 has no box: a token is fetched on submit, then the form is sent (htmx too).
        $js = (string) json_encode(['key' => $key, 'action' => self::ACTION], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);

        return (
            '<input type="hidden" name="g-recaptcha-response" value="">'
            . '<script src="https://www.google.com/recaptcha/api.js?render='
            . Html::e($key)
            . '" async defer></script>'
            . '<script>(() => { const o = '
            . $js
            . '; const form = document.currentScript.closest("form"); let ready = false;'
            . ' form.addEventListener("submit", (event) => { if (ready || typeof grecaptcha === "undefined") { ready = false; return; } event.preventDefault(); event.stopImmediatePropagation();'
            . ' grecaptcha.ready(() => grecaptcha.execute(o.key, { action: o.action }).then((token) => {'
            . ' form.querySelector("[name=g-recaptcha-response]").value = token; ready = true; form.requestSubmit(); })); }, true); })();</script>'
        );
    }

    /** @param array<array-key, mixed> $input */
    #[Override]
    public function verify(array $input, ?string $ip, HttpFetcher $http): ?bool
    {
        $response = CaptchaKeys::field($input, 'g-recaptcha-response');

        if ('' === $response) {
            return false;
        }

        $result = $http->postForm('https://www.google.com/recaptcha/api/siteverify', array_filter([
            'secret' => (string) $this->secret,
            'response' => $response,
            'remoteip' => (string) $ip,
        ]));
        $verdict = $result->verdict();

        if (3 !== $this->version || true !== $verdict) {
            return $verdict;
        }

        $answer = $result->json() ?? [];
        /** @var mixed $score */
        $score = $answer['score'] ?? null;

        return (is_float($score) || is_int($score)) && $score >= $this->minScore && self::ACTION === ($answer['action'] ?? null);
    }
}
