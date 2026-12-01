<?php

declare(strict_types=1);

namespace Lapis\Tests\Feature;

use Lapis\Data\DataRegistry;
use Lapis\Data\DataSchema;
use Lapis\Data\DataValidationFailed;
use Lapis\Database\Db;
use Lapis\Plugins\PluginRegistry;
use Lapis\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function expect;
use function file_get_contents;
use function file_put_contents;
use function str_replace;
use function time;
use function touch;
use function unlink;

/** Changes data/*.php, so it runs on a copy of the fixture site. */
final class DocumentCollectionTest extends TestCase
{
    /** The test works on a copy of the site. */
    protected bool $copySite = true;

    /** A document collection keeps its records in one table and still filters and sorts by columns. */
    #[Test]
    public function documentsShareOneTableAndQueryLikeColumns(): void
    {
        $faq = $this->table('faq');
        $a = $faq->create(['question' => 'How long does it take?', 'answer' => 'One hour.', 'priority' => 2]);
        $faq->create(['question' => 'Where are you?', 'priority' => 5]);
        $faq->create(['question' => 'How long does it take?', 'priority' => 1]);

        expect($a)
            ->toMatchArray(['question' => 'How long does it take?', 'slug' => 'how-long-does-it-take', 'priority' => 2])
            ->and($a)
            ->not->toHaveKey('data')
            ->not->toHaveKey('collection');

        $rows = $faq->where('priority', '>', 1)->orderBy('priority', 'desc')->get();
        expect(array_column($rows, 'question'))
            ->toBe(['Where are you?', 'How long does it take?'])
            ->and($faq->findBy('slug', 'how-long-does-it-take-2')['priority'])
            ->toBe(1) // unique within the collection
            ->and($faq->search('where')->count())
            ->toBe(1)
            ->and(array_column($faq->get(), 'sort'))
            ->toBe([10, 20, 30]);

        // A partial update keeps the other fields.
        $updated = $faq->update($a['id'], ['answer' => 'About one hour.']);
        expect($updated)->toMatchArray(['question' => 'How long does it take?', 'answer' => 'About one hour.', 'priority' => 2]);

        $faq->delete($a['id']);
        expect($faq->count())->toBe(2)->and($this->container->get(Db::class)->value('SELECT COUNT(*) FROM data_documents'))->toBe(2);

        // Another table's rows are separate.
        expect($this->table('products')->count())->toBe(0);
    }

    /** Documents are validated like table rows. */
    #[Test]
    public function validationWorksTheSame(): void
    {
        expect(fn () => $this->table('faq')->create(['answer' => 'Without a question']))->toThrow(DataValidationFailed::class);
    }

    /** Adding or changing fields needs no migration; dropping the collection needs --force. */
    #[Test]
    public function changingFieldsNeedsNoMigrationAndRemovingTheCollectionWaitsForForce(): void
    {
        $this->table('faq')->create(['question' => 'Is there parking?', 'priority' => 3]);

        $file = $this->paths->root('data/faq.php');
        file_put_contents($file, str_replace(
            "'priority' => new Integer('Priority'),",
            replace: "'featured' => new \\Lapis\\Data\\Columns\\Toggle('Featured'),",
            subject: (string) file_get_contents($file),
        ));
        touch($file, time() + 5);
        $this->reload()->autoMigrate();

        $this->console->call('data:status')->assertSuccess()->assertDoesNotContain('--force');
        $row = $this->table('faq')->first();
        expect($row['question'])
            ->toBe('Is there parking?')
            ->and($row['featured'])
            ->toBeFalse()
            ->and($row)
            ->not->toHaveKey('priority');

        unlink($file);
        $this->reload()->autoMigrate();
        expect($this->container->get(Db::class)->value('SELECT COUNT(*) FROM data_documents'))->toBe(1);

        $this->console->call('data:status')->assertSuccess()->assertContains('faq')->assertContains('--force');
        $this->console->call('data:migrate --force')->assertSuccess();
        expect($this->container->get(Db::class)->value('SELECT COUNT(*) FROM data_documents'))->toBe(0);
    }

    /** Partial updates keep toggle values stored as 0/1 so where() and whereIn() keep matching. */
    #[Test]
    public function toggleFieldsSurvivePartialUpdatesAndWhereIn(): void
    {
        $file = $this->paths->root('data/faq.php');
        file_put_contents($file, str_replace(
            "'priority' => new Integer('Priority'),",
            replace: "'featured' => new \\Lapis\\Data\\Columns\\Toggle('Featured'),",
            subject: (string) file_get_contents($file),
        ));
        touch($file, time() + 5);
        $this->reload()->autoMigrate();

        $faq = $this->table('faq');
        $yes = $faq->create(['question' => 'Featured question', 'featured' => true]);
        $faq->create(['question' => 'Regular question', 'featured' => false]);

        $faq->update($yes['id'], ['answer' => 'Updated answer']);

        $raw = (string) $this->container->get(Db::class)->value('SELECT data FROM data_documents WHERE id = ?', [$yes['id']]);
        expect($raw)
            ->toContain('"featured":1')
            ->and($faq->where('featured', true)->count())
            ->toBe(1)
            ->and($faq->whereIn('featured', [true])->count())
            ->toBe(1)
            ->and($faq->whereIn('featured', [false])->count())
            ->toBe(1);
    }

    /** Reads lapis/data again, as a new request would. */
    private function reload(): DataSchema
    {
        $registry = new DataRegistry($this->paths, $this->container->get(PluginRegistry::class));
        $this->container->singleton(DataRegistry::class, $registry);
        $schema = new DataSchema($this->container->get(Db::class), $registry);
        $this->container->singleton(DataSchema::class, $schema);

        return $schema;
    }
}
