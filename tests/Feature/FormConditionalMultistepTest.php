<?php

declare(strict_types=1);

use Laminas\Diactoros\UploadedFile;
use Lapis\Forms\Fields\File;
use Lapis\Forms\Fields\Radio;
use Lapis\Forms\Form;
use Lapis\Forms\FormRegistry;
use Lapis\Forms\FormRenderer;
use Lapis\Forms\SubmissionFiles;
use Lapis\Forms\Submissions;
use Lapis\Http\CspNonce;
use Tempest\Http\Upload;

// Posts the signup form (forms/signup.php) as htmx does, and returns the answer's HTML.
beforeEach(function () {
    $this->signup = fn (array $input): string => html_entity_decode((string) $this->http->post(
        '/_lapis/forms/signup',
        [...$this->formToken(), ...$input],
        headers: ['HX-Request' => 'true'],
    )->body);
});

it('skips hidden required fields and does not store their values', function () {
    // personal: no Company step; free: no seats, no VAT group; not subscribed: no frequency.
    $html = ($this->signup)(['name' => 'Ada', 'type' => 'personal', 'plan' => 'free', 'company' => 'Sneaky Ltd', 'seats' => '3']);

    expect($html)->not->toContain('form-error');

    $stored = $this->container->get(Submissions::class)->list('signup');
    expect($stored)->toHaveCount(1)->and($stored[0]['data'])->toBe(['name' => 'Ada', 'type' => 'personal', 'subscribe' => false, 'plan' => 'free', 'notes' => '']);
});

it('enforces and stores fields whose condition matches', function () {
    $input = ['name' => 'Ada', 'type' => 'business', 'subscribe' => '1', 'plan' => 'pro'];
    $html = ($this->signup)($input);

    // A checkbox (true), a list of values (pro) and a Step (business) each make their required field count.
    expect($html)
        ->toContain('id="form-signup-frequency-error"')
        ->toContain('id="form-signup-seats-error"')
        ->toContain('id="form-signup-company-error"')
        ->not->toContain('id="form-signup-vat-error"');
    expect($this->container->get(Submissions::class)->list('signup'))->toBeEmpty();

    ($this->signup)([...$input, 'frequency' => 'weekly', 'seats' => '5', 'company' => 'Acme']);

    expect($this->container->get(Submissions::class)->list('signup')[0]['data'])
        ->toMatchArray(['subscribe' => true, 'frequency' => 'weekly', 'seats' => '5', 'company' => 'Acme'])
        ->not->toHaveKey('vat');
});

it('enforces every field of a group whose single-value condition matches', function () {
    $html = ($this->signup)(['name' => 'Ada', 'type' => 'personal', 'plan' => 'enterprise', 'seats' => '50']);

    expect($html)->toContain('id="form-signup-vat-error"')->toContain('id="form-signup-invoice_email-error"');
});

it('renders the steps, the conditions and Back / Next, working without JavaScript', function () {
    $html = (string) $this->visit('/signup-page')->assertOk()->body;

    expect($html)
        ->toContain('<ol class="lapis-form-steps" aria-label="Form steps"><li aria-current="step"><span class="lapis-form-step-number">1</span> Your details</li>')
        ->toContain('<fieldset class="lapis-form-step" data-lapis-step="0" data-lapis-step-active><legend>Your details</legend>')
        ->toContain('data-lapis-step="2" data-lapis-show-when="{&quot;type&quot;:&quot;business&quot;}"')
        ->toContain('<div class="two" data-lapis-show-when="{&quot;plan&quot;:&quot;enterprise&quot;}">')
        ->toContain('<div class="form-field" data-lapis-show-when="{&quot;plan&quot;:[&quot;pro&quot;,&quot;enterprise&quot;]}">')
        ->toContain('data-lapis-step-of="Step {current} of {total}" hidden>Step 1 of 4</p>')
        ->toContain('<button type="button" class="btn" data-lapis-back hidden>Back</button><button type="button" class="btn" data-lapis-next hidden>Next</button>')
        ->toContain('<button type="submit" class="btn" data-lapis-final>')
        ->toContain('<script>(() => {')
        ->not->toContain('<fieldset class="lapis-form-step" data-lapis-step="1" hidden');

    // A form without conditions or steps gets no script.
    expect((string) $this->visit('/form-page')->body)->not->toContain('data-lapis-show-when')->not->toContain('lapisForm');
});

it('opens the first step with an error', function () {
    $html = ($this->signup)(['name' => 'Ada', 'type' => 'personal', 'plan' => 'pro']);

    expect($html)
        ->toContain('<li><span class="lapis-form-step-number">1</span> Your details</li><li aria-current="step"><span class="lapis-form-step-number">2</span> Plan</li>')
        ->toContain('<fieldset class="lapis-form-step" data-lapis-step="1" data-lapis-step-active>')
        ->toContain('hidden>Step 2 of 4</p>')
        ->toContain('value="Ada"');
});

it('puts the CSP nonce on the form script', function () {
    $nonce = $this->container->get(CspNonce::class)->value();
    $form = $this->container->get(FormRegistry::class)->get('signup');

    expect($this->container->get(FormRenderer::class)->render($form))->toContain("<script nonce=\"{$nonce}\">(() => {");
});

it('skips hidden File fields and enforces shown ones', function () {
    $form = new Form(
        title: 'Application',
        fields: [
            'type' => new Radio('Type', ['personal' => 'Personal', 'business' => 'Business'], required: true),
            'tax_cert' => new File('Tax certificate', required: true, accept: ['pdf'], showWhen: ['type' => 'business']),
        ],
    );
    $form->name = 'application';

    $files = $this->container->get(SubmissionFiles::class);
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    $tmp = (string) tempnam(sys_get_temp_dir(), prefix: 'lapis-form-upload-');
    file_put_contents($tmp, $pdf);
    $upload = new Upload(new UploadedFile($tmp, strlen($pdf), UPLOAD_ERR_OK, 'cert.pdf'));

    // Hidden: required File field is not checked and an uploaded file for it is ignored.
    [$values, $errors] = $form->validate(['type' => 'personal']);
    [$staged, $fileErrors] = $files->stage($form, ['tax_cert' => $upload], $values);
    expect($errors)->toBeEmpty()->and($fileErrors)->toBeEmpty()->and($staged)->toBeEmpty()->and($values)->not->toHaveKey('tax_cert');

    // Shown: required File field is enforced when missing, and staged when provided.
    [$values, $errors] = $form->validate(['type' => 'business']);
    [$staged, $fileErrors] = $files->stage($form, [], $values);
    expect($errors)->toBeEmpty()->and($fileErrors)->toHaveKey('tax_cert')->and($staged)->toBeEmpty();

    [$staged, $fileErrors] = $files->stage($form, ['tax_cert' => $upload], $values);
    expect($fileErrors)->toBeEmpty()->and($staged)->toHaveKey('tax_cert');
    $files->cleanup($staged);
});
