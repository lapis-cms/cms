<?php

declare(strict_types=1);

use Lapis\Content\PageRepository;
use Lapis\LapisConfig;

use function Tempest\Container\get;

it('searches inside text and richtext blocks with HTML stripped in snippets', function () {
    $this->actingAsEditor();

    $textPage = $this
        ->page('blog/roastery', 'Morning Coffee', type: 'post')
        ->withBlocks(['intro' => ['type' => 'text', 'value' => 'Our artisanal espresso roastery opens at dawn every weekday.']])
        ->page;

    $longPrefix = str_repeat('Background story about mountain trails and alpine huts. ', times: 4);
    $longSuffix = str_repeat(' Additional guide notes for autumn hikers and climbers.', times: 4);
    $richPage = $this
        ->page('blog/alps', 'Mountain Guide', type: 'post')
        ->withBlocks([
            'body' => [
                'type' => 'richtext',
                'value' => "<p>{$longPrefix}</p><p>Discover <strong>glacier</strong> &amp; <em>summit</em> routes safely.</p><p>{$longSuffix}</p>",
            ],
        ])
        ->page;

    $textRes = $this->http->get('/_lapis/api/pages', ['q' => 'ESPRESSO'])->assertOk()->body;
    expect($textRes['items'])->toHaveCount(1);
    expect($textRes['items'][0]['id'])->toBe($textPage->id);
    expect($textRes['items'][0]['match'])->toBe([
        'block' => 'intro',
        'snippet' => 'Our artisanal espresso roastery opens at dawn every weekday.',
        'draft' => false,
    ]);

    $richRes = $this->http->get('/_lapis/api/pages', ['q' => 'glacier'])->assertOk()->body;
    expect($richRes['items'])->toHaveCount(1);
    expect($richRes['items'][0]['id'])->toBe($richPage->id);
    expect($richRes['items'][0]['match']['block'])->toBe('body');
    expect($richRes['items'][0]['match']['draft'])->toBeFalse();
    $snippet = $richRes['items'][0]['match']['snippet'];
    expect($snippet)
        ->toContain('glacier & summit')
        ->not->toContain('<p>')
        ->not->toContain('<strong>')->and(mb_strlen($snippet, encoding: 'UTF-8'))->toBeLessThanOrEqual(110);
});

it('searches inside repeat/JSON blocks and unpublished draft blocks', function () {
    $this->actingAsEditor();

    $repeatPage = $this
        ->page('blog/plans', 'Membership', type: 'post')
        ->withBlocks([
            'tiers' => [
                'type' => 'repeat',
                'value' => [
                    ['title' => 'Starter', 'notes' => '<p>Basic access</p>'],
                    ['title' => 'Expedition Pass', 'notes' => '<p>Includes <strong>telemetry</strong> dashboard</p>'],
                ],
            ],
        ])
        ->page;

    $draftPage = $this
        ->page('blog/secret', 'Roadmap', type: 'post')
        ->withBlocks(['body' => ['type' => 'text', 'value' => 'Published roadmap overview.']])
        ->withDrafts(['body' => ['type' => 'text', 'value' => 'Unpublished quantum milestone preview.']])
        ->page;

    $repeatRes = $this->http->get('/_lapis/api/pages', ['q' => 'telemetry'])->assertOk()->body;
    expect($repeatRes['items'])->toHaveCount(1);
    expect($repeatRes['items'][0]['id'])->toBe($repeatPage->id);
    expect($repeatRes['items'][0]['match']['block'])->toBe('tiers');
    expect($repeatRes['items'][0]['match']['draft'])->toBeFalse();
    expect($repeatRes['items'][0]['match']['snippet'])->toContain('telemetry')->not->toContain('<strong>');

    $draftRes = $this->http->get('/_lapis/api/pages', ['q' => 'quantum'])->assertOk()->body;
    expect($draftRes['items'])->toHaveCount(1);
    expect($draftRes['items'][0]['id'])->toBe($draftPage->id);
    expect($draftRes['items'][0]['match'])->toBe([
        'block' => 'body',
        'snippet' => 'Unpublished quantum milestone preview.',
        'draft' => true,
    ]);
});

it('matches page title, path, and description with null block and supports status filtering', function () {
    $this->actingAsEditor();

    $published = $this
        ->page('blog/sunflower', 'Botanical Notes', type: 'post', status: 'published')
        ->with(['description' => 'Seasonal marigold planting calendar.'])
        ->page;
    $hidden = $this->page('blog/hidden-notes', 'Botanical Draft', type: 'post', status: 'draft')->page;

    $byDesc = $this->http->get('/_lapis/api/pages', ['q' => 'marigold'])->assertOk()->body;
    expect($byDesc['items'])->toHaveCount(1);
    expect($byDesc['items'][0]['id'])->toBe($published->id);
    expect($byDesc['items'][0]['match'])->toBe([
        'block' => null,
        'snippet' => 'Seasonal marigold planting calendar.',
        'draft' => false,
    ]);

    $onlyPublished = $this->http->get('/_lapis/api/pages', ['q' => 'Botanical', 'status' => 'published'])->assertOk()->body;
    expect(array_column($onlyPublished['items'], 'id'))->toBe([$published->id]);

    $onlyDraft = $this->http->get('/_lapis/api/pages', ['q' => 'Botanical', 'status' => 'draft'])->assertOk()->body;
    expect(array_column($onlyDraft['items'], 'id'))->toBe([$hidden->id]);
});

it('scopes content search by locale and excludes trashed pages', function () {
    $config = get(LapisConfig::class);
    $config->locale = 'en';
    $config->locales = ['en' => 'English', 'hu' => 'Magyar'];

    $this->actingAsEditor();

    $en = $this
        ->page('blog/en-tea', 'English Tea', type: 'post')
        ->with(['locale' => 'en'])
        ->withBlocks(['body' => ['type' => 'text', 'value' => 'Bergamot aroma in every cup.']])
        ->page;

    $hu = $this
        ->page('blog/hu-tea', 'Magyar Tea', type: 'post')
        ->with(['locale' => 'hu'])
        ->withBlocks(['body' => ['type' => 'text', 'value' => 'Bergamot ízvilág minden csészében.']])
        ->page;

    $trashed = $this
        ->page('blog/trashed-tea', 'Archived Tea', type: 'post')
        ->with(['locale' => 'en'])
        ->withBlocks(['body' => ['type' => 'text', 'value' => 'Bergamot blend that was trashed.']])
        ->page;

    get(PageRepository::class)->trash($trashed);

    $enOnly = $this->http->get('/_lapis/api/pages', ['q' => 'bergamot', 'locale' => 'en'])->assertOk()->body;
    expect(array_column($enOnly['items'], 'id'))->toBe([$en->id]);

    $huOnly = $this->http->get('/_lapis/api/pages', ['q' => 'bergamot', 'locale' => 'hu'])->assertOk()->body;
    expect(array_column($huOnly['items'], 'id'))->toBe([$hu->id]);

    $allLocales = $this->http->get('/_lapis/api/pages', ['q' => 'bergamot', 'locale' => 'all'])->assertOk()->body;
    expect(array_column($allLocales['items'], 'id'))->toEqualCanonicalizing([$en->id, $hu->id]);

    $none = $this->http->get('/_lapis/api/pages', ['q' => 'nonexistent-keyword-xyz', 'locale' => 'all'])->assertOk()->body;
    expect($none['items'])->toBeEmpty();
});
