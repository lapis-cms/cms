<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Events\FormSubmitted;
use Lapis\Events\FormSubmitting;
use Lapis\Forms\Fields\File;
use Lapis\Forms\Form;
use Lapis\Forms\FormNotifier;
use Lapis\Forms\FormRegistry;
use Lapis\Forms\FormRenderer;
use Lapis\Forms\SpamGuard;
use Lapis\Forms\SubmissionFiles;
use Lapis\Forms\Submissions;
use Lapis\Locale\LocaleContext;
use Lapis\Mail\MailStatus;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\NotFound;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Responses\Redirect;
use Tempest\Http\Session\Session;
use Tempest\Router\Post;
use Throwable;

use function array_filter;
use function array_key_exists;
use function in_array;
use function is_string;
use function json_encode;
use function mb_substr;
use function parse_url;
use function rawurlencode;
use function strtolower;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;

use const PHP_URL_HOST;
use const PHP_URL_PATH;

/**
 * Receives form submissions. With htmx: answers with the form (errors) or the
 * success message in place. Without JavaScript: stores the result in the
 * session and redirects back to the page (with ?form=…, which also keeps the
 * answer out of the page cache).
 */
// @mago-expect lint:cyclomatic-complexity one form submission: spam, validation, storing, mail and the answer for htmx or a redirect.
final readonly class FormController
{
    /** The forms, the spam guard, the submissions, the notifier, the renderer (errors) and the session (old input). */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private FormRegistry $forms,
        private SpamGuard $spam,
        private Submissions $submissions,
        private SubmissionFiles $files,
        private FormNotifier $notifier,
        private FormRenderer $renderer,
        private Session $session,
        private MailStatus $mail,
        private LocaleContext $locales,
    ) {}

    /** A form submission: checked for spam and validated, saved and mailed, then a redirect or the errors.
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    #[Post('/_lapis/forms/{name}')]
    public function submit(Request $request, string $name): Response
    {
        $form = $this->forms->get($name);

        if (null === $form) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        $input = $request->body;
        $this->switchLocale($request, $input);

        $verdict = $this->spam->check($form, $input, $request->ip?->toString());

        // Bots get the same success answer, and nothing is stored or sent.
        if ('spam' === $verdict) {
            return $this->answer($request, $form, ['success' => true]);
        }

        if ('limited' === $verdict || 'captcha' === $verdict) {
            return $this->answer($request, $form, [
                'old' => $this->old($form, $input),
                'message' => 'limited' === $verdict ? translate('lapis.http.too_many_submissions_from_here') : translate('lapis.http.check_failed_please_try_again'),
            ]);
        }

        [$values, $errors] = $form->validate($input);
        [$staged, $fileErrors] = $this->files->stage($form, $request->files, $values);
        $errors = [...$errors, ...$fileErrors];

        if ([] !== $errors) {
            $this->files->cleanup($staged);

            return $this->answer($request, $form, ['errors' => $errors, 'old' => $this->old($form, $input)]);
        }

        $submitting = new FormSubmitting($form->name, $values);
        event($submitting);

        if ([] !== $submitting->failures) {
            $this->files->cleanup($staged);
            $errors = $submitting->failures;
            $message = $errors[''] ?? null;
            unset($errors['']);

            return $this->answer($request, $form, array_filter([
                'errors' => $errors,
                'old' => $this->old($form, $input),
                'message' => $message,
            ]));
        }

        $this->persistSubmission($form, $values, $staged);

        return $this->answer($request, $form, ['success' => true, 'submitted' => true]);
    }

    /**
     * Commits staged files, stores the submission, dispatches FormSubmitted and sends notifications.
     *
     * @param array<string, mixed> $values
     * @param array<string, array{tmp: string, extension: string, original: string, size: int, mime: string}> $staged
     *
     * @throws Throwable
     */
    private function persistSubmission(Form $form, array $values, array $staged): void
    {
        $committed = $this->files->commit($form->name, $staged);
        $values = [...$values, ...$committed];

        try {
            $id = $this->submissions->store($form->name, $values);
        } catch (Throwable $exception) {
            $this->files->deleteForSubmissionData($committed);

            throw $exception;
        }

        event(new FormSubmitted($form->name, $id, $values));
        $this->notifier->notify($form, $id, $values);
    }

    /**
     * Answer in the visitor's language: the posted _locale, else the Referer's language prefix.
     *
     * @param array<array-key, mixed> $input
     *
     * @throws InvalidArgumentException
     */
    private function switchLocale(Request $request, array $input): void
    {
        if (! $this->locales->isMultilingual()) {
            return;
        }

        /** @var mixed $posted */
        $posted = $input['_locale'] ?? null;
        $locale = is_string($posted) ? $posted : null;

        if (null === $locale) {
            $refererPath = parse_url((string) $request->headers->get('referer'), PHP_URL_PATH);
            $locale = is_string($refererPath) ? $this->locales->stripPrefix($refererPath)['locale'] : null;
        }

        if (null !== $locale && array_key_exists($locale, $this->locales->locales())) {
            $this->locales->switch($locale);
        }
    }

    /** @param array{errors?: array<string, string>, old?: array<string, mixed>, success?: bool, submitted?: bool, message?: string} $state */
    private function answer(Request $request, Form $form, array $state): Response
    {
        $htmx = $request->headers->get('hx-request') !== null;

        if ($htmx) {
            $response = new Ok($this->renderer->render($form, [], $state))->addHeader('Cache-Control', 'no-store');

            if ($state['success'] ?? false) {
                $response = $response
                    ->addHeader('HX-Retarget', 'closest .lapis-form')
                    ->addHeader('HX-Reswap', 'outerHTML')
                    ->addHeader('HX-Reselect', '.lapis-form');
            }

            if ($state['submitted'] ?? false) {
                $response = $response->addHeader('HX-Trigger', (string) json_encode(['lapis:form-submitted' => ['form' => $form->name]]));
            }

            return $response;
        }

        $this->session->set("lapis.form.{$form->name}", $state);

        return new Redirect($this->back($request, $form));
    }

    /** The page the form was on (same site only), with ?form= and the anchor. */
    private function back(Request $request, Form $form): string
    {
        $referer = (string) $request->headers->get('referer');
        $parts = parse_url($referer);
        $parts = false === $parts ? [] : $parts;
        $hosts = array_filter([
            strtolower((string) $request->headers->get('host')),
            strtolower((string) parse_url($this->mail->baseUri(), PHP_URL_HOST)),
        ]);
        $port = $parts['port'] ?? null;
        $refererHost = array_key_exists('host', $parts) ? strtolower($parts['host'] . (null === $port ? '' : ":{$port}")) : null;
        $sameSite = null !== $refererHost && in_array($refererHost, $hosts, strict: true);
        $path = EditorController::safeRedirect($sameSite ? $parts['path'] ?? '/' : '/');

        return $path . '?form=' . rawurlencode($form->name) . '#form-' . $form->name;
    }

    /**
     * What to put back into the fields after an error.
     *
     * @param array<array-key, mixed> $input
     * @return array<string, mixed>
     */
    private function old(Form $form, array $input): array
    {
        $old = [];

        foreach ($form->fields as $name => $field) {
            if ($field instanceof File) {
                continue;
            }

            /** @var mixed $value */
            $value = $input[$name] ?? null;

            if (null !== $value) {
                $old[$name] = is_string($value) ? mb_substr($value, start: 0, length: 5000) : $value;
            }
        }

        return $old;
    }
}
