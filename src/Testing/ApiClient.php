<?php

declare(strict_types=1);

namespace Lapis\Testing;

use Lapis\Auth\Auth;
use Tempest\Framework\Testing\Http\HttpRouterTester;
use Tempest\Framework\Testing\Http\TestResponseHelper;

use function array_filter;

/**
 * Calls the editor API the way editor.js does (JSON body, X-Lapis-Token).
 */
final class ApiClient
{
    /** The test's HTTP client, and the token the editor API wants. */
    public function __construct(
        private readonly HttpRouterTester $http,
        private readonly Auth $auth,
    ) {}

    /**
     * Scope: 'page:{id}', 'path:{path}' (static file page) or 'global'. With
     * $expectedVersion, a block saved since that version is a 409 conflict.
     */
    public function saveBlock(string $scope, string $name, mixed $value, string $type = 'text', ?int $expectedVersion = null): TestResponseHelper
    {
        return $this->post('block', ['scope' => $scope, 'name' => $name, 'type' => $type, 'value' => $value, 'expected_version' => $expectedVersion]);
    }

    /** A presence heartbeat of an editor tab on a page ('/about') in a language: its body's `editors` are the others there. */
    public function presence(string $path, string $locale, string $tabId): TestResponseHelper
    {
        return $this->post('presence', ['path' => $path, 'locale' => $locale, 'tab_id' => $tabId]);
    }

    /** The tab leaves the page, as the editor does on pagehide. */
    public function leavePresence(string $tabId): TestResponseHelper
    {
        return $this->http->delete("/_lapis/api/presence?tab_id={$tabId}", headers: ['X-Lapis-Token' => $this->auth->token()]);
    }

    /**
     * Publishes every pending draft, or only those of the given scopes ('global', 'page:12').
     *
     * @param list<string>|null $scopes
     */
    public function publish(?array $scopes = null): TestResponseHelper
    {
        return $this->post('publish', null === $scopes ? [] : ['scopes' => $scopes]);
    }

    /**
     * Throws away every pending draft, or only those of the given scopes.
     *
     * @param list<string>|null $scopes
     */
    public function discard(?array $scopes = null): TestResponseHelper
    {
        return $this->post('discard', null === $scopes ? [] : ['scopes' => $scopes]);
    }

    /** @param array<string, mixed> $values */
    public function saveSettings(array $values): TestResponseHelper
    {
        return $this->post('settings', ['values' => $values]);
    }

    /** Creates a page, as the editor's Pages panel does. */
    public function createPage(string $path, string $title, string $type = 'page'): TestResponseHelper
    {
        return $this->post('pages', ['path' => $path, 'title' => $title, 'type' => $type]);
    }

    /** The drafts waiting to be published. */
    public function pending(): TestResponseHelper
    {
        return $this->http->get('/_lapis/api/pending');
    }

    /** @param array<string, mixed> $body */
    // @mago-expect lint:no-boolean-flag-parameter the test helper's option for a call without the editor token, called with withToken: false.
    public function post(string $endpoint, array $body = [], bool $withToken = true): TestResponseHelper
    {
        return $this->http->post(
            "/_lapis/api/{$endpoint}",
            $body,
            headers: array_filter([
                'Content-Type' => 'application/json',
                'X-Lapis-Token' => $withToken ? $this->auth->token() : null,
            ]),
        );
    }
}
