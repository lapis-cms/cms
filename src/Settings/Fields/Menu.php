<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;

/** A navigation menu: rows of label + link ($cms->menu() falls back to it). */
final class Menu extends Field
{
    /** @param list<array{label: string, url: string}> $default */
    public function __construct(string $label, array $default = [], ?string $help = null, string $group = 'lapis.settings.navigation', bool $translatable = false)
    {
        parent::__construct(
            'list',
            $label,
            $default,
            $help,
            $group,
            fields: [
                'label' => new Text('Label'),
                'url' => new Url('Link'),
            ],
            translatable: $translatable,
        );
    }
}
