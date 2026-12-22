<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Role;
use Lapis\Forms\FormRegistry;
use Lapis\Forms\FormRenderer;
use Lapis\Forms\GdprService;
use Lapis\Forms\Submissions;
use Tempest\Http\Status;

it('restricts form builder API endpoints to admins', function () {
    // Guest gets 401
    $this->http->get('/_lapis/api/forms/definitions')->assertStatus(Status::UNAUTHORIZED);
    $this->http->post('/_lapis/api/forms/definitions', ['name' => 'rsvp'], headers: ['Content-Type' => 'application/json'])->assertStatus(Status::UNAUTHORIZED);

    // Non-admin editor gets 403
    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->http->get('/_lapis/api/forms/definitions')->assertStatus(Status::FORBIDDEN);
    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'rsvp',
            'title' => 'RSVP',
            'fields' => [['name' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true]],
        ])
        ->assertStatus(Status::FORBIDDEN);
    $this
        ->api()
        ->post('forms/definitions/rsvp', [
            'title' => 'RSVP 2',
            'fields' => [['name' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true]],
        ])
        ->assertStatus(Status::FORBIDDEN);
    $this->api()->post('forms/definitions/rsvp/delete', [])->assertStatus(Status::FORBIDDEN);
});

it('rejects invalid slugs, field definitions and code-defined collisions', function () {
    $this->actingAsEditor('admin@example.com');

    // Lists existing code-defined forms with source: code
    /** @var array{items: list<array<string, mixed>>} $list */
    $list = $this->http->get('/_lapis/api/forms/definitions')->assertOk()->body;
    $contact = array_values(array_filter($list['items'], static fn (array $item): bool => 'contact' === $item['name']));
    expect($contact)->toHaveCount(1)->and($contact[0]['source'])->toBe('code');

    // Rejects collision with code-defined contact form
    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'contact',
            'title' => 'My Contact',
            'fields' => [['name' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true]],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);

    // Rejects invalid slug, duplicate field names, unsupported type, missing select options, invalid notify email
    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'Bad Slug!',
            'title' => 'Bad',
            'fields' => [['name' => 'name', 'type' => 'text', 'label' => 'Name']],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'dup-fields',
            'title' => 'Dup',
            'fields' => [
                ['name' => 'email', 'type' => 'email', 'label' => 'Email'],
                ['name' => 'email', 'type' => 'text', 'label' => 'Email 2'],
            ],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'bad-type',
            'title' => 'Bad Type',
            'fields' => [['name' => 'x', 'type' => 'file', 'label' => 'File']],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'empty-select',
            'title' => 'Empty Select',
            'fields' => [['name' => 'choice', 'type' => 'select', 'label' => 'Choice', 'options' => []]],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'bad-notify',
            'title' => 'Bad Notify',
            'notify' => 'not-an-email',
            'fields' => [['name' => 'name', 'type' => 'text', 'label' => 'Name']],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('creates a custom form with all field types, rejects duplicate slugs and logs creation', function () {
    $this->actingAsEditor('admin@example.com');

    /** @var array{ok: bool, form: array<string, mixed>} $created */
    $created = $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'rsvp',
            'title' => 'Event RSVP',
            'submit' => 'Reserve seat',
            'successText' => 'See you at the event!',
            'notify' => 'events@example.com',
            'fields' => [
                ['name' => 'guest_name', 'type' => 'text', 'label' => 'Your name', 'required' => true],
                ['name' => 'guest_email', 'type' => 'email', 'label' => 'E-mail', 'required' => true],
                ['name' => 'meal', 'type' => 'select', 'label' => 'Meal', 'required' => true, 'options' => ['veg' => 'Vegetarian', 'std' => 'Standard']],
                ['name' => 'guests', 'type' => 'number', 'label' => 'Guests'],
                ['name' => 'attending_date', 'type' => 'date', 'label' => 'Date'],
                ['name' => 'phone', 'type' => 'tel', 'label' => 'Phone'],
                ['name' => 'website', 'type' => 'url', 'label' => 'Website'],
                ['name' => 'diet', 'type' => 'radio', 'label' => 'Allergies', 'options' => ['no' => 'None', 'yes' => 'Yes']],
                ['name' => 'notes', 'type' => 'textarea', 'label' => 'Notes', 'help' => 'Optional details'],
                ['name' => 'consent', 'type' => 'checkbox', 'label' => 'I agree', 'required' => true],
            ],
        ])
        ->assertOk()
        ->body;

    expect($created['ok'])
        ->toBeTrue()
        ->and($created['form']['source'])
        ->toBe('custom')
        ->and($created['form']['name'])
        ->toBe('rsvp')
        ->and($created['form']['fields'])
        ->toHaveCount(10);

    // Rejects duplicate custom slug
    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'rsvp',
            'title' => 'Another RSVP',
            'fields' => [['name' => 'name', 'type' => 'text', 'label' => 'Name']],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);

    // Audit log recorded form.created
    $logs = $this->container->get(AuditLog::class)->list(action: 'form');
    expect($logs['items'])
        ->toHaveCount(1)
        ->and($logs['items'][0]['action'])
        ->toBe('form.created')
        ->and($logs['items'][0]['subject'])
        ->toBe('Event RSVP');
});

it('renders a custom form and processes end-to-end submissions, notifications, CSV export and GDPR lookup', function () {
    $this->actingAsEditor('admin@example.com');
    $mail = $this->fakeMail();

    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'rsvp',
            'title' => 'Event RSVP',
            'submit' => 'Reserve seat',
            'successText' => 'See you at the event!',
            'notify' => 'events@example.com',
            'fields' => [
                ['name' => 'guest_name', 'type' => 'text', 'label' => 'Your name', 'required' => true],
                ['name' => 'guest_email', 'type' => 'email', 'label' => 'E-mail', 'required' => true],
                ['name' => 'meal', 'type' => 'select', 'label' => 'Meal', 'required' => true, 'options' => ['veg' => 'Vegetarian', 'std' => 'Standard']],
                ['name' => 'consent', 'type' => 'checkbox', 'label' => 'I agree', 'required' => true],
            ],
        ])
        ->assertOk();

    // FormRegistry discovers it automatically
    $registry = $this->container->get(FormRegistry::class);
    $form = $registry->get('rsvp');
    expect($form)
        ->not
        ->toBeNull()
        ->and($form->title)
        ->toBe('Event RSVP')
        ->and(array_keys($registry->all()))
        ->toContain('contact', 'rsvp');

    // FormRenderer renders the form markup just like <x-form name="rsvp" />
    $html = $this->container->get(FormRenderer::class)->render($form);
    expect($html)
        ->toContain('id="form-rsvp"')
        ->toContain('action="/_lapis/forms/rsvp"')
        ->toContain('Reserve seat')
        ->toContain('<option value="veg">Vegetarian</option>');

    // Validation rejects missing/invalid fields
    $invalid = $this->http
        ->post(
            '/_lapis/forms/rsvp',
            [
                ...$this->formToken(),
                'guest_name' => '',
                'guest_email' => 'not-valid',
                'meal' => 'unknown',
                'consent' => '',
            ],
            headers: ['HX-Request' => 'true'],
        )
        ->assertOk();
    expect(html_entity_decode((string) $invalid->body))
        ->toContain('Please fill in this field.')
        ->toContain('This does not look like a valid e-mail address.')
        ->toContain('Choose one of the options.')
        ->toContain('Please tick this box.');
    expect($this->container->get(Submissions::class)->list('rsvp'))->toBeEmpty();

    // Valid submission stores in form_submissions and sends notification mail
    $valid = $this->http
        ->post(
            '/_lapis/forms/rsvp',
            [
                ...$this->formToken(),
                'guest_name' => 'Ada Lovelace',
                'guest_email' => 'ada@example.com',
                'meal' => 'veg',
                'consent' => '1',
            ],
            headers: ['HX-Request' => 'true'],
        )
        ->assertOk();
    expect(html_entity_decode((string) $valid->body))->toContain('See you at the event!');

    $stored = $this->container->get(Submissions::class)->list('rsvp');
    expect($stored)
        ->toHaveCount(1)
        ->and($stored[0]['data'])
        ->toMatchArray([
            'guest_name' => 'Ada Lovelace',
            'guest_email' => 'ada@example.com',
            'meal' => 'veg',
            'consent' => true,
        ]);

    expect($mail->sent)
        ->toHaveCount(1)
        ->and($mail->sent[0]->to)
        ->toBe(['events@example.com'])
        ->and($mail->sent[0]->replyTo)
        ->toBe('ada@example.com');

    // GDPR lookup finds submissions from custom forms
    $matches = $this->container->get(GdprService::class)->findByEmail('ada@example.com');
    expect($matches)->toHaveCount(1)->and($matches[0]['form'])->toBe('rsvp');

    // CSV export works for custom forms
    $csv = (string) $this->http->get('/_lapis/api/forms/export', ['form' => 'rsvp'])->assertOk()->body;
    expect($csv)->toContain('Ada Lovelace')->toContain('ada@example.com');
});

it('updates fields and order, protects code-defined forms, and deletes custom forms while keeping submissions', function () {
    $this->actingAsEditor('admin@example.com');

    // Cannot edit or delete code-defined contact form
    $this
        ->api()
        ->post('forms/definitions/contact', [
            'title' => 'Hacked Contact',
            'fields' => [['name' => 'name', 'type' => 'text', 'label' => 'Name']],
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->post('forms/definitions/contact/delete', [])->assertStatus(Status::UNPROCESSABLE_CONTENT);

    // Create custom form
    $this
        ->api()
        ->post('forms/definitions', [
            'name' => 'feedback',
            'title' => 'Feedback',
            'fields' => [
                ['name' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true],
                ['name' => 'comment', 'type' => 'textarea', 'label' => 'Comment', 'required' => true],
            ],
        ])
        ->assertOk();

    // Submit once before deleting later
    $this->http
        ->post(
            '/_lapis/forms/feedback',
            [
                ...$this->formToken(),
                'email' => 'reader@example.com',
                'comment' => 'Great article!',
            ],
            headers: ['HX-Request' => 'true'],
        )
        ->assertOk();

    // Update title and reorder fields (comment first, then rating, then email)
    /** @var array{ok: bool, form: array<string, mixed>} $updated */
    $updated = $this
        ->api()
        ->post('forms/definitions/feedback', [
            'title' => 'Article Feedback',
            'submit' => 'Send feedback',
            'fields' => [
                ['name' => 'comment', 'type' => 'textarea', 'label' => 'Your thoughts', 'required' => true],
                ['name' => 'rating', 'type' => 'radio', 'label' => 'Rating', 'required' => true, 'options' => ['good' => 'Good', 'great' => 'Great']],
                ['name' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => false],
            ],
        ])
        ->assertOk()
        ->body;

    expect($updated['form']['title'])->toBe('Article Feedback')->and(array_column($updated['form']['fields'], 'name'))->toBe(['comment', 'rating', 'email']);

    $form = $this->container->get(FormRegistry::class)->get('feedback');
    expect($form)
        ->not
        ->toBeNull()
        ->and($form->title)
        ->toBe('Article Feedback')
        ->and(array_keys($form->fields))
        ->toBe(['comment', 'rating', 'email']);

    // Delete custom form
    $this->api()->post('forms/definitions/feedback/delete', [])->assertOk();
    expect($this->container->get(FormRegistry::class)->get('feedback'))->toBeNull();

    // Existing submissions remain intact in form_submissions
    expect($this->container->get(Submissions::class)->list('feedback'))->toHaveCount(1);

    // Audit log has form.created, form.updated, form.deleted
    $actions = array_column($this->container->get(AuditLog::class)->list(action: 'form')['items'], 'action');
    expect($actions)->toBe(['form.deleted', 'form.updated', 'form.created']);
});
