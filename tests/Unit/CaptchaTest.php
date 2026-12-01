<?php

declare(strict_types=1);

use Lapis\Forms\FriendlyCaptcha;
use Lapis\Forms\HCaptcha;
use Lapis\Forms\ReCaptcha;
use Lapis\Testing\FakeHttpFetcher;

/* The captchas for forms (LapisConfig captcha:); the form flow itself is in Feature/FormTest. */

it('is on only with both keys', function () {
    expect(new HCaptcha('site', 'secret')->enabled())
        ->toBeTrue()
        ->and(new HCaptcha('site', null)->enabled())
        ->toBeFalse()
        ->and(new HCaptcha('', 'secret')->enabled())
        ->toBeFalse()
        ->and(new ReCaptcha(null, 'secret')->enabled())
        ->toBeFalse()
        ->and(new ReCaptcha('', '')->enabled())
        ->toBeFalse()
        ->and(new FriendlyCaptcha('site', 'key')->enabled())
        ->toBeTrue()
        ->and(new FriendlyCaptcha('', 'key')->enabled())
        ->toBeFalse()
        ->and(HCaptcha::fromEnv('NO_SUCH_KEY', 'NO_SUCH_SECRET')->enabled())
        ->toBeFalse()
        ->and(new Lapis\Forms\Turnstile('site', 'secret')->enabled())
        ->toBeTrue()
        ->and(new Lapis\Forms\Turnstile('', 'secret')->enabled())
        ->toBeFalse();
});

it('draws each widget with its escaped site key', function () {
    expect(new HCaptcha('a"b', 's')->widget())
        ->toBe('<div class="h-captcha" data-sitekey="a&quot;b"></div><script src="https://js.hcaptcha.com/1/api.js" async defer></script>')
        ->and(new ReCaptcha('k', 's')->widget())
        ->toBe('<div class="g-recaptcha" data-sitekey="k"></div><script src="https://www.google.com/recaptcha/api.js" async defer></script>')
        ->and(new FriendlyCaptcha('k', 's', eu: true)->widget())
        ->toBe(
            '<div class="frc-captcha" data-sitekey="k" data-api-endpoint="eu"></div><script type="module" src="https://cdn.jsdelivr.net/npm/@friendlycaptcha/sdk@1/site.min.js" async defer></script>',
        );

    $v3 = new ReCaptcha('k</script>', 's', version: 3)->widget();
    expect($v3)
        ->toContain('<input type="hidden" name="g-recaptcha-response" value="">')
        ->toContain('api.js?render=k&lt;/script&gt;')
        ->toContain('{"key":"k\u003C\/script\u003E","action":"lapis_form"}')
        ->toContain('typeof grecaptcha === "undefined"')
        ->not->toContain('k</script>');
});

it('refuses a form sent without an answer, without asking the service', function () {
    $http = new FakeHttpFetcher();

    expect(new HCaptcha('k', 's')->verify([], null, $http))
        ->toBeFalse()
        ->and(new ReCaptcha('k', 's')->verify(['g-recaptcha-response' => ['x']], null, $http))
        ->toBeFalse()
        ->and(new FriendlyCaptcha('k', 's')->verify(['frc-captcha-response' => ''], null, $http))
        ->toBeFalse()
        ->and($http->posted)
        ->toBeEmpty();
});

it('asks hCaptcha with its fields', function () {
    $http = new FakeHttpFetcher(['api.hcaptcha.com/siteverify' => '{"success":true}']);

    expect(new HCaptcha('site', 'secret')->verify(['h-captcha-response' => 'token'], '203.0.113.5', $http))
        ->toBeTrue()
        ->and($http->posted[0])
        ->toBe([
            'url' => 'https://api.hcaptcha.com/siteverify',
            // @mago-expect lint:no-literal-password made-up test data, no real secret.
            'body' => ['secret' => 'secret', 'response' => 'token', 'sitekey' => 'site', 'remoteip' => '203.0.113.5'],
            'headers' => [],
        ]);

    $http->respond('api.hcaptcha.com/siteverify', '{"success":false,"error-codes":["invalid-input-response"]}');
    expect(new HCaptcha('site', 'secret')->verify(['h-captcha-response' => 'token'], null, $http))->toBeFalse();
});

it('takes reCAPTCHA v2 by its success, v3 by its score and action', function () {
    $http = new FakeHttpFetcher(['www.google.com/recaptcha/api/siteverify' => '{"success":true,"score":0.3,"action":"lapis_form"}']);
    $input = ['g-recaptcha-response' => 'token'];

    expect(new ReCaptcha('k', 's')->verify($input, null, $http))
        ->toBeTrue()
        ->and(new ReCaptcha('k', 's', version: 3)->verify($input, null, $http))
        ->toBeFalse()
        ->and(new ReCaptcha('k', 's', version: 3, minScore: 0.3)->verify($input, null, $http))
        ->toBeTrue()
        ->and($http->posted[0]['body'])
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        ->toBe(['secret' => 's', 'response' => 'token']);

    $http->respond('www.google.com/recaptcha/api/siteverify', '{"success":true,"score":0.9,"action":"login"}');
    expect(new ReCaptcha('k', 's', version: 3)->verify($input, null, $http))->toBeFalse();
});

it('asks Friendly Captcha with the API key as a header, on the EU endpoint if asked', function () {
    $http = new FakeHttpFetcher(['*.frcapi.com/api/v2/captcha/siteverify' => '{"success":true,"data":{}}']);

    expect(new FriendlyCaptcha('site', 'api-key', eu: true)->verify(['frc-captcha-response' => 'solution'], null, $http))
        ->toBeTrue()
        ->and($http->posted[0])
        ->toBe(['url' => 'https://eu.frcapi.com/api/v2/captcha/siteverify', 'body' => ['response' => 'solution', 'sitekey' => 'site'], 'headers' => ['X-API-Key' => 'api-key']]);
});
