<?php

declare(strict_types=1);

namespace Lapis\Testing;

use InvalidArgumentException;
use Lapis\Content\BlockRepository;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;

use function array_key_exists;
use function is_array;
use function is_string;

/**
 * Fluent page setup for tests: $this->page('about')->withBlocks([...])->hidden().
 */
final class PageBuilder
{
    /** The page being built, and the repositories that store it and its blocks. */
    public function __construct(
        private(set) Page $page,
        private readonly PageRepository $pages,
        private readonly BlockRepository $blocks,
    ) {}

    /**
     * Published block values. Strings are text blocks; use
     * ['type' => 'richtext', 'value' => '<p>…</p>'] for other types.
     *
     * @param array<string, mixed> $blocks
     */
    public function withBlocks(array $blocks): self
    {
        $this->saveDrafts($blocks);
        $this->blocks->publish([$this->page->scope()]);

        return $this;
    }

    /**
     * Unpublished (draft) block values; only editors see them.
     *
     * @param array<string, mixed> $blocks
     */
    public function withDrafts(array $blocks): self
    {
        $this->saveDrafts($blocks);

        return $this;
    }

    /** @throws InvalidArgumentException */
    public function published(): self
    {
        $this->page = $this->pages->update($this->page, ['status' => 'published']);

        return $this;
    }

    /** @throws InvalidArgumentException */
    public function hidden(): self
    {
        $this->page = $this->pages->update($this->page, ['status' => 'draft']);

        return $this;
    }

    /**
     * @param array{path?: string, type?: string, title?: string, description?: string, status?: string, sort?: int, meta?: array<array-key, mixed>} $changes
     *
     * @throws InvalidArgumentException
     */
    public function with(array $changes): self
    {
        $this->page = $this->pages->update($this->page, $changes);

        return $this;
    }

    /** @param array<string, mixed> $blocks */
    private function saveDrafts(array $blocks): void
    {
        /** @var mixed $given */
        foreach ($blocks as $name => $given) {
            /** @var mixed $type */
            $type = is_array($given) ? $given['type'] ?? null : null;
            /** @var mixed $value */
            $value = is_string($type) && is_array($given) && array_key_exists('value', $given) ? $given['value'] : $given;

            $this->blocks->saveDraft($this->page->scope(), $name, is_string($type) ? $type : 'text', $value);
        }
    }
}
