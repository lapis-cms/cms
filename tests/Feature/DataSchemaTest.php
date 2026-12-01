<?php

declare(strict_types=1);

namespace Lapis\Tests\Feature;

use Lapis\Data\DataRegistry;
use Lapis\Data\DataSchema;
use Lapis\Database\Db;
use Lapis\Plugins\PluginRegistry;
use Lapis\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

use function expect;
use function file_get_contents;
use function file_put_contents;
use function str_replace;
use function time;
use function touch;

/** Changes data/*.php, so it runs on a copy of the fixture site. */
final class DataSchemaTest extends TestCase
{
    /** These tests change data/*.php, so they run on a copy of the site. */
    protected bool $copySite = true;

    /** A new column is added at once, a removed one only with --force. */
    #[Test]
    public function newColumnsAreAddedAndRemovedOnesWaitForForce(): void
    {
        $this->table('products')->create(['name' => 'Single', 'price' => 12_000]);

        // Add "duration", remove "contact".
        $file = $this->paths->root('data/products.php');
        $source = str_replace("'contact' => new Email('Contact e-mail'),", replace: "'duration' => new Integer('Duration (minutes)'),", subject: (string) file_get_contents($file));
        file_put_contents($file, $source);
        touch($file, time() + 5);

        $schema = $this->reload();
        $schema->autoMigrate();

        $columns = fn () => $this->container->get(Db::class)->columns('data_products');
        expect($columns())->toContain('duration')->toContain('contact'); // nothing is dropped on its own

        $this->console->call('data:status')->assertSuccess()->assertContains('products.contact')->assertContains('--force');

        $this->console->call('data:migrate')->assertSuccess()->assertContains('1 drops pending');
        expect($columns())->toContain('contact');

        $this->console->call('data:migrate --force')->assertSuccess();
        expect($columns())
            ->not
            ->toContain('contact')
            ->and($this->table('products')->first()['name'])
            ->toBe('Single'); // the data stays
    }

    /** make:table writes a definition the site can edit. */
    #[Test]
    public function makeTableWritesADefinition(): void
    {
        $this->console->call('make:table events')->assertSuccess();

        expect($this->paths->root('data/events.php'))->toBeFile();
        $this->reload()->apply(destructive: false);
        expect($this->table('events')->create(['name' => 'Open day'])['slug'])->toBe('open-day');
    }

    /** A fresh schema checker, reading the definitions again. */
    private function reload(): DataSchema
    {
        // The registry caches the definitions of this request.
        $registry = new DataRegistry($this->paths, $this->container->get(PluginRegistry::class));
        $this->container->singleton(DataRegistry::class, $registry);
        $schema = new DataSchema($this->container->get(Db::class), $registry);
        $this->container->singleton(DataSchema::class, $schema);

        return $schema;
    }
}
