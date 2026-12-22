<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Auth\User;
use Lapis\Content\BlockRepository;
use Lapis\Content\PageRepository;
use Lapis\Content\ReviewRepository;
use Lapis\LapisConfig;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function ctype_digit;
use function preg_match;
use function str_starts_with;
use function strpos;
use function substr;
use function Tempest\Intl\translate;

/**
 * Editorial approval workflow endpoints: list pending reviews (and recent rejected
 * feedback), submit drafts for review, and admin approve/reject actions.
 */
// @mago-expect lint:cyclomatic-complexity four short review workflow endpoints with scope and role checks.
final readonly class ReviewApiController
{
    /** The editor API's checks and the services the review endpoints use. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private ReviewRepository $reviews,
        private BlockRepository $blocks,
        private PageRepository $pages,
        private LapisConfig $config,
    ) {}

    /** Lists pending review requests and recent rejected feedback for the signed-in user. */
    #[Get('/_lapis/api/reviews')]
    public function index(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $userId = $this->auth->id();

        return new Json([
            'items' => $this->reviews->pending(),
            'rejected' => null === $userId ? [] : $this->reviews->recentRejectedFor($userId),
        ]);
    }

    /**
     * Submits a scope's drafts for admin review (editor or admin).
     *
     * @throws InvalidArgumentException never: validScope() checks the language of a path scope
     */
    #[Post('/_lapis/api/reviews/submit')]
    public function submit(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $scope = EditorApi::string($request, 'scope');

        if (! $this->validScope($scope)) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        if (str_starts_with($scope, 'path:')) {
            [$locale, $path] = $this->pathScope($scope);
            $scope = $this->pages->ensure($path, locale: $locale)->scope();
        }

        /** @var mixed $rawPageId */
        $rawPageId = EditorApi::input($request, 'page_id');
        $pageId = null === $rawPageId || '' === $rawPageId ? null : EditorApi::int($request, 'page_id');
        $note = EditorApi::string($request, 'note');
        $user = $this->currentUser();

        if (null === $user) {
            return EditorApi::error(translate('lapis.http.please_sign_in'), Status::UNAUTHORIZED);
        }

        $review = $this->reviews->submit($scope, $pageId, $user, $note);

        return new Json(['ok' => true, 'review' => $review, 'pendingReviews' => $this->reviews->pendingCount()]);
    }

    /** Approves a pending review request and publishes its drafts (admin only). */
    #[Post('/_lapis/api/reviews/{id}/approve')]
    public function approve(Request $request, string $id): Response
    {
        $denied = $this->denyAdminWrite($request);

        if (null !== $denied) {
            return $denied;
        }

        if (! ctype_digit($id)) {
            return EditorApi::error(translate('lapis.http.review_not_found'), Status::NOT_FOUND);
        }

        $reviewId = (int) $id;
        $existing = $this->reviews->find($reviewId);

        if (null === $existing) {
            return EditorApi::error(translate('lapis.http.review_not_found'), Status::NOT_FOUND);
        }

        $admin = $this->currentUser();

        if (null === $admin) {
            return EditorApi::error(translate('lapis.http.please_sign_in'), Status::UNAUTHORIZED);
        }

        try {
            $review = $this->reviews->approve($reviewId, $admin, EditorApi::string($request, 'note'));
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage());
        }

        return new Json([
            'ok' => true,
            'review' => $review,
            'published' => $review['published'] ?? 0,
            'pending' => $this->blocks->pendingCount(),
            'pendingReviews' => $this->reviews->pendingCount(),
        ]);
    }

    /** Requests changes on a pending review request; drafts stay unpublished (admin only). */
    #[Post('/_lapis/api/reviews/{id}/reject')]
    public function reject(Request $request, string $id): Response
    {
        $denied = $this->denyAdminWrite($request);

        if (null !== $denied) {
            return $denied;
        }

        if (! ctype_digit($id)) {
            return EditorApi::error(translate('lapis.http.review_not_found'), Status::NOT_FOUND);
        }

        $reviewId = (int) $id;
        $existing = $this->reviews->find($reviewId);

        if (null === $existing) {
            return EditorApi::error(translate('lapis.http.review_not_found'), Status::NOT_FOUND);
        }

        $admin = $this->currentUser();

        if (null === $admin) {
            return EditorApi::error(translate('lapis.http.please_sign_in'), Status::UNAUTHORIZED);
        }

        try {
            $review = $this->reviews->reject($reviewId, $admin, EditorApi::string($request, 'note'));
        } catch (InvalidArgumentException $e) {
            return EditorApi::error($e->getMessage());
        }

        return new Json([
            'ok' => true,
            'review' => $review,
            'pendingReviews' => $this->reviews->pendingCount(),
        ]);
    }

    /** Checks session, CSRF token and admin role. */
    private function denyAdminWrite(Request $request): ?Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $role = $this->auth->role();

        if (Role::Admin !== $role) {
            return EditorApi::error(translate('lapis.common.only_admins_can'), Status::FORBIDDEN);
        }

        return null;
    }

    /** The signed-in user model. */
    private function currentUser(): ?User
    {
        $id = $this->auth->id();

        return null === $id ? null : User::findById($id);
    }

    /**
     * A `path:` scope's language and path.
     *
     * @return array{0: string, 1: string}
     */
    private function pathScope(string $scope): array
    {
        $rest = substr($scope, offset: 5);
        $colon = strpos($rest, needle: ':');
        $locale = false === $colon ? '' : substr($rest, offset: 0, length: $colon);

        if (false !== $colon && $this->config->hasLocale($locale)) {
            return [$locale, substr($rest, offset: $colon + 1)];
        }

        return [$this->config->locale, $rest];
    }

    /**
     * Whether a scope names global blocks, a page record or a page path.
     *
     * @mutation-free
     */
    private function validScope(string $scope): bool
    {
        if (str_starts_with($scope, 'path:')) {
            $path = $this->pathScope($scope)[1];

            return 1 === preg_match('#^[a-z0-9/_-]*$#', $path) && 1 !== preg_match('#(^|/)(_lapis|assets|uploads)(/|$)#', $path);
        }

        $global = BlockRepository::GLOBAL === $scope || str_starts_with($scope, 'global:') && $this->config->hasLocale(substr($scope, offset: 7));

        return $global || 1 === preg_match('/^page:\d+$/', $scope);
    }
}
