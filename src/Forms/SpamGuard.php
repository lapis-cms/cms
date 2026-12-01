<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Assets\HttpFetcher;
use Lapis\Database\RateLimiter;
use Lapis\LapisConfig;
use Tempest\Container\Singleton;
use Tempest\Cryptography\Signing\Signature;
use Tempest\Cryptography\Signing\Signer;

use function preg_match;
use function Tempest\Clock\now;
use function trim;

/**
 * Keeps bots out without bothering people:
 * - honeypot: a field people never see (`_website`), bots fill it;
 * - time trap: a signed timestamp (`_t`), a form sent within 3 seconds is a bot;
 * - IP limit: the form's rateLimit submissions per 10 minutes (only a hash is stored);
 * - optionally a captcha (LapisConfig captcha: Turnstile, HCaptcha, ReCaptcha, FriendlyCaptcha);
 *   one that does not answer lets the submission through to the checks above.
 * Bots get a normal success answer, so they learn nothing.
 */
#[Singleton]
final readonly class SpamGuard
{
    /** The field people never see (hidden off screen): a bot fills it. */
    public const string HONEYPOT = '_website';
    /** The hidden field with the signed time the form was shown. */
    public const string STAMP = '_t';
    /** A form sent sooner after it was shown is a bot's. */
    public const int MIN_SECONDS = 3;

    /** The rate limiter, the captcha's configuration, the fetcher it asks with, and the key the stamp is signed with. */
    public function __construct(
        private RateLimiter $limiter,
        private LapisConfig $config,
        private HttpFetcher $http,
        private Signer $signer,
    ) {}

    /** @param int|null $time when the form was shown (tests pass an earlier time) */
    public function token(?int $time = null): string
    {
        $time = (string) ($time ?? now()->getTimestamp()->getSeconds());

        return "{$time}.{$this->sign($time)}";
    }

    /**
     * What a submission is: 'ok', 'spam' (honeypot, stamp), 'limited' (too many from the address) or 'captcha' (a failed answer).
     *
     * @param array<array-key, mixed> $input the request body
     *
     * @return 'ok'|'spam'|'limited'|'captcha'
     */
    public function check(Form $form, array $input, ?string $ip): string
    {
        if (trim((string) ($input[self::HONEYPOT] ?? '')) !== '') {
            return 'spam';
        }

        $token = (string) ($input[self::STAMP] ?? '');
        $m = [];
        $matched = 1 === preg_match('/^(\d+)\.([0-9a-f]+)$/', $token, $m);

        if (! $matched) {
            return 'spam';
        }

        $shown = $m[1] ?? '';
        $signed = $this->signer->verify("lapis-form|{$shown}", Signature::from($m[2] ?? ''));
        $tooFast = (now()->getTimestamp()->getSeconds() - (int) $shown) < self::MIN_SECONDS;

        if (! $signed || $tooFast) {
            return 'spam';
        }

        $limited = $this->limited($form, $ip);

        if ($limited) {
            return 'limited';
        }

        $passed = $this->captcha()?->verify($input, $ip, $this->http);

        return false === $passed ? 'captcha' : 'ok';
    }

    /**
     * The site's captcha, when it has its keys.
     *
     * @mutation-free
     */
    public function captcha(): ?Captcha
    {
        $captcha = $this->config->captcha;

        return null !== $captcha && $captcha->enabled() ? $captcha : null;
    }

    /** Counts the submission against the form's rateLimit per 10 minutes; true when it is over it. */
    private function limited(Form $form, ?string $ip): bool
    {
        // The limit is kept by a keyed hash of the address, not the address itself.
        $address = $ip ?? 'unknown';
        $key = "form|{$form->name}|{$this->signer->sign("lapis-limit|{$address}")->value}";

        return $this->limiter->hit($key, windowSeconds: 600)['hits'] > $form->rateLimit;
    }

    /** The signature of a stamp. */
    private function sign(string $value): string
    {
        return $this->signer->sign("lapis-form|{$value}")->value;
    }
}
