<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Closure;
use JsonSerializable;
use Lapis\Data\DataValidationFailed;
use Lapis\Http\CrossOrigin;
use Lapis\Http\EditorApi;
use Lapis\Http\PageCacheRules;
use Lapis\Http\PassThroughExceptionRenderer;
use Lapis\Locale\LocaleContext;
use Lapis\Support\Value;
use Lapis\View\PageRenderer;
use ReflectionFunction;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Status;

use function array_filter;
use function array_map;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;
use function json_encode;
use function str_contains;
use function Tempest\Container\get;
use function Tempest\Intl\translate;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * @internal Answers a request with one of a page file's functions (#[Get],
 * #[Post] …): behind the function's own middleware, through #[Cached] and
 * #[ApiKey] when it has them. A route file's result is the response (JSON,
 * text or nothing); a template's result becomes its view variables, with the
 * page's #[Get] loader run as well. Invalid input (DataValidationFailed)
 * answers 422.
 */
// @mago-expect lint:cyclomatic-complexity runs a page's handler and turns its result into a response.
final readonly class PageResponder
{
    /** The page middleware, the handler invoker, the loader cache and the page renderer. */
    public function __construct(
        private PageMiddleware $middleware,
        private HandlerInvoker $invoker,
        private LoaderCache $loaderCache,
        private PageRenderer $pages,
        private LocaleContext $locales,
    ) {}

    /**
     * A page function behind its own middleware (#[Middleware]), answered by respond().
     */
    public function through(PageFile $file, Closure $handler, Request $request): Response
    {
        return $this->middleware->through(
            Handlers::middlewareOf($handler),
            $request,
            fn (Request $request): Response => $this->respond($file, $handler, $request),
        );
    }

    /**
     * Calls a page function (through #[Cached] when it has one).
     */
    private function call(PageFile $file, Closure $handler, Request $request): mixed
    {
        $resolved = $file->resolved;
        $named = [...$resolved->params, ...$file->data, 'request' => $request, 'params' => $resolved->params];
        $rule = new ReflectionFunction($handler)->getAttributes(Cached::class)[0] ?? null;

        if (null === $rule || ! in_array($request->method->value, ['GET', 'HEAD'], strict: true)) {
            return $this->invoker->call($handler, $named);
        }

        $rule = $rule->newInstance();
        // A cached result reads no table: its declared tables tag the page instead.
        get(PageCacheRules::class)->tag(...array_map(static fn (string $table): string => "data:{$table}", $rule->tables));
        $key =
            $this->locales->current()
            . '|'
            . $resolved->template
            . '|'
            . (string) json_encode($resolved->params, JSON_INVALID_UTF8_SUBSTITUTE)
            . '|'
            . (string) json_encode($request->query, JSON_INVALID_UTF8_SUBSTITUTE);

        /** @var mixed $result */
        $result = $this->loaderCache->get($key, $rule);

        if (null === $result) {
            /** @var mixed $result */
            $result = $this->invoker->call($handler, $named);
            $this->loaderCache->put($key, $rule, $result);
        }

        return $result;
    }

    /**
     * A template's view variables after a page function: its result, under the
     * data of the page's #[Get] loader when another function answered (a POST
     * shows the page with its data).
     *
     * @param array<array-key, mixed> $with
     *
     * @return array<string, mixed>
     */
    private function withLoaded(PageFile $file, Closure $handler, Request $request, array $with): array
    {
        $loader = $file->loader();

        if (null === $loader || $loader === $handler) {
            return Value::named($with);
        }

        /** @var mixed $loaded */
        $loaded = $this->call($file, $loader, $request);

        return Value::named([...(is_array($loaded) ? $loaded : []), ...$with]);
    }

    /**
     * Invalid input (validate(), or a data table refusing a record): 422 with
     * the messages by field, the same JSON as the editor API, or the page
     * again with $errors and $old.
     */
    private function invalid(DataValidationFailed $failure, PageFile $file, Closure $handler, Request $request): Response
    {
        $message = translate('lapis.common.please_check_fields_marked_in');

        $json = $file->isRouteFile() || str_contains((string) $request->headers->get('accept'), 'application/json');

        if ($json) {
            return EditorApi::error($message, Status::UNPROCESSABLE_CONTENT, ['errors' => $failure->errors]);
        }

        $old = array_filter($request->body, static fn (mixed $value): bool => is_scalar($value));
        $with = $this->withLoaded($file, $handler, $request, ['errors' => $failure->errors, 'old' => $old, 'error' => $message]);

        return PassThroughExceptionRenderer::mark(new Ok($this->pages->render($file->resolved, with: $with, prepared: $file->prepared))->setStatus(Status::UNPROCESSABLE_CONTENT));
    }

    /**
     * Calls a page function and turns its result into a response.
     */
    private function respond(PageFile $file, Closure $handler, Request $request): Response
    {
        $key = Handlers::apiKeyOf($handler);

        if (null === $key) {
            return $this->respondChecked($file, $handler, $request);
        }

        $refused = ! $key->accepts($request) && ! ($key->browser && CrossOrigin::sameSite($request));

        if ($refused) {
            $given = ApiKey::given($request);

            return PassThroughExceptionRenderer::mark(new Json(
                ['ok' => false, 'error' => translate(null === $given ? 'lapis.routing.api_key_required' : 'lapis.routing.invalid_api_key')],
                Status::UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            ));
        }

        // Never into the page cache: the next visitor might not have the key.
        return $this->respondChecked($file, $handler, $request)->addHeader('Cache-Control', 'private, no-store');
    }

    /** Runs a handler; failed validation goes back to the page with the errors. */
    // @mago-expect lint:halstead the kinds of result a handler may return, each turned into its response.
    private function respondChecked(PageFile $file, Closure $handler, Request $request): Response
    {
        try {
            /** @var mixed $result */
            $result = $this->call($file, $handler, $request);
        } catch (DataValidationFailed $failure) {
            return $this->invalid($failure, $file, $handler, $request);
        }

        if ($result instanceof Response) {
            return $result;
        }

        $resolved = $file->resolved;

        if ($file->isRouteFile()) {
            // A route file: data as JSON, text as HTML, nothing as 204.
            return match (true) {
                null === $result => new GenericResponse(Status::NO_CONTENT),
                is_string($result) => new Ok($result)->addHeader('Content-Type', 'text/html; charset=utf-8'),
                is_array($result) || $result instanceof JsonSerializable => new Json($result),
                default => new Ok((string) json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE))->addHeader('Content-Type', 'application/json'),
            };
        }

        // A data-driven page: the loader found nothing.
        $nothingFound = null === $result && [] !== $resolved->params && ! $resolved->page->exists() && Handlers::methodsOf($handler) === ['GET'];

        if ($nothingFound) {
            return $this->pages->notFound($request, trim($resolved->page->path, characters: '/'));
        }

        // The loader names the page (title, description) when there is no page record.
        if (is_array($result) && ! $resolved->page->exists()) {
            $resolved = new ResolvedPage(
                $resolved->page->with(
                    title: is_string($result['title'] ?? null) ? $result['title'] : null,
                    description: is_string($result['description'] ?? null) ? $result['description'] : null,
                ),
                $resolved->template,
                $resolved->params,
                $resolved->route,
            );
        }

        // A template: an array becomes view variables (errors, loaded data…).
        $with = $this->withLoaded($file, $handler, $request, is_array($result) ? $result : []);

        return new Ok($this->pages->render($resolved, with: $with, prepared: $file->prepared));
    }
}
