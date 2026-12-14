<?php

declare(strict_types=1);

namespace Lapis\Settings\Fields;

use Lapis\Settings\Field;
use Lapis\SiteCodeWasInvalid;

/**
 * Repeatable rows of sub fields, e.g. social links:
 *   new Rows('Social links', fields: ['label' => new Text('Name'), 'url' => new Url('URL')])
 */
final class Rows extends Field
{
    /**
     * @param array<string, Field> $fields the fields of one row
     * @param list<array<string, mixed>> $default
     *
     * A row field that is itself Rows, or is translatable on its own, is a bug in the site's or plugin's code (SiteCodeWasInvalid).
     */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config.
    public function __construct(string $label, array $fields, array $default = [], ?string $help = null, string $group = self::GENERAL, bool $translatable = false)
    {
        foreach ($fields as $key => $field) {
            if ('list' === $field->type) {
                throw new SiteCodeWasInvalid("Row field {$key} of {$label} must be a single " . Field::class);
            }

            if ($field->translatable) {
                throw new SiteCodeWasInvalid("Row field {$key} of {$label} cannot be translatable: make the Rows field translatable instead.");
            }
        }

        parent::__construct('list', $label, $default, $help, $group, fields: $fields, translatable: $translatable);
    }
}
