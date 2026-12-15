<?php

declare(strict_types=1);

use Tempest\Http\Status;

it('exports a table as a re-importable CSV', function () {
    $this->actingAsEditor();
    $products = $this->table('products');
    $products->create(['name' => 'Pass', 'price' => '-5', 'available' => false]);
    $products->create(['name' => '=HYPERLINK("x")', 'category' => 'yoga']);

    $response = $this->http->get('/_lapis/api/data/export', ['table' => 'products'])->assertOk();
    $csv = (string) $response->body;

    expect($csv)
        ->toStartWith("\xEF\xBB\xBFname;slug;price;category;image;description;available;contact\n")
        ->toContain("Pass;pass;-5;;;;0;\n") // numbers stay numbers, in creation order
        ->toContain("'=HYPERLINK"); // no formulas in a spreadsheet
    $response
        ->assertHeaderMatches('Content-Disposition', 'attachment; filename="products-%d-%d-%d.csv"')
        ->assertHeaderContains('Cache-Control', 'private, no-store');

    $this->http->get('/_lapis/api/data/export', ['table' => 'nincs'])->assertNotFound();

    // The same file imports again, the formula guard undone.
    $copy = $this->table('products');
    $copy->importCsv($csv);
    expect(array_column($copy->get(), 'name'))->toContain('=HYPERLINK("x")')->and($copy->count())->toBe(4);
});

it('imports comma and semicolon files, with or without BOM', function (string $csv) {
    $result = $this->table('products')->importCsv($csv);

    expect($result)->toMatchArray(['imported' => 2, 'errors' => [], 'ignored' => ['color']]);
    expect(array_column($this->table('products')->get(), 'price', 'name'))->toBe(['Pass' => 55_000, 'Álom' => null]);
})->with([
    'comma' => ["name,price,color\nPass,55000,red\nÁlom,,blue\n"],
    'semicolon + BOM' => ["\xEF\xBB\xBFname;price;color\r\nPass;55000;red\r\n\r\nÁlom;;blue\r\n"],
]);

it('imports nothing when a row is invalid, and tells which', function () {
    $products = $this->table('products');
    $csv = "name;price;contact\nOne;1;a@b.hu\n;2;a@b.hu\nThree;lots;nope\n";

    $result = $products->importCsv($csv);

    expect($result['imported'])
        ->toBe(0)
        ->and($result['errors'])
        ->toHaveCount(2)
        ->and($result['errors'][0])
        ->toMatchArray(['row' => 3])
        ->and(array_keys($result['errors'][1]['errors']))
        ->toBe(['price', 'contact'])
        ->and($products->count())
        ->toBe(0);

    expect(fn () => $products->importCsv("colour\nred\n"))->toThrow(InvalidArgumentException::class);
});

it('checks without storing on a dry run', function () {
    expect($this->table('products')->importCsv("name\nA\nB\n", dryRun: true)['imported'])->toBe(2)->and($this->table('products')->count())->toBe(0);
});

it('imports through the API: auth, token, body, upload and size', function () {
    $this->http->post('/_lapis/api/data/import', "name\nA\n", ['table' => 'products'])->assertStatus(Status::UNAUTHORIZED);

    $this->actingAsEditor();
    $csv = "name;price\nA;1\nB;2\n";
    $token = $this->container->get(Lapis\Auth\Auth::class)->token();

    $this->api()->post('data/import', [], withToken: false)->assertForbidden();
    $this->http->post('/_lapis/api/data/import', $csv, ['table' => 'products'], ['X-Lapis-Token' => $token])->assertOk()->assertJsonContains(['ok' => true, 'imported' => 2]);
    expect($this->table('products')->count())->toBe(2);

    $this->http
        ->post('/_lapis/api/data/import', "name,price\n,5\n", ['table' => 'products'], ['X-Lapis-Token' => $token])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT)
        ->assertJsonContains(['ok' => false]);

    $this->http->post('/_lapis/api/data/import', str_repeat('x', times: 5_242_881), ['table' => 'products'], ['X-Lapis-Token' => $token])->assertStatus(Status::CONTENT_TOO_LARGE);
    $this->http->post('/_lapis/api/data/import', $csv, ['table' => 'nincs'], ['X-Lapis-Token' => $token])->assertNotFound();
});

it('exports and imports from the console', function () {
    $this->table('products')->create(['name' => 'Pass', 'price' => 5]);
    $file = sys_get_temp_dir() . '/lapis-products-' . uniqid() . '.csv';

    $this->console->call("data:export products --output={$file}")->assertSuccess();
    expect(file_get_contents($file))->toContain('Pass;pass;5');

    $this->console->call("data:import products {$file} --dry-run")->assertSuccess()->assertContains('1 rows are valid');
    expect($this->table('products')->count())->toBe(1);

    $this->console->call("data:import products {$file}")->assertSuccess()->assertContains('1 rows imported');
    expect($this->table('products')->count())->toBe(2);

    file_put_contents($file, data: "name;price\nBad;lots\n");
    $this->console->call("data:import products {$file}")->assertError()->assertContains('Row 2: price');
    $this->console->call("data:import nincs {$file}")->assertExitCode(Tempest\Console\ExitCode::INVALID);
    unlink($file);
});
