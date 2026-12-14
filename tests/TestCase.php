<?php

declare(strict_types=1);

namespace Lapis\Tests;

use Lapis\Testing\LapisTestCase;
use SensitiveParameter;
use Tempest\Framework\Testing\Http\TestResponseHelper;

/** Feature tests run against the fixture site in tests/Fixtures/site. */
abstract class TestCase extends LapisTestCase
{
    /** The fixture site the tests run on. */
    protected ?string $siteRoot = __DIR__ . '/Fixtures/site';

    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    /** Signs in through the login form (the fixture's editor by default). */
    protected function tryLogin(#[SensitiveParameter] string $password = 'good-secret-123', string $email = 'editor@example.com'): TestResponseHelper
    {
        return $this->attemptLogin($email, $password, '/contact');
    }

    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    /** Posts the login form as the visitor whom a proxy reports in X-Forwarded-For. */
    protected function tryLoginBehindProxy(string $forwarded, #[SensitiveParameter] string $password = 'good-secret-123'): TestResponseHelper
    {
        return $this->http->post('/_lapis/login', ['email' => 'editor@example.com', 'password' => $password], headers: ['X-Forwarded-For' => $forwarded]);
    }
}
