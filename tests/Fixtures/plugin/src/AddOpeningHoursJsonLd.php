<?php

declare(strict_types=1);

namespace Lapis\TestPlugin;

use Lapis\Content\BlockRepository;
use Lapis\Events\PageRendered;
use Tempest\EventBus\EventHandler;

use function array_filter;
use function array_map;
use function array_values;
use function is_array;
use function json_encode;

use const JSON_HEX_TAG;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Adds schema.org OpeningHoursSpecification to every page while the global
 * `opening_hours` block has a published value. Shows how plugins use events.
 */
final readonly class AddOpeningHoursJsonLd
{
    /** The published blocks, where the hours are. */
    public function __construct(
        private BlockRepository $blocks,
    ) {}

    /** Adds the JSON-LD to the page's <head>, once there are hours. */
    #[EventHandler]
    public function __invoke(PageRendered $event): void
    {
        $rows = $this->blocks->value(BlockRepository::GLOBAL, 'opening_hours');

        if (! is_array($rows) || [] === $rows) {
            return;
        }

        $spec = array_values(array_map(
            static fn (array $row) => array_filter([
                '@type' => 'OpeningHoursSpecification',
                'description' => $row['days'],
                'opens' => $row['open'] ?? null,
                'closes' => $row['close'] ?? null,
            ]),
            array_filter($rows, static fn (array $row): bool => true !== ($row['closed'] ?? false)),
        ));

        $json = json_encode(
            ['@context' => 'https://schema.org', '@type' => 'LocalBusiness', 'openingHoursSpecification' => $spec],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG,
        );

        $event->addToHead("<script type=\"application/ld+json\">{$json}</script>\n");
    }
}
