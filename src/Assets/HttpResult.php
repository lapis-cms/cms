<?php

declare(strict_types=1);

namespace Lapis\Assets;

use function is_array;
use function json_decode;

final readonly class HttpResult
{
    /** The status code (0 when the server could not be reached) and the body. */
    public function __construct(
        public int $status,
        public string $body = '',
    ) {}

    /**
     * Whether the status is 2xx.
     *
     * @mutation-free
     */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** @return null|array<array-key, mixed> */
    public function json(): ?array
    {
        /** @var mixed $data */
        $data = json_decode($this->body, associative: true);

        return is_array($data) ? $data : null;
    }

    /**
     * A captcha service's siteverify answer: its `success`, or null when the
     * service did not answer (no connection, a 5xx).
     */
    public function verdict(): ?bool
    {
        if (0 === $this->status || $this->status >= 500) {
            return null;
        }

        return ($this->json()['success'] ?? false) === true;
    }
}
