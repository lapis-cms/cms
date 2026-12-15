<?php

declare(strict_types=1);

namespace Lapis\Content;

use SensitiveParameter;
use Tempest\Container\Singleton;
use Tempest\Cryptography\Signing\Signature;
use Tempest\Cryptography\Signing\Signer;

use function base64_decode;
use function base64_encode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function rtrim;
use function strtr;
use function Tempest\Clock\now;
use function Tempest\env;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * Signed, expiring links that show one page's drafts to someone without an
 * account: /prices?preview=… (HMAC with SIGNING_KEY). The visitor sees the page
 * as it will look once published, without the editor; nothing else.
 */
#[Singleton]
final class Preview
{
    /** The key the links are signed with (SIGNING_KEY). */
    public function __construct(
        private readonly Signer $signer,
    ) {}

    /** The page path a valid preview token was given for in this request. */
    private ?string $path = null;

    /** Whether a signed-in editor requested a clean preview without editor chrome. */
    private bool $editorSuppressed = false;

    /** A link that shows the page's drafts to anyone who has it, for $hours. */
    public function link(string $path, int $hours = 72): string
    {
        $path = trim($path, characters: '/');
        $payload = self::encode((string) json_encode(['p' => $path, 'e' => now()->getTimestamp()->getSeconds() + ($hours * 3600)], JSON_INVALID_UTF8_SUBSTITUTE));

        return "/{$path}?preview={$payload}.{$this->signer->sign("lapis-preview|{$payload}")}";
    }

    /** Checks a token for a path; on success this request previews that page. */
    public function activate(#[SensitiveParameter] ?string $token, string $path): bool
    {
        $this->path = null;
        $this->editorSuppressed = false;
        $m = [];
        $keyed = (string) env('SIGNING_KEY', default: '') !== '';
        $matched = is_string($token) ? preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]+)$/', $token, $m) : 0;

        if (! $keyed || 1 !== $matched) {
            return false;
        }

        $payload = $m[1] ?? '';
        $verified = $this->signer->verify("lapis-preview|{$payload}", Signature::from($m[2] ?? ''));

        if (! $verified) {
            return false;
        }

        /** @var mixed $data */
        $data = json_decode(self::decode($payload), associative: true);

        $now = now()->getTimestamp()->getSeconds();
        $valid = is_array($data) && is_int($data['e'] ?? null) && $data['e'] >= $now && ($data['p'] ?? null) === trim($path, characters: '/');

        if (! $valid) {
            return false;
        }

        $this->path = trim($path, characters: '/');

        return true;
    }

    /**
     * Whether this request previews a page.
     *
     * @mutation-free
     */
    public function active(): bool
    {
        return null !== $this->path;
    }

    /**
     * Whether this request previews the page of the path.
     *
     * @mutation-free
     */
    public function allows(string $path): bool
    {
        return null !== $this->path && trim($path, characters: '/') === $this->path;
    }

    /** Hides the editor chrome and editing attributes for this request (responsive preview). */
    public function suppressEditor(): void
    {
        $this->editorSuppressed = true;
    }

    /**
     * Whether the editor toolbar and editing attributes are suppressed for this request.
     *
     * @mutation-free
     */
    public function editorSuppressed(): bool
    {
        return $this->editorSuppressed;
    }

    /** URL-safe base64 without padding. */
    private static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), from: '+/', to: '-_'), characters: '=');
    }

    /** The reverse of encode(); '' for what is no base64. */
    private static function decode(string $data): string
    {
        return (string) base64_decode(strtr($data, from: '-_', to: '+/'), strict: true);
    }
}
