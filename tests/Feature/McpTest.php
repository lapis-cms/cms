<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Console\Doctor;
use Lapis\Content\BlockRepository;
use Lapis\Content\PageRepository;
use Lapis\Events\McpRegistering;
use Lapis\Lapis;
use Lapis\LapisConfig;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpPrompt;
use Lapis\Mcp\McpResource;
use Lapis\Mcp\McpServer;
use Lapis\Mcp\McpTool;
use Tempest\EventBus\EventBus;
use Tempest\Http\Status;

afterEach(function (): void {
    putenv('LAPIS_MCP_KEY');
    putenv('LAPIS_MCP_READ_KEY');
    putenv('LAPIS_API_KEY');
    putenv('BASE_URI');
    unset($_ENV['LAPIS_MCP_KEY'], $_ENV['LAPIS_MCP_READ_KEY'], $_ENV['LAPIS_API_KEY'], $_ENV['BASE_URI']);
});

it('completes MCP initialize handshake, ping, notifications, and error handling', function () {
    $server = $this->container->get(McpServer::class);
    $rpc = static fn (array $payload): ?array => ($r = $server->handleMessage(json_encode($payload, JSON_THROW_ON_ERROR))) === null
        ? null
        : json_decode($r, associative: true, flags: JSON_THROW_ON_ERROR);

    $init = $rpc([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-03-26', 'clientInfo' => ['name' => 'pest', 'version' => '1.0']],
    ]);

    expect($init['result']['protocolVersion'])
        ->toBe('2025-03-26')
        ->and($init['result']['serverInfo'])
        ->toBe(['name' => 'lapis-cms', 'version' => Lapis::VERSION])
        ->and($init['result']['capabilities'])
        ->toHaveKeys(['tools', 'resources', 'prompts']);

    $legacy = $rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '2024-11-05']]);
    expect($legacy['result']['protocolVersion'])
        ->toBe('2024-11-05')
        ->and($rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']))
        ->toBeNull()
        ->and($rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'])['result'])
        ->toBeEmpty()
        ->and($rpc(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'does/not/exist'])['error']['code'])
        ->toBe(-32_601);

    $parseErr = json_decode((string) $server->handleMessage('{not-json'), associative: true, flags: JSON_THROW_ON_ERROR);
    expect($parseErr['error']['code'])->toBe(-32_700);
});

it('runs the newline-delimited stdio serve loop over streams', function () {
    $input = fopen('php://memory', mode: 'r+');
    $output = fopen('php://memory', mode: 'r+');
    fwrite($input, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']) . "\n");
    fwrite($input, json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) . "\n");
    fwrite($input, json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']) . "\n");
    rewind($input);

    $this->container->get(McpServer::class)->serve($input, $output, new McpContext(transport: 'stdio', readOnly: true));

    rewind($output);
    $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($output))));

    expect($lines)->toHaveCount(2);
    expect(json_decode($lines[0], associative: true)['id'])->toBe(1);
    $toolNames = array_column(json_decode($lines[1], associative: true)['result']['tools'], 'name');
    expect($toolNames)->toContain('site_overview')->not->toContain('page_create')->not->toContain('block_save_draft');

    fclose($input);
    fclose($output);
});

it('enforces read-only mode across tools/list and tools/call', function () {
    $server = $this->container->get(McpServer::class);
    $fullCtx = new McpContext(transport: 'stdio', readOnly: false);
    $roCtx = new McpContext(transport: 'stdio', readOnly: true);
    $call = static fn (array $payload, McpContext $ctx): array => json_decode(
        (string) $server->handleMessage(json_encode($payload, JSON_THROW_ON_ERROR), $ctx),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    $fullNames = array_column($call(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $fullCtx)['result']['tools'], 'name');
    $roNames = array_column($call(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $roCtx)['result']['tools'], 'name');

    expect($fullNames)->toContain('page_create', 'block_save_draft', 'data_create', 'redirect_add');
    expect($roNames)->toContain('site_overview', 'pages_list', 'seo_overview')->not->toContain('page_create', 'block_save_draft', 'data_create', 'redirect_add');

    $blocked = $call([
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => ['name' => 'page_create', 'arguments' => ['path' => 'blocked', 'title' => 'Blocked']],
    ], $roCtx);

    expect($blocked['result']['isError'])->toBeTrue()->and($blocked['result']['content'][0]['text'])->toContain('read-only');
});

it('supports draft-first page and block authoring, publishing, and audit logging', function () {
    $server = $this->container->get(McpServer::class);
    $tool = static fn (string $name, array $args = []): array => json_decode(
        (string) $server->handleMessage(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args],
        ], JSON_THROW_ON_ERROR)),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    )['result'];

    $created = $tool('page_create', ['path' => 'services', 'title' => 'Services', 'description' => 'Our services']);
    $page = $created['structuredContent']['page'];
    $scope = $created['structuredContent']['scope'];
    expect($created['isError'])->toBeFalse()->and($page['status'])->toBe('draft')->and($scope)->toStartWith('page:');

    $draft = $tool('block_save_draft', ['scope' => $scope, 'name' => 'lead', 'type' => 'text', 'value' => 'Freshly drafted copy']);
    $blocks = $this->container->get(BlockRepository::class);
    expect($draft['isError'])
        ->toBeFalse()
        ->and($blocks->value($scope, 'lead', draft: false))
        ->toBeNull()
        ->and($blocks->value($scope, 'lead', draft: true))
        ->toBe('Freshly drafted copy');

    expect($tool('blocks_pending')['structuredContent']['count'])->toBe(1);
    expect($tool('block_publish', ['scopes' => [$scope]])['structuredContent']['published'])
        ->toBe(1)
        ->and($blocks->value($scope, 'lead', draft: false))
        ->toBe('Freshly drafted copy');

    $tool('page_update', ['id' => $page['id'], 'changes' => ['status' => 'published']]);
    expect($tool('page_get', ['path' => 'services'])['structuredContent']['page']['status'])->toBe('published');
    expect($this->container->get(AuditLog::class)->list(action: 'mcp.page_create')['total'])->toBeGreaterThanOrEqual(1);
});

it('supports page trash and restore via MCP tools', function () {
    $server = $this->container->get(McpServer::class);
    $tool = static fn (string $name, array $args = []): array => json_decode(
        (string) $server->handleMessage(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args],
        ], JSON_THROW_ON_ERROR)),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    )['result'];

    $id = $tool('page_create', ['path' => 'temp-page', 'title' => 'Temp'])['structuredContent']['page']['id'];
    $tool('page_trash', ['id' => $id]);
    expect($this->container->get(PageRepository::class)->find($id))->toBeNull();

    $tool('page_restore', ['id' => $id]);
    expect($this->container->get(PageRepository::class)->find($id))->not->toBeNull();
});

it('exposes site overview, doctor, seo, redirects, and page_check tools', function () {
    $server = $this->container->get(McpServer::class);
    $tool = static fn (string $name, array $args = []): array => json_decode(
        (string) $server->handleMessage(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args],
        ], JSON_THROW_ON_ERROR)),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    )['result'];

    expect($tool('site_overview')['structuredContent']['lapis_version'])->toBe(Lapis::VERSION);
    expect($tool('site_doctor')['structuredContent']['checks'])->not->toBeEmpty();
    expect($tool('redirect_add', ['from' => '/old-url', 'to' => '/new-url', 'status' => 301])['isError'])->toBeFalse();
    expect($tool('seo_overview')['structuredContent']['redirects'])->not->toBeEmpty();
    expect($tool('page_check', ['path' => '/'])['structuredContent'])->toHaveKeys(['path', 'locale', 'seo', 'accessibility']);
});

it('exposes built-in MCP resources and prompts', function () {
    $server = $this->container->get(McpServer::class);
    $rpc = static fn (array $payload): array => json_decode(
        (string) $server->handleMessage(json_encode($payload, JSON_THROW_ON_ERROR)),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    $uris = array_column($rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list'])['result']['resources'], 'uri');
    expect($uris)->toContain('lapis://site/overview', 'lapis://site/routes', 'lapis://site/sections', 'lapis://site/doctor');

    $read = $rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => 'lapis://site/overview']]);
    expect($read['result']['contents'][0]['mimeType'])
        ->toBe('application/json')
        ->and(json_decode($read['result']['contents'][0]['text'], associative: true)['lapis_version'])
        ->toBe(Lapis::VERSION);

    $prompts = array_column($rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'prompts/list'])['result']['prompts'], 'name');
    expect($prompts)->toContain('build-page', 'audit-site', 'translate-missing');

    $prompt = $rpc([
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'prompts/get',
        'params' => ['name' => 'build-page', 'arguments' => ['topic' => 'Artisan bakery', 'path' => 'bakery']],
    ]);
    expect($prompt['result']['messages'][0]['content']['text'])->toContain('Artisan bakery')->toContain('bakery');
});

it('lets plugins and site code register custom MCP tools, resources, and prompts via McpRegistering', function () {
    $server = $this->container->get(McpServer::class);

    $this->container->get(EventBus::class)->listen(static function (McpRegistering $event): void {
        $event->tool(new McpTool(
            name: 'custom_echo',
            description: 'Echoes text back.',
            properties: ['msg' => ['type' => 'string']],
            required: ['msg'],
            handler: static fn (array $args, McpContext $ctx): array => ['echo' => $args['msg'] ?? '', 'transport' => $ctx->transport],
            readOnly: true,
        ));
        $event->resource(new McpResource(
            uri: 'lapis://custom/ping',
            name: 'Custom Ping',
            description: 'Test resource.',
            reader: static fn (): string => 'pong',
            mimeType: 'text/plain',
        ));
        $event->prompt(new McpPrompt(
            name: 'custom-prompt',
            description: 'Test prompt.',
            arguments: [],
            builder: static fn (): array => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hello custom']]],
        ));
    }, McpRegistering::class);

    $rpc = static fn (array $payload): array => json_decode(
        (string) $server->handleMessage(json_encode($payload, JSON_THROW_ON_ERROR)),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'custom_echo', 'arguments' => ['msg' => 'hi']]])['result']['structuredContent'])
        ->toBe(['echo' => 'hi', 'transport' => 'stdio']);
    expect($rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => 'lapis://custom/ping']])['result']['contents'][0]['text'])
        ->toBe('pong');
    expect($rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'prompts/get', 'params' => ['name' => 'custom-prompt']])['result']['messages'][0]['content']['text'])
        ->toBe('Hello custom');
});

it('disables remote HTTP /_lapis/mcp by default and fails closed without a key', function () {
    $this->http->post('/_lapis/mcp', body: ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(Status::NOT_FOUND);
    $this->visit('/_lapis/mcp')->assertStatus(Status::NOT_FOUND);

    $this->container->get(LapisConfig::class)->mcp = true;
    $this->http->post('/_lapis/mcp', body: ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(Status::SERVICE_UNAVAILABLE);
});

it('serves remote Streamable HTTP MCP with Bearer auth, read-only key scoping, origin guard, and 202 notifications', function () {
    $this->container->get(LapisConfig::class)->mcp = true;
    putenv('LAPIS_MCP_KEY=lapis_mcp_full_secret_key_123456');
    putenv('LAPIS_MCP_READ_KEY=lapis_mcp_read_secret_key_123456');
    putenv('LAPIS_API_KEY=lapis_general_api_key_1234567890');
    putenv('BASE_URI=https://demo.example.com');

    $this->visit('/_lapis/mcp')->assertStatus(Status::METHOD_NOT_ALLOWED);
    $this->http->post('/_lapis/mcp', body: ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(Status::UNAUTHORIZED);

    $this->http
        ->post('/_lapis/mcp', body: ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], headers: ['Authorization' => 'Bearer wrong_key_1234567890'])
        ->assertStatus(Status::UNAUTHORIZED);
    expect($this->container->get(AuditLog::class)->list(action: 'mcp.auth_failed')['total'])->toBe(1);

    $this->http
        ->post('/_lapis/mcp', body: ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], headers: ['Authorization' => 'Bearer lapis_general_api_key_1234567890'])
        ->assertStatus(Status::FORBIDDEN);

    $this->http
        ->post(
            '/_lapis/mcp',
            body: ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            headers: [
                'Authorization' => 'Bearer lapis_mcp_full_secret_key_123456',
                'Origin' => 'https://evil.example.net',
            ],
        )
        ->assertStatus(Status::FORBIDDEN);

    $this->http
        ->post(
            '/_lapis/mcp',
            body: ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            headers: [
                'Authorization' => 'Bearer lapis_mcp_full_secret_key_123456',
            ],
        )
        ->assertStatus(Status::ACCEPTED);

    $ok = $this->http
        ->post(
            '/_lapis/mcp',
            body: [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => ['name' => 'page_create', 'arguments' => ['path' => 'remote-draft', 'title' => 'Remote Draft']],
            ],
            headers: [
                'Authorization' => 'Bearer lapis_mcp_full_secret_key_123456',
                'Origin' => 'https://demo.example.com',
            ],
        )
        ->assertOk();

    $decoded = json_decode((string) $ok->body, associative: true, flags: JSON_THROW_ON_ERROR);
    expect($decoded['result']['isError'])->toBeFalse()->and($decoded['result']['structuredContent']['page']['path'])->toBe('remote-draft');

    $roBlocked = $this->http
        ->post(
            '/_lapis/mcp',
            body: [
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => ['name' => 'page_create', 'arguments' => ['path' => 'nope', 'title' => 'Nope']],
            ],
            headers: ['Authorization' => 'Bearer lapis_mcp_read_secret_key_123456'],
        )
        ->assertOk();

    expect(json_decode((string) $roBlocked->body, associative: true, flags: JSON_THROW_ON_ERROR)['result']['isError'])->toBeTrue();

    $this->container->get(LapisConfig::class)->mcp = 'read-only';
    $forcedRo = $this->http
        ->post(
            '/_lapis/mcp',
            body: [
                'jsonrpc' => '2.0',
                'id' => 4,
                'method' => 'tools/call',
                'params' => ['name' => 'page_create', 'arguments' => ['path' => 'nope2', 'title' => 'Nope 2']],
            ],
            headers: ['Authorization' => 'Bearer lapis_mcp_full_secret_key_123456'],
        )
        ->assertOk();

    expect(json_decode((string) $forcedRo->body, associative: true, flags: JSON_THROW_ON_ERROR)['result']['isError'])->toBeTrue();
});

it('reports MCP status in Doctor and provides mcp:key and mcp:config console commands', function () {
    $this->container->get(LapisConfig::class)->mcp = true;

    $checksMissing = array_values(array_filter(
        $this->container->get(Doctor::class)->checks(),
        static fn (array $c): bool => 'MCP' === $c[1],
    ));
    expect($checksMissing)->toHaveCount(1)->and($checksMissing[0][0])->toBe('warn');

    putenv('LAPIS_MCP_KEY=lapis_mcp_doctor_key_1234567890');
    $checksOk = array_values(array_filter(
        $this->container->get(Doctor::class)->checks(),
        static fn (array $c): bool => 'MCP' === $c[1],
    ));
    expect($checksOk)->toHaveCount(1)->and($checksOk[0][0])->toBe('ok');

    $this->console->call('mcp:key')->assertSuccess()->assertContains('LAPIS_MCP_KEY=lapis_mcp_');
    $this->console->call('mcp:config')->assertSuccess()->assertContains('"command": "php"')->assertContains('"mcp"');
    $this->console->call('mcp:config --remote')->assertSuccess()->assertContains('/_lapis/mcp')->assertContains('Bearer ${LAPIS_MCP_KEY}');
});
