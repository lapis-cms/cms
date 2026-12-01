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
}
