<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use JsonException;
use Lapis\Lapis;
use stdClass;
use Tempest\Container\Singleton;
use Throwable;

use function array_is_list;
use function array_key_exists;
use function array_map;
use function array_values;
use function fflush;
use function fgets;
use function fwrite;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function str_starts_with;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Transport-agnostic Model Context Protocol (MCP) JSON-RPC 2.0 server shared by
 * local stdio (`./lapis mcp`) and remote Streamable HTTP (`POST /_lapis/mcp`).
 *
 * Supports MCP protocol versions `2025-03-26` and `2024-11-05`.
 *
 * @internal
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods JSON-RPC 2.0 + MCP method dispatcher (initialize, tools, resources, prompts, batch).
final readonly class McpServer
{
    /** Latest MCP protocol version advertised by this server. */
    public const string PROTOCOL_VERSION = '2025-03-26';

    /** Supported MCP protocol versions for negotiation. */
    private const array SUPPORTED_VERSIONS = ['2025-03-26', '2024-11-05'];

    /** The MCP tool/resource/prompt registry. */
    public function __construct(
        private McpRegistry $registry,
    ) {}

    /**
     * Runs the newline-delimited JSON-RPC 2.0 stdio loop until EOF on $input.
     *
     * @param resource $input readable stream (typically STDIN)
     * @param resource $output writable stream (typically STDOUT)
     */
    public function serve(mixed $input, mixed $output, ?McpContext $context = null): void
    {
        $ctx = $context ?? new McpContext(transport: 'stdio', readOnly: false);

        while (true) {
            $line = fgets($input);

            if (false === $line) {
                break;
            }

            $trimmed = trim($line);

            if ('' === $trimmed) {
                continue;
            }

            $reply = $this->handleMessage($trimmed, $ctx);

            if (null === $reply) {
                continue;
            }

            fwrite($output, "{$reply}\n");
            fflush($output);
        }
    }

    /**
     * Processes one JSON-RPC 2.0 request, notification, or batch JSON string.
     * Returns the serialized JSON response, or `null` when only notifications were received.
     */
    public function handleMessage(string $rawJson, ?McpContext $context = null): ?string
    {
        $ctx = $context ?? new McpContext();

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($rawJson, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::encode(self::errorResponse(null, McpException::PARSE_ERROR, 'Parse error: invalid JSON.'));
        }

        if (! is_array($decoded) || [] === $decoded) {
            return self::encode(self::errorResponse(null, McpException::INVALID_REQUEST, 'Invalid JSON-RPC request.'));
        }

        if (array_is_list($decoded)) {
            $responses = [];

            /** @var mixed $item */
            foreach ($decoded as $item) {
                $reply = is_array($item)
                    ? $this->dispatchSingle($item, $ctx)
                    : self::errorResponse(null, McpException::INVALID_REQUEST, 'Invalid JSON-RPC request in batch.');

                if (null !== $reply) {
                    $responses[] = $reply;
                }
            }

            return [] === $responses ? null : self::encode($responses);
        }

        $reply = $this->dispatchSingle($decoded, $ctx);

        return null === $reply ? null : self::encode($reply);
    }

    /**
     * Dispatches a single decoded JSON-RPC 2.0 object.
     *
     * @param array<array-key, mixed> $message
     * @return array<string, mixed>|null
     */
    private function dispatchSingle(array $message, McpContext $ctx): ?array
    {
        $hasId = array_key_exists('id', $message);
        /** @var mixed $rawId */
        $rawId = $message['id'] ?? null;
        $id = is_int($rawId) || is_string($rawId) ? $rawId : null;

        if ('2.0' !== ($message['jsonrpc'] ?? null) || ! is_string($message['method'] ?? null) || '' === $message['method']) {
            return self::errorResponse($id, McpException::INVALID_REQUEST, 'Invalid JSON-RPC 2.0 envelope.');
        }

        $method = $message['method'];
        /** @var mixed $rawParams */
        $rawParams = $message['params'] ?? [];

        if (! is_array($rawParams)) {
            return $hasId ? self::errorResponse($id, McpException::INVALID_PARAMS, 'JSON-RPC params must be an object.') : null;
        }

        /** @var array<string, mixed> $params */
        $params = $rawParams;

        // Notifications have no `id` and expect no reply.
        if (! $hasId) {
            return null;
        }

        try {
            $result = $this->routeMethod($method, $params, $ctx);

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (McpException $e) {
            if ($e->toolError) {
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::toolResult($e->getMessage(), isError: true)];
            }

            return self::errorResponse($id, $e->rpcCode, $e->getMessage());
        } catch (Throwable $e) {
            return self::errorResponse($id, McpException::INTERNAL_ERROR, "Internal error: {$e->getMessage()}");
        }
    }

    /**
     * Routes an MCP JSON-RPC method to its implementation.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|stdClass
     * @throws McpException on unknown method, invalid parameters, or tool errors
     * @throws Throwable when a registered tool/resource/prompt throws unexpectedly
     */
    private function routeMethod(string $method, array $params, McpContext $ctx): array|stdClass
    {
        return match ($method) {
            'initialize' => $this->initialize($params, $ctx),
            'ping' => new stdClass(),
            'tools/list' => ['tools' => $this->registry->toolSchemasFor($ctx)],
            'tools/call' => $this->callTool($params, $ctx),
            'resources/list' => [
                'resources' => array_values(array_map(
                    /** @return array{uri: string, name: string, description: string, mimeType: string} */
                    static fn (McpResource $r): array => $r->toDescriptor(),
                    $this->registry->resources(),
                )),
            ],
            'resources/read' => $this->readResource($params),
            'prompts/list' => [
                'prompts' => array_values(array_map(
                    /** @return array<string, mixed> */
                    static fn (McpPrompt $p): array => $p->toDescriptor(),
                    $this->registry->prompts(),
                )),
            ],
            'prompts/get' => $this->getPrompt($params),
            default => str_starts_with($method, 'notifications/')
                ? new stdClass()
                : throw McpException::protocol("Method not found: {$method}", McpException::METHOD_NOT_FOUND),
        };
    }

    /**
     * Handles MCP `initialize` handshake and version negotiation.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params, McpContext $ctx): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::PROTOCOL_VERSION;
        $version = in_array($requested, self::SUPPORTED_VERSIONS, strict: true) ? $requested : self::PROTOCOL_VERSION;

        $modeNote = $ctx->readOnly
            ? 'Running in read-only mode: write tools are disabled.'
            : 'Draft-first mode: block_save_draft and page_create (default status=draft) leave live content untouched until explicitly published.';

        return [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['subscribe' => false, 'listChanged' => false],
                'prompts' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'lapis-cms',
                'version' => Lapis::VERSION,
            ],
            'instructions' => "Lapis CMS MCP server. Start with site_overview to discover routes, locales, sections, data tables, and forms. {$modeNote}",
        ];
    }

    /**
     * Executes a registered tool via `tools/call`.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws McpException when the tool is unknown, blocked by read-only mode, or fails validation
     */
    private function callTool(array $params, McpContext $ctx): array
    {
        $name = is_string($params['name'] ?? null) ? trim($params['name']) : '';

        if ('' === $name) {
            throw McpException::protocol("Missing required parameter 'name'.", McpException::INVALID_PARAMS);
        }

        $allTools = $this->registry->tools(readOnly: false);
        $tool = $allTools[$name] ?? null;

        if (null === $tool) {
            throw McpException::protocol("Unknown tool '{$name}'.", McpException::INVALID_PARAMS);
        }

        if ($ctx->readOnly && ! $tool->readOnly) {
            throw McpException::tool("Tool '{$name}' is disabled in read-only mode.");
        }

        if (null !== $tool->ability && ! $ctx->can($tool->ability)) {
            throw McpException::tool("Tool '{$name}' requires administrator permission.");
        }

        /** @var mixed $rawArgs */
        $rawArgs = $params['arguments'] ?? [];

        if (! is_array($rawArgs)) {
            throw McpException::protocol("Parameter 'arguments' must be an object.", McpException::INVALID_PARAMS);
        }

        /** @var array<string, mixed> $arguments */
        $arguments = $rawArgs;
        /** @var mixed $output */
        $output = ($tool->handler)($arguments, $ctx);
        $text = is_string($output) ? $output : self::encode($output);

        return self::toolResult($text, isError: false, structured: is_array($output) ? $output : null);
    }

    /**
     * Reads a registered MCP resource via `resources/read`.
     *
     * @param array<string, mixed> $params
     * @return array{contents: list<array{uri: string, mimeType: string, text: string}>}
     * @throws McpException when the URI is missing or unknown
     */
    private function readResource(array $params): array
    {
        $uri = is_string($params['uri'] ?? null) ? trim($params['uri']) : '';

        if ('' === $uri) {
            throw McpException::protocol("Missing required parameter 'uri'.", McpException::INVALID_PARAMS);
        }

        $resource = $this->registry->resources()[$uri] ?? null;

        if (null === $resource) {
            throw McpException::protocol("Unknown resource URI '{$uri}'.", McpException::INVALID_PARAMS);
        }

        return [
            'contents' => [[
                'uri' => $resource->uri,
                'mimeType' => $resource->mimeType,
                'text' => ($resource->reader)(),
            ]],
        ];
    }

    /**
     * Expands a registered MCP prompt via `prompts/get`.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws McpException when the prompt name is unknown or required arguments are missing
     */
    private function getPrompt(array $params): array
    {
        $name = is_string($params['name'] ?? null) ? trim($params['name']) : '';

        if ('' === $name) {
            throw McpException::protocol("Missing required parameter 'name'.", McpException::INVALID_PARAMS);
        }

        $prompt = $this->registry->prompts()[$name] ?? null;

        if (null === $prompt) {
            throw McpException::protocol("Unknown prompt '{$name}'.", McpException::INVALID_PARAMS);
        }

        /** @var mixed $rawArgs */
        $rawArgs = $params['arguments'] ?? [];

        if (! is_array($rawArgs)) {
            throw McpException::protocol("Parameter 'arguments' must be an object.", McpException::INVALID_PARAMS);
        }

        /** @var array<string, string> $args */
        $args = [];

        /** @var mixed $val */
        foreach ($rawArgs as $k => $val) {
            if (! is_string($val)) {
                continue;
            }

            $args[(string) $k] = $val;
        }

        foreach ($prompt->arguments as $spec) {
            if ($spec['required'] && (! array_key_exists($spec['name'], $args) || '' === trim($args[$spec['name']]))) {
                throw McpException::protocol("Missing required prompt argument '{$spec['name']}'.", McpException::INVALID_PARAMS);
            }
        }

        return [
            'description' => $prompt->description,
            'messages' => ($prompt->builder)($args),
        ];
    }

    /**
     * Formats an MCP CallToolResult payload.
     *
     * @param array<array-key, mixed>|null $structured
     * @return array<string, mixed>
     */
    // @mago-expect lint:no-boolean-flag-parameter maps directly to MCP CallToolResult.isError.
    private static function toolResult(string $text, bool $isError, ?array $structured = null): array
    {
        $result = [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => $isError,
        ];

        if (! $isError && null !== $structured && ! array_is_list($structured)) {
            $result['structuredContent'] = $structured;
        }

        return $result;
    }

    /** @return array{jsonrpc: '2.0', id: int|string|null, error: array{code: int, message: string}} */
    private static function errorResponse(int|string|null $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }

    /** Encodes a payload as compact UTF-8 JSON. */
    private static function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
