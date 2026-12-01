<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Assets\HttpFetcher;

/**
 * A captcha for forms, on top of the built-in spam checks (LapisConfig captcha:).
 * Lapis has Turnstile, HCaptcha, ReCaptcha (v2, v3) and FriendlyCaptcha; a site may write its own.
 *
 * @api
 */
interface Captcha
{
    /**
     * Whether its keys are there; without them it is off.
     *
     * @mutation-free
     */
    public function enabled(): bool;

    /** The widget and its script, put before the form's button. Escape what you output. */
    public function widget(): string;

    /**
     * Asks the service about the visitor's answer.
     *
     * @param array<array-key, mixed> $input the request body
     *
     * @return ?bool true passed, false failed, null the service did not answer
     *               (then the other checks decide: a submission is not lost to an outage)
     */
    public function verify(array $input, ?string $ip, HttpFetcher $http): ?bool;
}
