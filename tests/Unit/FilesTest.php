<?php

declare(strict_types=1);

use Lapis\Support\Files;

use function Tempest\Support\Filesystem\create_temporary_directory;
use function Tempest\Support\Filesystem\delete_directory;

beforeEach(function () {
    $this->parent = create_temporary_directory();
    $this->folder = "{$this->parent}/views";
    mkdir("{$this->folder}/nested", recursive: true);
    file_put_contents("{$this->folder}/a.php", data: 'a');
    file_put_contents("{$this->folder}/nested/b.php", data: 'b');
});

afterEach(fn () => delete_directory($this->parent));

it('deletes a folder and leaves nothing beside it', function () {
    Files::deleteDirectory($this->folder);

    expect(scandir($this->parent))->toBe(['.', '..']);
});

it('does nothing for a folder that does not exist', function () {
    Files::deleteDirectory("{$this->parent}/missing");

    expect(is_dir("{$this->parent}/missing"))->toBeFalse();
});

it('clears what an interrupted run left behind', function () {
    mkdir("{$this->folder}.old-1a2b3c4d");
    file_put_contents("{$this->folder}.old-1a2b3c4d/c.php", data: 'c');

    Files::deleteDirectory($this->folder);

    expect(scandir($this->parent))->toBe(['.', '..']);
});

it('deletes a folder while another process keeps writing to it', function () {
    // As a site with visitors: compiled views land in the folder while cache:clear empties it.
    $stop = "{$this->parent}/stop";
    $writer = proc_open(
        [
            PHP_BINARY,
            '-r',
            'for ($i = 0; ! file_exists($argv[2]) && $i < 2000000; $i++) { @mkdir($argv[1], recursive: true); @file_put_contents("{$argv[1]}/" . ($i % 500) . ".php", "x"); }',
            $this->folder,
            $stop,
        ],
        [],
        $_pipes,
    );

    try {
        for ($round = 0; $round < 100; $round++) {
            usleep(1_000);
            Files::deleteDirectory($this->folder);
        }

        expect(proc_get_status($writer)['running'])->toBeTrue();
    } finally {
        touch($stop);
        proc_close($writer);
    }
});
