<?php

declare(strict_types=1);

namespace Lapis\Tests\Feature;

use Lapis\Http\PageCache;
use Lapis\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

use function expect;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function preg_match;

/** Pages remember what they read, so a change forgets only the pages that showed it. Writes page files: runs on a copy of the site. */
final class TaggedPageCacheTest extends TestCase
{
    /** The test works on a copy of the site. */
    protected bool $copySite = true;

    /** A record forgets the pages that read its table, and only those. */
    #[Test]
    public function dataChangesForgetOnlyThePagesThatReadTheTable(): void
    {
        $this->asGuest();
        $this->visit('/products')->assertOk();
        $this->visit('/contact')->assertOk();
        $this->assertCached('products')->assertCached('contact');

        $mat = $this->table('products')->create(['name' => 'Mat', 'price' => 30]);

        $this->assertNotCached('products')->assertCached('contact');
        $this->assertSeeText($this->visit('/products'), 'Mat');
        $this->assertCached('products');

        $this->table('products')->update($mat['id'], ['name' => 'Yoga mat']);

        $this->assertNotCached('products')->assertCached('contact');
    }

    /** A #[Cached(tables:)] loader's hit reads no table: its tables tag the page all the same. */
    #[Test]
    public function cachedLoadersTagThePageWithTheirTables(): void
    {
        $this->table('products')->create(['name' => 'Mat', 'price' => 30]);
        $this->asGuest();
        $this->visit('/products/mat')->assertOk();
        $this->container->get(PageCache::class)->flush();
        // Rendered again from the loader cache, no query.
        $this->visit('/products/mat')->assertOk();
        $this->assertCached('products/mat');

        $this->table('products')->create(['name' => 'Bolster', 'price' => 20]);

        $this->assertNotCached('products/mat');
    }

    /** A page's own blocks forget that page and the pages listing pages; other pages stay. */
    #[Test]
    public function publishingAPagesBlocksForgetsThatPageAndListings(): void
    {
        $contact = $this->page('contact')->page;
        $this->asGuest();
        $this->visit('/contact')->assertOk();
        $this->visit('/blog')->assertOk();
        $this->visit('/products')->assertOk();

        $this->actingAsEditor();
        $this->api()->saveBlock($contact->scope(), 'title', 'Write to us');
        $this->api()->publish()->assertOk();
        $this->asGuest();

        $this->assertNotCached('contact')->assertNotCached('blog')->assertCached('products');
        $this->assertSeeText($this->visit('/contact'), 'Write to us');
    }

    /** $cms->cacheTag() of a page's own, forgotten by PageCache::invalidateTag(). */
    #[Test]
    public function customTagsAreInvalidatedSelectively(): void
    {
        $this->writePage('promo', "<?php\n\n\$cms->cacheTag('promo', 'pricing');\n?>\n<x-layout><h1>Promo</h1></x-layout>\n");
        $this->asGuest();
        $this->visit('/promo')->assertOk();
        $this->visit('/contact')->assertOk();

        $this->container->get(PageCache::class)->invalidateTag('pricing');

        $this->assertNotCached('promo')->assertCached('contact');
    }

    /** flush() empties every page and the tag index. */
    #[Test]
    public function flushEmptiesThePagesAndTheTagIndex(): void
    {
        $this->asGuest();
        $this->visit('/products')->assertOk();
        $this->visit('/contact')->assertOk();
        expect($this->paths->cache('pages', '_tags'))->toBeDirectory();

        $this->container->get(PageCache::class)->flush();

        $this->assertNotCached('products')->assertNotCached('contact');
        expect(is_dir($this->paths->cache('pages', '_tags')))->toBeFalse();
    }

    /** A tagged cached page still gets a fresh nonce on every hit, before and after an invalidation. */
    #[Test]
    public function taggedPagesKeepFreshCspNonces(): void
    {
        $this->writePage('csp', <<<'PHP'
        <?php

        $count = $cms->data('products')->count();
        ?>
        <x-layout><p>{{ $count }}</p><script nonce="{{ $cms->nonce() }}">window.ok = true;</script></x-layout>
        PHP);
        file_put_contents($this->paths->pages('csp', '_middleware.php'), <<<'PHP'
        <?php

        return [new Lapis\Middleware\Headers(['Content-Security-Policy' => "script-src 'self' {nonce}"])];
        PHP);
        $this->asGuest();

        $nonces = [];

        foreach ([null, 'hit', 'invalidate', null, 'hit'] as $expected) {
            if ('invalidate' === $expected) {
                $this->table('products')->create(['name' => 'Bolster', 'price' => 20]);
                $this->assertNotCached('csp');

                continue;
            }

            $response = $this->visit('/csp')->assertOk();
            expect($response->response->getHeader('X-Lapis-Cache')?->first())->toBe($expected);
            $matches = [];
            preg_match("/'nonce-([^']+)'/", (string) $response->response->getHeader('Content-Security-Policy')?->first(), $matches);
            $nonce = $matches[1] ?? '';
            expect($nonce)
                ->not->toBeEmpty()
                ->not->toBeIn($nonces)->and((string) $response->body)->toContain("<script nonce=\"{$nonce}\">window.ok = true;</script>");
            $nonces[] = $nonce;
        }
    }

    /** A page file in a folder of its own (pages/{name}/index.php). */
    private function writePage(string $name, string $template): void
    {
        $dir = $this->paths->pages($name);
        is_dir($dir) || mkdir($dir, permissions: 0o775, recursive: true);
        file_put_contents("{$dir}/index.php", $template);
    }
}
