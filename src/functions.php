<?php

declare(strict_types=1);

namespace Lapis;

use InvalidArgumentException;
use Lapis\View\Cms;
use Tempest\Http\Request;

use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function Tempest\Container\get;

/** The per-request CMS view helper. */
function cms(): Cms
{
    return get(Cms::class);
}

/** Global setting value. */
function setting(string $key, mixed $default = null): mixed
{
    return namespace\cms()->setting($key, $default);
}

/** Versioned URL of a file in /assets. */
function asset(string $path): string
{
    return namespace\cms()->asset($path);
}

/**
 * Checks the input of a page function (a request's body and query, or an
 * array) by form fields (Lapis\Forms\Fields, the usual choice for a form) or
 * by data table columns (Lapis\Data\Columns, e.g. before writing a record);
 * the two can be mixed. Throws DataValidationFailed: the page answers 422, as
 * JSON (route files, JSON requests) or by rendering the page again with
 * $errors (by field) and $old (the sent values).
 *
 *   use Lapis\Forms\Fields\{Email, Text};
 *
 *   $send = #[Post] function (Request $request) {
 *       $values = validate($request, [
 *           'name' => new Text('Name', required: true),
 *           'email' => new Email('E-mail', required: true),
 *       ]);
 *       …
 *   };
 *
 * @param Request|array<array-key, mixed> $input
 * @param array<string, Forms\FormField|Data\Column>|Data\Table $columns
 * @return array<string, mixed> the cleaned values
 *
 * @throws Data\DataValidationFailed the messages by field
 * @throws InvalidArgumentException a column that is neither a form field nor a data column
 */
function validate(Request|array $input, array|Data\Table $columns): array
{
    if ($input instanceof Request) {
        $input = [...$input->query, ...$input->body];
    }

    if ($columns instanceof Data\Table) {
        return $columns->check($input);
    }

    $values = [];
    $errors = [];
    $dataColumns = array_filter($columns, static fn (mixed $column): bool => $column instanceof Data\Column);

    // Checked: the page function is the site's code.
    /** @var mixed $field */
    foreach ($columns as $name => $field) {
        if (! $field instanceof Forms\FormField) {
            if (! $field instanceof Data\Column) {
                throw new InvalidArgumentException("validate(): '{$name}' must be a form field or a data column.");
            }

            continue; // the data columns are checked together, below
        }

        /** @var mixed $value */
        [$value, $error] = $field->validate($input[$name] ?? null);
        $values[$name] = $value;

        if (null !== $error) {
            $errors[$name] = $error;
        }
    }

    if ([] !== $dataColumns) {
        try {
            $values = [...$values, ...new Data\Table('', $dataColumns)->check($input)];
        } catch (Data\DataValidationFailed $failure) {
            $errors = [...$errors, ...$failure->errors];
        }
    }

    if ([] !== $errors) {
        throw new Data\DataValidationFailed($errors);
    }

    // In the order the fields were given.
    return [...array_intersect_key(array_fill_keys(array_keys($columns), value: null), $values), ...$values];
}
