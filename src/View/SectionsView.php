<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\Sections\Section;
use Lapis\Support\Html;
use Lapis\Support\Value;

use function array_filter;
use function in_array;
use function is_scalar;
use function Tempest\Intl\translate;

use const ARRAY_FILTER_USE_BOTH;

/**
 * A list of sections on a page: <x-sections name="body" :allow="['hero', 'text']" :max="12" :default="['hero']">.
 *
 * Its own block (type "sections") stores the sections in order as {id, type};
 * each section's fields are ordinary blocks named "{name}.{id}.{field}" in the
 * same scope, as a repeat item's are. Default sections (from :default) get the
 * ids d0, d1, … and show their data until edited.
 */
final readonly class SectionsView
{
    /** The id of the hidden template sections the editor copies for a new one. */
    public const string TEMPLATE_ID = '__new__';

    /** The attributes of <x-sections> that are not the list element's. */
    private const array OWN = ['name', 'allow', 'max', 'default', 'tag', 'item-tag', 'item-class', 'global'];

    // @mago-expect lint:excessive-parameter-list a view of one list: every value its template tag needs, made in one place (Cms::sections()).
    /** The list's name and scope, its sections, the default sections' data, the types it allows (their Sections while editing), its limit, whether the page is edited and has a draft of the list, and the template's attributes. */
    public function __construct(
        public string $name,
        public string $scope,
        /** @var list<array{id: string, type: string}> */
        public array $items,
        /** @var array<string, array<string, mixed>> default data per default id */
        public array $defaults,
        /** @var list<string> */
        public array $allowed,
        /** @var array<string, Section> the allowed types' definitions, for the editor (empty for visitors) */
        public array $sections,
        public ?int $max,
        public bool $editing,
        public bool $hasDraft,
        /** @var array<string, mixed> */
        public array $attributes,
    ) {}

    /** @return array<string, mixed> the data a section's fields fall back to */
    public function data(string $id): array
    {
        return $this->defaults[$id] ?? [];
    }

    /** The list's opening tag, with what the editor needs while editing. */
    public function open(): string
    {
        $attributes = array_filter(
            $this->attributes,
            static fn (mixed $v, string $k): bool => ! in_array($k, self::OWN, strict: true) && (is_scalar($v) || null === $v),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($this->editing) {
            $attributes += [
                'data-lapis-sections' => $this->name,
                'data-lapis-scope' => $this->scope,
                'data-lapis-max' => $this->max,
                'data-lapis-draft' => $this->hasDraft,
            ];
        }

        return '<' . $this->tag() . Html::attributes($attributes) . '>';
    }

    /** The list's closing tag. */
    public function close(): string
    {
        return "</{$this->tag()}>";
    }

    /**
     * A section in its element. Without $html (a type the list does not show) it is
     * nothing for visitors and, while editing, a card that says so and offers to remove it.
     */
    public function item(string $id, string $type, ?string $html): string
    {
        if (null !== $html) {
            return $this->itemOpen($id, $type) . $html . "</{$this->itemTag()}>";
        }

        $card =
            '<div class="lp-section-missing" role="note"><p>'
            . Html::e(translate('lapis.view.section_not_available', type: $type))
            . '</p><button type="button" data-lapis-remove-section>'
            . Html::e(translate('lapis.view.remove_section'))
            . '</button></div>';

        return $this->editing ? $this->itemOpen($id, $type, ['data-lapis-missing' => true]) . $card . "</{$this->itemTag()}>" : '';
    }

    /** The hidden copy of a section type that the editor adds a new section from, with the picker's texts. */
    public function template(Section $section, string $html): string
    {
        $attributes = [
            'data-lapis-section-template' => $section->name,
            'data-lapis-label' => translate($section->label),
            'data-lapis-description' => self::translated($section->description),
            'data-lapis-category' => self::translated($section->category),
            'data-lapis-icon' => $section->icon,
        ];

        return '<template' . Html::attributes($attributes) . '>' . $this->itemOpen(self::TEMPLATE_ID, $section->name) . $html . "</{$this->itemTag()}>" . '</template>';
    }

    /**
     * A section's opening tag: item-class="…", and what the editor needs while editing.
     *
     * @param array<string, mixed> $extra
     */
    private function itemOpen(string $id, string $type, array $extra = []): string
    {
        $class = Value::text($this->attributes['item-class'] ?? '');
        $attributes = ['class' => '' === $class ? null : $class];

        if ($this->editing) {
            $label = translate($this->sections[$type]->label ?? $type);
            $attributes = [...$attributes, 'data-lapis-item' => $id, 'data-lapis-section' => $type, 'data-lapis-label' => $label, ...$extra];
        }

        return '<' . $this->itemTag() . Html::attributes($attributes) . '>';
    }

    /** A text of the picker, translated; none when empty. */
    private static function translated(string $text): ?string
    {
        return '' === $text ? null : translate($text);
    }

    /** The list's element: tag="…" if it is a valid name, else div. */
    public function tag(): string
    {
        return RepeatView::safeTag(Value::text($this->attributes['tag'] ?? 'div'));
    }

    /** A section's element: item-tag="…" if it is a valid name, else div. */
    public function itemTag(): string
    {
        return RepeatView::safeTag(Value::text($this->attributes['item-tag'] ?? 'div'));
    }
}
