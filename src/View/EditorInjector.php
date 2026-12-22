<?php

declare(strict_types=1);

namespace Lapis\View;

use FilesystemIterator;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Content\BlockRepository;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Content\ReviewRepository;
use Lapis\Data\DataRegistry;
use Lapis\Events\EditorStateBuilding;
use Lapis\Forms\FormRegistry;
use Lapis\Forms\Submissions;
use Lapis\Http\CspNonce;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Paths;
use Lapis\Plugins\BlockType;
use Lapis\Plugins\Plugin;
use Lapis\Plugins\PluginRegistry;
use Lapis\Routing\FileRouter;
use Lapis\Routing\ResolvedPage;
use Lapis\Settings\Settings;
use Lapis\Support\Html;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Exception\ParseException;
use Tempest\Container\Singleton;
use Tempest\Support\Json\Exception\JsonCouldNotBeDecoded;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function basename;
use function implode;
use function in_array;
use function json_encode;
use function ltrim;
use function md5;
use function sort;
use function str_starts_with;
use function strlen;
use function strripos;
use function substr;
use function substr_replace;
use function Tempest\Container\get;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;

use const JSON_HEX_AMP;
use const JSON_HEX_TAG;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Adds the floating editor toolbar to pages rendered for logged in editors.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity the editor's state is built from many parts, one short step each.
final readonly class EditorInjector
{
    /** The URL prefix of the editor's routes and API. */
    public const string PREFIX = '/_lapis';

    /** The services the editor's state is built from. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private Auth $auth,
        private BlockRepository $blocks,
        private Settings $settings,
        private FileRouter $router,
        private Paths $paths,
        private Cms $cms,
        private PluginRegistry $plugins,
        private EditorStrings $strings,
        private LapisConfig $config,
        private LocaleContext $locales,
        private PageRepository $pages,
        private CspNonce $nonce,
        private EditorHelp $help,
    ) {}

    /** Adds the editor (its state, script and style) to a page for a signed-in editor. */
    public function inject(string $html, ResolvedPage $resolved, bool $notFound = false): string
    {
        $page = $resolved->page;

        $state = [
            'prefix' => self::PREFIX,
            'token' => $this->auth->token(),
            'locale' => $this->cms->locale(),
            'defaultLocale' => $this->config->locale,
            'prefixDefaultLocale' => $this->config->prefixDefaultLocale,
            'linkTranslations' => $this->config->linkTranslations,
            'locales' => (object) $this->config->activeLocales(),
            'translations' => (object) $this->translationsFor($page, $resolved),
            // The editor's messages (Tempest's MessageFormat 2), in the site's language.
            'strings' => (object) $this->strings(),
            'editMode' => $this->auth->editMode(),
            'user' => $this->auth->user(),
            // What this user's role allows: the editor hides what it may not do (the API checks again).
            'can' => (object) ($this->auth->role()?->abilities() ?? []),
            'requireApproval' => $this->config->requireApproval,
            'canPublish' => ! $this->config->requireApproval || Role::Admin === $this->auth->role(),
            'pendingReviews' => $this->config->requireApproval ? get(ReviewRepository::class)->pendingCount() : 0,
            'page' => [...$page->jsonSerialize(), 'exists' => $page->exists(), 'scope' => $page->scope()],
            'template' => str_starts_with($resolved->template, $this->paths->root)
                ? ltrim(substr($resolved->template, strlen($this->paths->root)), characters: '/')
                : basename($resolved->template),
            'dynamic' => null !== $resolved->route && ! $resolved->route->isStatic(),
            'notFound' => $notFound,
            'pageTypes' => array_map(translate(...), $this->router->pageTypes()),
            'pending' => $this->blocks->pendingCount(),
            'settings' => [
                'fields' => $this->settings->fields(),
                'values' => (object) $this->settings->all(),
            ],
            'plugins' => array_map(
                /** @return array{title: string} */
                static fn (Plugin $p): array => ['title' => $p->title()],
                $this->plugins->plugins,
            ),
            'editorScripts' => $this->plugins->editorScriptUrls(self::PREFIX),
            // Plugin block types edited with fields, and settings panels, both declared in PHP.
            'blockTypes' => (object) array_filter($this->plugins->blockTypes, static fn (BlockType $type): bool => null !== $type->fields),
            'panels' => array_values($this->plugins->panels),
            'help' => $this->help->html(),
            'forms' => $this->forms(),
            'dataTables' => array_keys(get(DataRegistry::class)->all()),
        ];

        $event = new EditorStateBuilding($state);
        event($event);
        $state = $event->state;
        $state['plugins'] = (object) ($state['plugins'] ?? []);

        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        $version = self::version($this->paths);
        $nonce = $this->nonce->current();
        $nonceAttr = null === $nonce || '' === $nonce ? '' : ' nonce="' . Html::e($nonce) . '"';
        $tags = <<<HTML
        <link rel="stylesheet" href="{$state['prefix']}/editor/{$version}/page.css"{$nonceAttr}>
        <script type="application/json" id="lapis-state">{$json}</script>
        <script type="module" src="{$state['prefix']}/editor/{$version}/editor.js"{$nonceAttr}></script>
        HTML;

        $position = strripos($html, needle: '</body>');

        return false === $position ? $html . $tags : substr_replace($html, "{$tags}\n", $position, length: 0);
    }

    /**
     * The page in every content language: its stored translations, or the language's URL where there is none.
     *
     * @return array<string, array{id: ?int, title: ?string, path: ?string, url: string, status: ?string, exists: bool, stale?: bool}>
     */
    private function translationsFor(Page $page, ResolvedPage $resolved): array
    {
        if (! $this->config->linkTranslations) {
            $map = [];

            foreach (array_keys($this->config->activeLocales()) as $code) {
                $map[$code] = [
                    'id' => null,
                    'title' => null,
                    'path' => '',
                    'url' => $this->locales->url('', $code),
                    'status' => 'published',
                    'exists' => true,
                ];
            }

            return $map;
        }
        $isStatic = null !== $resolved->route && $resolved->route->isStatic();

        if (! $page->exists() && ! $isStatic) {
            return [];
        }

        $stored = $page->exists() ? $this->pages->translations($page) : [];
        $staleness = null === $page->translationGroup ? [] : $this->pages->staleness($page->translationGroup);
        $result = [];

        foreach (array_keys($this->config->activeLocales()) as $code) {
            $found = $stored[$code] ?? ($page->exists() ? null : $this->pages->findByPath($page->path, $code));

            if (null !== $found) {
                $result[$code] = [
                    'id' => $found->id,
                    'title' => $found->title,
                    'path' => $found->path,
                    'url' => $found->url(),
                    'status' => $found->status,
                    'exists' => true,
                    'stale' => $staleness[$found->id ?? 0]['stale'] ?? false,
                ];

                continue;
            }

            $result[$code] = $page->exists()
                ? ['id' => null, 'title' => null, 'path' => null, 'url' => $this->locales->url('', $code), 'status' => null, 'exists' => false]
                : ['id' => null, 'title' => null, 'path' => $page->path, 'url' => $this->locales->url($page->path, $code), 'status' => 'published', 'exists' => true];
        }

        return $result;
    }

    /**
     * @return list<array{name: string, title: string, unread: int}>
     */
    private function forms(): array
    {
        $forms = get(FormRegistry::class)->all();

        if ([] === $forms) {
            return [];
        }

        $counts = get(Submissions::class)->counts();

        $list = [];

        foreach ($forms as $form) {
            $list[] = ['name' => $form->name, 'title' => $form->title, 'unread' => $counts[$form->name]['unread'] ?? 0];
        }

        return $list;
    }

    /** The editor's version: changes when any editor module or stylesheet changes, for immutable URLs. */
    public static function version(Paths $paths): string
    {
        $root = $paths->package('resources/editor');
        $entries = [];

        /** @var SplFileInfo $item */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
            $isFile = $item->isFile();
            $extension = $item->getExtension();

            if (! $isFile || ! in_array($extension, ['js', 'css'], strict: true)) {
                continue;
            }

            $entries[] = substr($item->getPathname(), strlen($root) + 1) . ':' . (int) $item->getMTime();
        }

        sort($entries);

        return substr(md5(implode("\n", $entries)), offset: 0, length: 8);
    }

    /**
     * The editor's messages; with a broken localization file, none (the editor shows the keys).
     *
     * @return array<string, string>
     */
    private function strings(): array
    {
        try {
            return $this->strings->all();
        } catch (ParseException|JsonCouldNotBeDecoded) {
            return [];
        }
    }
}
