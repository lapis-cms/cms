<?php

declare(strict_types=1);

namespace Lapis\View;

use Dom\HTMLDocument;
use Lapis\Auth\Auth;
use Lapis\Content\Page;
use Lapis\Content\Preview;
use Lapis\Events\PageRendered;
use Lapis\Http\PassThroughExceptionRenderer;
use Lapis\Routing\FileRouter;
use Lapis\Routing\Handlers;
use Lapis\Routing\PageFile;
use Lapis\Routing\ResolvedPage;
use Lapis\Routing\RouteFile;
use Lapis\Seo\Redirects;
use Lapis\Settings\Settings;
use Lapis\Support\SiteFile;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\NotFound;
use Tempest\View\GenericView;
use Tempest\View\ViewRenderer;

use function ltrim;
use function str_contains;
use function str_starts_with;
use function stripos;
use function strtolower;
use function substr;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function trim;

use const LIBXML_NOERROR;

/**
 * @internal Turns a resolved page into HTML: prepares its file (the
 * functions and setup block it defines), renders the template with
 * $page, $params, $site and $cms, lets PageRendered change the document and,
 * for a signed-in editor, adds the editor. Also renders the not-found page.
 */
final readonly class PageRenderer
{
    /** The view renderer and the services a page is rendered with. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private ViewRenderer $renderer,
        private Cms $cms,
        private Settings $settings,
        private Auth $auth,
        private EditorInjector $injector,
        private PageTemplate $templates,
        private FileRouter $router,
        private Redirects $redirects,
        private Preview $preview,
    ) {}

    /**
     * The page file with its functions, view data and (for a template) the prepared template.
     */
    public function file(ResolvedPage $resolved): PageFile
    {
        $data = $this->viewData($resolved);

        $routeFile = RouteFile::is($resolved->template);

        if ($routeFile) {
            /** @var mixed $returned */
            $returned = SiteFile::run($resolved->template, $data);

            return new PageFile($resolved, Handlers::fromRouteFile($returned), $data, null);
        }

        $prepared = $this->templates->prepare($resolved->template, $data);

        return new PageFile($resolved, Handlers::fromVariables($prepared[1]), $data, $prepared);
    }

    /**
     * @param array<string, mixed> $with extra view variables (a page function's result)
     * @param array{0: string, 1: array}|null $prepared the template, when its setup block already ran
     */
    public function render(ResolvedPage $resolved, bool $notFound = false, array $with = [], ?array $prepared = null): string
    {
        $data = $this->viewData($resolved);

        [$template, $extra] = $prepared ?? $this->templates->prepare($resolved->template, $data);

        $html = $this->renderer->render(new GenericView($template, [...$extra, ...$with, ...$data]));
        $head = ltrim($html);
        $hasDoctype = str_starts_with(strtolower(substr($head, offset: 0, length: 20)), '<!doctype');
        $isDocument = stripos(substr($head, offset: 0, length: 200), needle: '<html') !== false || $hasDoctype;

        // htmx fragments are returned as they are.
        if (! $isDocument) {
            return $html;
        }

        // htmx asked for a part marked data-lapis-fragment: that part, without the rest of the page.
        $part = self::fragment($html, $this->cms->htmxTarget());

        if (null !== $part) {
            return $part;
        }

        if (! $hasDoctype) {
            $html = "<!doctype html>\n{$html}";
        }

        $event = new PageRendered($resolved->page, $html);
        event($event);
        $html = $event->html;

        $signedIn = $this->auth->check();

        if ($signedIn && ! $this->preview->editorSuppressed()) {
            $html = $this->injector->inject($html, $resolved, $notFound);
        }

        return $html;
    }

    /** The 404 page (the path logged for the SEO panel, with its language prefix when given, unless an editor is signed in). */
    public function notFound(Request $request, string $path, ?string $loggedPath = null): Response
    {
        $signedIn = $this->auth->check();

        if (! $signedIn) {
            $this->redirects->recordNotFound($loggedPath ?? $path, $request->headers->get('referer'));
        }

        return PassThroughExceptionRenderer::mark(new NotFound($this->render(new ResolvedPage(
            Page::virtual(trim($path, characters: '/'), translate('lapis.view.page_not_found')),
            $this->router->notFoundTemplate(),
        ), notFound: true)));
    }

    /** @return array<string, mixed> */
    private function viewData(ResolvedPage $resolved): array
    {
        $this->cms->page = $resolved->page;
        $this->cms->cacheTag($resolved->page->scope());
        $this->cms->params = $resolved->params;

        return [
            'page' => $resolved->page,
            'params' => $resolved->params,
            'site' => $this->settings,
            'cms' => $this->cms,
        ];
    }

    /** The element with this id, when it is marked data-lapis-fragment (a part htmx may ask for alone). */
    private static function fragment(string $html, ?string $id): ?string
    {
        if (null === $id || ! str_contains($html, 'data-lapis-fragment')) {
            return null;
        }

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $element = $document->getElementById($id);
        $marked = $element?->hasAttribute('data-lapis-fragment') ?? false;

        return $marked ? $document->saveHtml($element) : null;
    }
}
