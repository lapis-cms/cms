<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use RuntimeException;

/**
 * Distinguishes JSON-RPC protocol errors (invalid request, unknown method, bad
 * params) from tool-level domain errors (returned inside CallToolResult with
 * `isError: true` so the model can self-correct).
 *
 * @api
 */
final class McpException extends RuntimeException
{
    /** JSON-RPC 2.0 parse error. */
    public const int PARSE_ERROR = -32_700;

    /** JSON-RPC 2.0 invalid request. */
    public const int INVALID_REQUEST = -32_600;

    /** JSON-RPC 2.0 method not found. */
    public const int METHOD_NOT_FOUND = -32_601;

    /** JSON-RPC 2.0 invalid params. */
    public const int INVALID_PARAMS = -32_602;

    /** JSON-RPC 2.0 internal error. */
    public const int INTERNAL_ERROR = -32_603;

    /**
     * @param bool $toolError when true, serialized as a tool result with isError=true instead of a JSON-RPC error object
     */
    public function __construct(
        string $message,
        public readonly int $rpcCode = self::INVALID_PARAMS,
        public readonly bool $toolError = false,
    ) {
        parent::__construct($message, $rpcCode);
    }

    /** Creates a tool-level validation or domain error. */
    public static function tool(string $message): self
    {
        return new self($message, self::INVALID_PARAMS, toolError: true);
    }

    /** Creates a JSON-RPC protocol error. */
    public static function protocol(string $message, int $code = self::INVALID_PARAMS): self
    {
        return new self($message, $code, toolError: false);
    }
}
