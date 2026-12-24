<?php

declare(strict_types=1);

use Lapis\Testing\TestDatabase;

it('allows a confirmed disposable database in the testing environment', function (string $name) {
    expect(static fn () => TestDatabase::guard($name, $name, 'testing'))->not->toThrow(RuntimeException::class);
})->with(['lapis_test', 'shop2_testing', str_repeat('a', times: 58) . '_test']);

it('refuses unsafe database resets before opening a connection', function (string $name, ?string $confirmation, string $environment) {
    TestDatabase::guard($name, $confirmation, $environment);
})->with([
    ['lapis', 'lapis', 'testing'],
    ['lapis_test', null, 'testing'],
    ['lapis_test', 'other_test', 'testing'],
    ['lapis_test', 'lapis_test', 'production'],
    ['lapis_test', 'lapis_test', 'local'],
    ['shop-test_test', 'shop-test_test', 'testing'],
    ['shop_test_live', 'shop_test_live', 'testing'],
    [str_repeat('a', times: 59) . '_test', str_repeat('a', times: 59) . '_test', 'testing'],
])->throws(RuntimeException::class, 'Refusing to reset');
