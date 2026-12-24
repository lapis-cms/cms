<?php

declare(strict_types=1);

use Lapis\View\CompiledViews;

use function Tempest\Support\Filesystem\create_temporary_directory;
use function Tempest\Support\Filesystem\delete_directory;

beforeEach(function () {
    $this->root = create_temporary_directory();
    $this->views = new CompiledViews($this->root);
    mkdir($this->views->directory());
    file_put_contents("{$this->views->directory()}/a.php", data: 'a');
});

afterEach(fn () => delete_directory($this->root));

it('starts a new folder and keeps the old one for the requests being served', function () {
    $old = $this->views->directory();
    touch($old, time() - 3600); // nothing has been compiled for an hour

    $this->views->clear();
    $this->views->clear(); // twice in a row, as deploy and a hand-run cache:clear

    expect($this->views->directory())->not->toBe($old)->and("{$old}/a.php")->toBeFile();
});

it('gives every request the same folder until it is cleared', function () {
    $this->views->clear();

    expect(new CompiledViews($this->root)->directory())->toBe($this->views->directory());
});

it('deletes a folder that was replaced more than a minute ago', function () {
    $old = $this->views->directory();
    $this->views->clear();
    touch($old, time() - 61);

    $this->views->clear();

    expect($old)->not->toBeDirectory();
});
