<?php

declare(strict_types=1);

namespace Lapis\Tests\Feature;

use Lapis\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

use function unlink;

/** Removes a fixture page, so it runs on a copy of the fixture site. */
final class PluginPagesTest extends TestCase
{
    /** These tests add and remove site pages, so they run on a copy of the site. */
    protected bool $copySite = true;

    /** The plugin's page answers until the site has its own. */
    #[Test]
    public function thePluginPageShowsWhenTheSiteHasNone(): void
    {
        unlink($this->paths->pages('opening-hours.php'));

        $response = $this->visit('/opening-hours')->assertOk()->assertSee('<title>Opening hours</title>')->assertNotSee('hours-note');
        $this->assertSeeText($response, 'Opening hours coming soon.');
    }
}
