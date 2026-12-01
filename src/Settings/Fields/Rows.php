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
     * A row field that is itself Rows is a bug in the site's or plugin's code (SiteCodeWasInvalid).
     */
    public function __construct(string $label, array $fields, array $default = [], ?string $help = null, string $group = self::GENERAL)
    {
        foreach ($fields as $key => $field) {
            if ('list' === $field->type) {
                throw new SiteCodeWasInvalid("Row field {$key} of {$label} must be a single " . Field::class);
            }
        }

        parent::__construct('list', $label, $default, $help, $group, fields: $fields);
    }
}
