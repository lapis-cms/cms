<?php

declare(strict_types=1);

use Lapis\Database\Db;
use Lapis\LapisConfig;
use Tempest\Console\Scheduler\SchedulerConfig;

it('backs up the database and uploads into one archive and restores both', function () {
    $this->page('about-us', 'About us')->withBlocks(['body' => 'Original']);
    $file = $this->upload('image.png');
    $stored = $this->paths->uploads(substr($file['url'], strlen('/uploads/')));

    $this->console->call('backup --name=test')->assertSuccess();
    expect($this->paths->storage('backups/test.tar.gz'))->toBeFile();

    // Things change after the backup…
    $this->page('about-us')->withBlocks(['body' => 'Changed']);
    $this->page('new-page', 'New');
    unlink($stored);

    $this->console->call('backup:restore test --force')->assertSuccess()->assertContains('1 uploaded file');

    // …and are back as they were.
    $this->assertPublished('about-us', 'body', 'Original');
    expect($this->container->get(Db::class)->value("SELECT COUNT(*) FROM pages WHERE path = 'new-page'"))->toBe(0)->and($stored)->toBeFile();
});

it('can back up only the database', function () {
    $this->console->call('backup --name=db-only --uploads=false')->assertSuccess();

    expect([...glob($this->paths->storage('backups/db-only.sqlite')), ...glob($this->paths->storage('backups/db-only.json'))])->toHaveCount(1);
    $this->console->call('backup:restore db-only --force')->assertSuccess();
});

it('restores a JSON backup, the one MySQL and PostgreSQL make, into any database', function () {
    $db = $this->container->get(Db::class);
    $this->page('moved', 'Moved')->withBlocks(['body' => 'From elsewhere']);
    $tables = [];

    foreach ($db->tables() as $table) {
        $columns = $db->columns($table);
        $tables[$table] = [
            'columns' => $columns,
            'rows' => array_map(static fn (array $row) => array_map(static fn (string $c) => $row[$c], $columns), $db->all("SELECT * FROM \"{$table}\"")),
        ];
    }

    is_dir($this->paths->storage('backups')) || mkdir($this->paths->storage('backups'), recursive: true);
    file_put_contents($this->paths->storage('backups/moved.json'), json_encode(['lapis_dump' => 1, 'tables' => $tables]));
    $this->page('moved')->withBlocks(['body' => 'Changed here']);

    $this->console->call('backup:restore moved --force')->assertSuccess();

    $this->assertPublished('moved', 'body', 'From elsewhere');
    // New rows get ids after the restored ones (PostgreSQL's sequences are set again).
    $this->page('after-restore', 'After');
    expect($db->value("SELECT COUNT(*) FROM pages WHERE path = 'after-restore'"))->toBe(1);
});

it('keeps only the newest automatic backups', function () {
    $config = $this->container->get(LapisConfig::class);
    $keep = $config->backupKeep;
    mkdir($this->paths->storage('backups'), permissions: 0o775, recursive: true);

    // Older automatic backups and one named backup.
    foreach (range(1, $keep + 3) as $i) {
        touch($this->paths->storage("backups/lapis-2026010{$i}-000000.tar.gz"), time() - (86_400 * (30 - $i)));
    }
    touch($this->paths->storage('backups/manual.tar.gz'), time() - (86_400 * 60));

    $this->console->call('backup')->assertSuccess();

    $auto = glob($this->paths->storage('backups/lapis-*.tar.gz'));
    expect($auto)->toHaveCount($keep)->and($this->paths->storage('backups/manual.tar.gz'))->toBeFile();
});

it('lists backups', function () {
    $this->console->call('backup --name=listing')->assertSuccess();

    $this->console->call('backup:list')->assertSuccess()->assertContains('listing.tar.gz');
});

it('schedules a daily backup', function () {
    $config = $this->container->get(SchedulerConfig::class);
    $names = array_map(fn ($invocation) => $invocation->getCommandName(), $config->scheduledInvocations);

    expect($names)->toContain('backup:daily');
});

it('refuses a missing backup', function () {
    $this->console->call('backup:restore nincs --force')->assertInvalid();
});

it('restores only upload types from a backup, never e.g. a PHP file', function () {
    $this->console->call('backup --name=crafted')->assertSuccess();

    // A backup from elsewhere with a script among the uploads.
    $archive = new PharData($this->paths->storage('backups/crafted.tar.gz'));
    $archive->addFromString('uploads/2026/11/shell.php', '<?php echo "owned";');
    $archive->addFromString('uploads/2026/11/photo.png', 'png bytes');

    $this->console->call('backup:restore crafted --force')->assertSuccess()->assertContains('skipped (not an upload type): uploads/2026/11/shell.php');

    expect($this->paths->uploads('2026/11/shell.php'))
        ->not
        ->toBeFile()
        ->and($this->paths->uploads('2026/11/photo.png'))
        ->toBeFile();
});

it('refuses a backup with files outside the database and uploads', function () {
    $this->console->call('backup --name=outside')->assertSuccess();
    $archive = new PharData($this->paths->storage('backups/outside.tar.gz'));
    $archive->addFromString('pages/owned.php', '<?php echo "owned";');

    $this->console->call('backup:restore outside --force')->assertError()->assertContains('Unexpected file in the backup');
    expect($this->paths->pages('owned.php'))->not->toBeFile();
});

it('rejects missing dump files and mismatched JSON row column counts', function () {
    $missing = $this->paths->storage('backups/does-not-exist.sqlite');
    expect(fn () => Lapis\Database\Dump::open($missing))->toThrow(RuntimeException::class);
    expect($missing)->not->toBeFile();

    $dir = $this->paths->storage('backups');
    $exists = is_dir($dir);
    if (! $exists) {
        mkdir($dir, recursive: true);
    }

    $broken = "{$dir}/broken.json";
    file_put_contents($broken, json_encode(['lapis_dump' => 1, 'tables' => ['pages' => ['columns' => ['id', 'path'], 'rows' => [[1]]]]]));

    $dump = Lapis\Database\Dump::open($broken);
    expect(fn () => iterator_to_array($dump->rows('pages')))->toThrow(RuntimeException::class);
});

it('excludes regenerated variants and _og images from backup archives', function () {
    $file = $this->upload('origin.jpg', self::image(600, 400));
    $this->useImage('images', 'card', $file, 'Card');
    $this->visit('/images'); // generates _variants/

    $ogDir = $this->paths->uploads('_og');
    $ogExists = is_dir($ogDir);
    if (! $ogExists) {
        mkdir($ogDir, permissions: 0o755, recursive: true);
    }
    file_put_contents("{$ogDir}/share.png", self::image(20, 20, 'png'));

    $this->console->call('backup --name=clean')->assertSuccess();

    $archive = new PharData($this->paths->storage('backups/clean.tar.gz'));
    $prefix = "phar://{$archive->getPath()}/";
    $entries = [];

    foreach (new RecursiveIteratorIterator($archive) as $entry) {
        $entries[] = substr($entry->getPathname(), strlen($prefix));
    }

    expect($entries)
        ->toContain("uploads/{$file['path']}")
        ->not->toContain('uploads/_og/share.png');
    expect(array_filter($entries, static fn (string $name): bool => str_starts_with($name, 'uploads/_variants/')))->toBeEmpty();
});

it('flushes LoaderCache and refreshes next-scheduled-publish on backup:restore', function () {
    $loaders = $this->container->get(Lapis\Routing\LoaderCache::class);
    $rule = new Lapis\Routing\Cached(ttl: 60);
    $loaders->put('cached-loader', $rule, ['ok' => true]);

    $this->console->call('backup --name=state --uploads=false')->assertSuccess();
    $this->container->get(Lapis\Content\ScheduledPublishing::class)->schedule('global', time() + 600, null);

    $this->console->call('backup:restore state --force')->assertSuccess();

    expect($loaders->get('cached-loader', $rule))->toBeNull();
    $nextFile = $this->paths->cache('next-scheduled-publish');
    expect(is_file($nextFile) ? trim((string) file_get_contents($nextFile)) : '')->toBeEmpty();
});
