<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Content\BlockRepository;
use Lapis\Events\ReviewApproved;
use Lapis\Events\ReviewRejected;
use Lapis\Events\ReviewSubmitted;
use Lapis\LapisConfig;
use Tempest\EventBus\EventBus;
use Tempest\Http\Status;

it('lets editors publish and schedule normally when requireApproval is false (default)', function () {
    $this->actingAsEditor('writer@example.com', Role::Editor);
    $page = $this->page('news', 'News')->page;

    $state = $this->editorState('/news');
    expect($state['requireApproval'])->toBeFalse()->and($state['canPublish'])->toBeTrue();

    $this->api()->saveBlock($page->scope(), 'body', 'Draft news')->assertOk();
    $this
        ->api()
        ->post('schedule', ['scope' => $page->scope(), 'at' => time() + 3600])
        ->assertOk();
    $this
        ->api()
        ->post('publish', ['scopes' => [$page->scope()]])
        ->assertOk();

    expect($this->container->get(BlockRepository::class)->value($page->scope(), 'body'))->toBe('Draft news');
});

it('blocks editors from publishing or scheduling when requireApproval is true and lets them submit for review', function () {
    $this->container->get(LapisConfig::class)->requireApproval = true;
    $page = $this->page('about', 'About Us')->page;

    $submitted = [];
    $this->container->get(EventBus::class)->listen(static function (ReviewSubmitted $event) use (&$submitted): void {
        $submitted[] = $event;
    });

    $this->actingAsEditor('writer@example.com', Role::Editor);

    $state = $this->editorState('/about');
    expect($state['requireApproval'])->toBeTrue()->and($state['canPublish'])->toBeFalse();

    $this->api()->saveBlock($page->scope(), 'body', 'Updated copy')->assertOk();

    // Direct publish and schedule are forbidden for editors.
    $this
        ->api()
        ->post('publish', ['scopes' => [$page->scope()]])
        ->assertStatus(Status::FORBIDDEN);
    $this
        ->api()
        ->post('schedule', ['scope' => $page->scope(), 'at' => time() + 3600])
        ->assertStatus(Status::FORBIDDEN);

    // Draft is still unpublished.
    $blocks = $this->container->get(BlockRepository::class);
    expect($blocks->value($page->scope(), 'body'))
        ->toBeNull()
        ->and($blocks->value($page->scope(), 'body', draft: true))
        ->toBe('Updated copy');

    // Editor submits for review.
    $res = $this
        ->api()
        ->post('reviews/submit', ['scope' => $page->scope(), 'page_id' => $page->id, 'note' => 'Please check wording'])
        ->assertOk()
        ->body;

    expect($res['ok'])
        ->toBeTrue()
        ->and($res['review']['status'])
        ->toBe('pending')
        ->and($res['review']['scope'])
        ->toBe($page->scope())
        ->and($res['review']['submitted_note'])
        ->toBe('Please check wording')
        ->and($submitted)
        ->toHaveCount(1);

    // Re-submitting the same scope updates the existing pending request rather than duplicating.
    $res2 = $this
        ->api()
        ->post('reviews/submit', ['scope' => $page->scope(), 'note' => 'Updated note'])
        ->assertOk()
        ->body;
    expect($res2['review']['id'])->toBe($res['review']['id'])->and($res2['review']['submitted_note'])->toBe('Updated note');

    // Admin sees it in GET /_lapis/api/reviews and has canPublish: true.
    $this->actingAsEditor('boss@example.com', Role::Admin);
    $adminState = $this->editorState('/about');
    expect($adminState['requireApproval'])
        ->toBeTrue()
        ->and($adminState['canPublish'])
        ->toBeTrue()
        ->and($adminState['pendingReviews'])
        ->toBe(1);

    $list = $this->http->get('/_lapis/api/reviews')->assertOk()->body;
    expect($list['items'])
        ->toHaveCount(1)
        ->and($list['items'][0])
        ->toMatchArray([
            'id' => $res['review']['id'],
            'scope' => $page->scope(),
            'status' => 'pending',
            'author_name' => 'Test Editor',
            'submitted_note' => 'Updated note',
            'page' => ['title' => 'About Us', 'path' => 'about', 'url' => '/about'],
        ]);

    $actions = array_column($this->container->get(AuditLog::class)->list()['items'], 'action');
    expect($actions)->toContain('review.submitted');
});

it('lets admins approve a review request, publishing drafts, logging audit and firing ReviewApproved', function () {
    $this->container->get(LapisConfig::class)->requireApproval = true;
    $page = $this->page('services', 'Services')->page;

    $approved = [];
    $this->container->get(EventBus::class)->listen(static function (ReviewApproved $event) use (&$approved): void {
        $approved[] = $event;
    });

    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->api()->saveBlock($page->scope(), 'body', 'Live after approval')->assertOk();
    $reviewId = $this
        ->api()
        ->post('reviews/submit', ['scope' => $page->scope(), 'note' => 'Ready'])
        ->assertOk()
        ->body['review']['id'];

    $this->actingAsEditor('boss@example.com', Role::Admin);
    $result = $this
        ->api()
        ->post("reviews/{$reviewId}/approve", ['note' => 'Looks good'])
        ->assertOk()
        ->body;

    expect($result['ok'])
        ->toBeTrue()
        ->and($result['published'])
        ->toBe(1)
        ->and($result['review']['status'])
        ->toBe('approved')
        ->and($result['review']['review_note'])
        ->toBe('Looks good')
        ->and($result['review']['reviewed_at'])
        ->toBeString()
        ->and($approved)
        ->toHaveCount(1)
        ->and($approved[0]->scope)
        ->toBe($page->scope())
        ->and($approved[0]->published)
        ->toBe(1);

    // Draft is now published live content.
    $blocks = $this->container->get(BlockRepository::class);
    expect($blocks->value($page->scope(), 'body'))->toBe('Live after approval')->and($blocks->hasDraft($page->scope(), 'body'))->toBeFalse();

    // Audit log recorded review.approved.
    $actions = array_column($this->container->get(AuditLog::class)->list()['items'], 'action');
    expect($actions)->toContain('review.approved');

    // Cannot approve twice.
    $this->api()->post("reviews/{$reviewId}/approve")->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('lets admins reject a review request, keeping drafts unpublished and firing ReviewRejected', function () {
    $this->container->get(LapisConfig::class)->requireApproval = true;
    $page = $this->page('pricing', 'Pricing')->page;

    $rejected = [];
    $this->container->get(EventBus::class)->listen(static function (ReviewRejected $event) use (&$rejected): void {
        $rejected[] = $event;
    });

    $auth = $this->container->get(Auth::class);
    $editorId = $auth->createUser('writer@example.com', 'long-secret-123', 'Writer', Role::Editor);
    $adminId = $auth->createUser('boss@example.com', 'long-secret-456', 'Boss', Role::Admin);

    $auth->loginAs($editorId);
    $this->api()->saveBlock($page->scope(), 'body', 'Draft price')->assertOk();
    $reviewId = $this
        ->api()
        ->post('reviews/submit', ['scope' => $page->scope(), 'note' => 'New prices'])
        ->assertOk()
        ->body['review']['id'];

    $auth->loginAs($adminId);
    $result = $this
        ->api()
        ->post("reviews/{$reviewId}/reject", ['note' => 'Fix the currency symbol'])
        ->assertOk()
        ->body;

    expect($result['ok'])
        ->toBeTrue()
        ->and($result['review']['status'])
        ->toBe('rejected')
        ->and($result['review']['review_note'])
        ->toBe('Fix the currency symbol')
        ->and($rejected)
        ->toHaveCount(1)
        ->and($rejected[0]->note)
        ->toBe('Fix the currency symbol');

    // Draft remains unpublished.
    $blocks = $this->container->get(BlockRepository::class);
    expect($blocks->value($page->scope(), 'body'))
        ->toBeNull()
        ->and($blocks->value($page->scope(), 'body', draft: true))
        ->toBe('Draft price');

    // Editor sees the rejected feedback in GET /_lapis/api/reviews.
    $auth->loginAs($editorId);
    $editorReviews = $this->http->get('/_lapis/api/reviews')->assertOk()->body;
    expect($editorReviews['items'])
        ->toBeEmpty()
        ->and($editorReviews['rejected'])
        ->toHaveCount(1)
        ->and($editorReviews['rejected'][0]['review_note'])
        ->toBe('Fix the currency symbol');

    $actions = array_column($this->container->get(AuditLog::class)->list()['items'], 'action');
    expect($actions)->toContain('review.rejected');
});

it('forbids editors from approving or rejecting review requests', function () {
    $this->container->get(LapisConfig::class)->requireApproval = true;
    $page = $this->page('team', 'Team')->page;

    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->api()->saveBlock($page->scope(), 'body', 'Team draft')->assertOk();
    $reviewId = $this
        ->api()
        ->post('reviews/submit', ['scope' => $page->scope()])
        ->assertOk()
        ->body['review']['id'];

    $this->api()->post("reviews/{$reviewId}/approve")->assertStatus(Status::FORBIDDEN);
    $this->api()->post("reviews/{$reviewId}/reject", ['note' => 'Nope'])->assertStatus(Status::FORBIDDEN);
});
