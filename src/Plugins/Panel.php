<?php

declare(strict_types=1);

namespace Lapis\Plugins;

use JsonSerializable;
use Override;

use function Tempest\Intl\translate;

/** A toolbar panel declared in PHP (Extend::panel): it edits the listed global settings. */
final readonly class Panel implements JsonSerializable
{
    /** @param list<string> $settings the keys of the global settings it edits */
    public function __construct(
        public string $name,
        public string $label,
        public array $settings,
        public ?string $title = null,
    ) {}

    /** @return array{name: string, label: string, title: string, settings: list<string>} */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['name' => $this->name, 'label' => translate($this->label), 'title' => translate($this->title ?? $this->label), 'settings' => $this->settings];
    }
}
