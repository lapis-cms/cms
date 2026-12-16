<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\SiteCodeWasInvalid;

use function array_diff;
use function array_keys;
use function array_merge;
use function in_array;
use function max;
use function preg_match;

/**
 * A form, declared like a Tempest config in the site's forms/ folder (forms/contact.php):
 *
 *   use Lapis\Forms\{FieldGroup, Form};
 *   use Lapis\Forms\Fields\{Checkbox, Email, Text, Textarea};
 *
 *   return new Form(
 *       title: 'Contact',
 *       fields: [
 *           'name' => new Text('Your name', required: true, autocomplete: 'name'),
 *           'email' => new Email('Your e-mail', required: true),
 *           'message' => new Textarea('Message', required: true),
 *           'privacy' => new Checkbox('I accept the privacy policy', required: true),
 *       ],
 *       groups: [new FieldGroup(['name', 'email'], class: 'two')],   // showWhen: ['…' => …] on a field or group too
 *       submit: 'Send',
 *       submitClass: 'btn',
 *       successTitle: 'Thank you!',
 *       successText: 'We will get back to you soon.',
 *       notifySetting: 'email',              // the address in a setting, and/or notify: ['hello@example.com']
 *       webhooks: ['https://hooks.example.com/…'],
 *       retentionDays: 365,
 *   );
 *
 * In a template: <x-form name="contact" class="contact-form" />. Labels,
 * help texts, the button and the success message are editable on the page.
 */
// @mago-expect lint:kan-defect,cyclomatic-complexity a definition that checks its fields, groups, steps and webhooks as it is made, and which of its fields showWhen hides.
final class Form
{
    /** Set by the registry from the file name (forms/contact.php → contact). */
    public string $name = '';

    /** @var array<string, FormField> */
    public readonly array $fields;

    /** Submissions older than this are deleted (GDPR: keep personal data only as long as needed). */
    public readonly int $retentionDays;

    /** Submissions per IP within 10 minutes. */
    public readonly int $rateLimit;

    /**
     * @param array<string, FormField> $fields name => field (Lapis\Forms\Fields)
     * @param list<FieldGroup> $groups fields shown side by side
     * @param list<string> $notify e-mail addresses to notify of each submission
     * @param list<string> $webhooks https URLs that get each submission as JSON
     * @param list<Step> $steps
     *
     * A field, group or webhook that is not allowed is a bug in the site's code (SiteCodeWasInvalid).
     */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the title and fields are needed.
    public function __construct(
        public readonly string $title,
        array $fields,
        public readonly array $groups = [],
        /** The button's text; null: the translated default ("Send"). Editable on the page. */
        public readonly ?string $submit = null,
        public readonly ?string $submitClass = null,
        public readonly ?string $successTitle = null,
        public readonly ?string $successText = null,
        public readonly ?string $successClass = null,
        public readonly ?string $successTitleClass = null,
        public readonly array $notify = [],
        /** E-mail to the address in this global setting (e.g. 'email'). */
        public readonly ?string $notifySetting = null,
        public readonly array $webhooks = [],
        int $retentionDays = 365,
        int $rateLimit = 5,
        /** The form in steps, each field in one of them (Back and Next in the browser). */
        public readonly array $steps = [],
    ) {
        // Checked: forms/*.php are the site's code, not typed by anything.
        /** @var mixed $field */
        foreach ($fields as $name => $field) {
            if (! $field instanceof FormField) {
                throw new SiteCodeWasInvalid("Field {$name} of form {$title} must be a " . FormField::class . ' (see Lapis\\Forms\\Fields)');
            }

            $matched = 1 === preg_match('/^[a-z][a-z0-9_]*$/', $name);

            if (! $matched) {
                throw new SiteCodeWasInvalid("Invalid field name: {$name}");
            }

            $field->name = $name;
        }

        foreach ([...$groups, ...$steps] as $part) {
            if (array_diff($part->fields, array_keys($fields)) !== []) {
                throw new SiteCodeWasInvalid("Form {$title}: a group or step must list its own fields");
            }
        }

        $stepped = [];

        foreach ($steps as $step) {
            $stepped[] = $step->fields;
        }

        $stepped = array_merge(...$stepped);

        if ([] !== $steps && array_diff(array_keys($fields), $stepped) !== []) {
            throw new SiteCodeWasInvalid("Form {$title}: every field must be in one of its steps");
        }

        foreach ($webhooks as $url) {
            $matched = 1 === preg_match('#^https://#i', $url);

            if (! $matched) {
                throw new SiteCodeWasInvalid("Webhook URLs must use https: {$url}");
            }
        }

        $this->fields = $fields;
        $this->retentionDays = max(1, $retentionDays);
        $this->rateLimit = max(1, $rateLimit);
    }

    /**
     * @param array<array-key, mixed> $input the request body: only the form's fields are read
     * @return array{0: array<string, mixed>, 1: array<string, string>} [clean values, errors by field]
     */
    public function validate(array $input): array
    {
        $values = [];
        $errors = [];

        foreach ($this->fields as $name => $field) {
            // Hidden by showWhen: neither checked nor kept, and empty for the conditions after it.
            if (! $this->shows($name, $input)) {
                unset($input[$name]);

                continue;
            }

            /** @var mixed $value */
            [$value, $error] = $field->validate($input[$name] ?? null);
            $values[$name] = $value;

            if (null !== $error) {
                $errors[$name] = $error;
            }
        }

        return [$values, $errors];
    }

    /**
     * Whether a field is shown for these values: its own showWhen, its groups' and its step's all match.
     *
     * @param array<array-key, mixed> $input
     *
     * @mutation-free
     */
    public function shows(string $name, array $input): bool
    {
        foreach ([...$this->groups, ...$this->steps] as $part) {
            if (in_array($name, $part->fields, strict: true) && ! FormField::matches($part->showWhen, $input)) {
                return false;
            }
        }

        return FormField::matches($this->fields[$name]->showWhen ?? [], $input);
    }

    /** The field the visitor's e-mail address is in (for Reply-To). */
    public function emailField(): ?string
    {
        foreach ($this->fields as $name => $field) {
            if ('email' === $field->type) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Whether the form has at least one File upload field.
     *
     * @mutation-free
     */
    public function hasFiles(): bool
    {
        return [] !== $this->fileFields();
    }

    /**
     * All File upload fields of the form, keyed by field name.
     *
     * @return array<string, Fields\File>
     *
     * @mutation-free
     */
    public function fileFields(): array
    {
        $files = [];

        foreach ($this->fields as $name => $field) {
            if (! $field instanceof Fields\File) {
                continue;
            }

            $files[$name] = $field;
        }

        return $files;
    }
}
