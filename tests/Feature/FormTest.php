<?php

declare(strict_types=1);

use Lapis\Assets\HttpFetcher;
use Lapis\Assets\HttpResult;
use Lapis\Database\Db;
use Lapis\Forms\Captcha;
use Lapis\Forms\SpamGuard;
use Lapis\Forms\Submissions;
use Lapis\Forms\Turnstile;
use Lapis\Tests\Helpers;

it('renders the form with editable labels and spam traps', function () {
    $html = (string) $this->visit('/form-page')->assertOk()->body;

    expect($html)
        ->toContain('<div class="lapis-form" id="form-contact">')
        ->toContain('action="/_lapis/forms/contact"')
        ->toContain('hx-post="/_lapis/forms/contact"')
        ->toContain('hx-target="this"')
        ->toContain('hx-swap="innerHTML"')
        ->toContain('hx-select="form &gt; *"')
        ->toContain('class="contact"')
        ->toContain('<div class="two"><label><span class="form-label">N')
        ->toContain('name="_website"')
        ->toContain('name="_t"')
        ->toContain('<option value="appointment">')
        ->toContain('aria-describedby="form-contact-phone-help"');

    $this->actingAsEditor();
    expect((string) $this->visit('/form-page')->body)->toContain('data-lapis-block="form.contact.name.label"')->toContain('data-lapis-block="form.contact.submit"');
});

it('stores a valid submission and notifies by e-mail and webhook', function () {
    $mail = $this->fakeMail();
    $http = $this->fakeHttp();

    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: [
        'Referer' => 'https://example.test/form-page',
        'Host' => 'example.test',
    ])->assertRedirect('/form-page?form=contact#form-contact');

    $stored = $this->container->get(Submissions::class)->list('contact');
    expect($stored)
        ->toHaveCount(1)
        ->and($stored[0]['data'])
        ->toMatchArray(['name' => 'Test User', 'privacy' => true, 'message' => "Hello!\nI would like an appointment."])
        ->and($stored[0]['data'])
        ->not->toHaveKey('_t');

    expect($mail->sent)
        ->toHaveCount(1)
        ->and($mail->sent[0]->to)
        ->toBe(['office@example.com', 'owner@example.com'])
        ->and($mail->sent[0]->replyTo)
        ->toBe('user@example.com')
        ->and($mail->sent[0]->text)
        ->toContain('I would like an appointment');
    expect($http->posted[0]['url'])->toBe('https://hooks.example.com/lapis')->and($http->posted[0]['body']['data']['email'])->toBe('user@example.com');

    // Back on the page (not from the page cache): the success message.
    $this->assertSeeText($this->visit('/form-page', ['form' => 'contact'])->assertOk(), 'Thank you!');
    $this->assertDontSeeText($this->visit('/form-page', ['form' => 'contact']), 'Thank you!'); // shown once
});

it('shows errors per field and keeps the input', function () {
    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...['email' => 'not-an-email', 'topic' => 'other', 'privacy' => '']]), headers: [
        'Referer' => 'https://example.test/form-page',
        'Host' => 'example.test',
    ]);

    $html = html_entity_decode((string) $this->visit('/form-page', ['form' => 'contact'])->body);

    expect($html)
        ->toContain('This does not look like a valid e-mail address.')
        ->toContain('Choose one of the options.')
        ->toContain('Please tick this box.')
        ->toContain('value="Test User"')
        ->toContain('aria-invalid="true"');
    expect($this->container->get(Submissions::class)->list('contact'))->toBeEmpty();
});

it('takes the fields and the button from between the tags', function () {
    $html = (string) $this->visit('/own-form-page')->assertOk()->body;

    expect($html)
        ->toContain('<div class="field"><input name="name" class="wide" placeholder="Your name" required')
        ->toContain('action="/_lapis/forms/contact"')
        ->toContain('class="own"')
        ->toContain('name="_website"')
        ->toContain('name="_t"')
        ->toContain('Send it')
        ->not->toContain('hx-post')
        ->not->toContain('form-label')
        ->not->toContain('class="btn"');

    $this->http->post('/_lapis/forms/contact', Helpers::formInput($this->formToken()), headers: [
        'Referer' => 'https://example.test/own-form-page',
        'Host' => 'example.test',
    ])->assertRedirect('/own-form-page?form=contact#form-contact');

    expect($this->container->get(Submissions::class)->list('contact'))->toHaveCount(1);
    $this->assertSeeText($this->visit('/own-form-page', ['form' => 'contact'])->assertOk(), 'Thank you!');
});

it('puts the errors and the typed values into the markup of the site', function () {
    $this->http->post(
        '/_lapis/forms/contact',
        Helpers::formInput([
            ...$this->formToken(),
            'name' => '"><script>alert(1)</script>',
            'email' => 'not-an-email',
            'phone' => 'x',
            'topic' => 'question',
            'message' => '</textarea><img src=x onerror=alert(1)>',
            'privacy' => '',
        ]),
        headers: ['Referer' => 'https://example.test/own-form-page', 'Host' => 'example.test'],
    );

    $html = (string) $this->visit('/own-form-page', ['form' => 'contact'])->body;
    $form = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form.own');

    expect($form->querySelector('[name=name]')->getAttribute('value'))
        ->toBe('"><script>alert(1)</script>')
        ->and($form->querySelector('[name=name]')->hasAttribute('aria-invalid'))
        ->toBeFalse()
        ->and($form->querySelector('[name=message]')->textContent)
        ->toBe('</textarea><img src=x onerror=alert(1)>')
        ->and($form->querySelector('script, img'))
        ->toBeNull()
        ->and($form->querySelector('[name=topic] [selected]')->getAttribute('value'))
        ->toBe('question')
        ->and($form->querySelector('[name=email]')->getAttribute('value'))
        ->toBe('not-an-email')
        ->and($form->querySelector('[name=email]')->getAttribute('aria-describedby'))
        ->toBe('form-contact-email-error')
        ->and($form->querySelector('[name=email] + small.form-error')->id)
        ->toBe('form-contact-email-error')
        ->and($form->querySelector('[name=privacy]')->hasAttribute('checked'))
        ->toBeFalse()
        ->and($form->querySelector('[name=privacy] + small.form-error'))
        ->not->toBeNull();
});

it('shows the error of a field that is not in the markup of the site', function () {
    $form = $this->container->get(Lapis\Forms\FormRegistry::class)->get('contact');

    expect(Lapis\Forms\OwnMarkup::render($form, '<input name="email">', [], ['topic' => 'Pick <one>.'])[0])
        ->toBe('<p class="form-error" role="alert">Topic: Pick &lt;one&gt;.</p><input name="email" value="">');
});

it('ignores non-field controls, keeps hidden values and never refills passwords in own markup', function () {
    $form = $this->container->get(Lapis\Forms\FormRegistry::class)->get('contact');
    $markup = <<<'HTML'
    <button name="email" value="go">Go</button>
    <input type="submit" name="phone" value="Call">
    <input type="button" name="phone" value="Btn">
    <input type="reset" name="phone" value="Clr">
    <input type="image" name="phone" src="/call.png" alt="Call">
    <input type="hidden" name="topic" value="appointment">
    <input type="password" name="name">
    HTML;

    $html = Lapis\Forms\OwnMarkup::render(
        $form,
        $markup,
        ['name' => 'typed-value', 'email' => 'bad', 'phone' => '123', 'topic' => 'question'],
        ['name' => 'Too short.', 'email' => 'Bad e-mail.', 'phone' => 'Bad phone.', 'topic' => 'Bad topic.'],
    )[0];
    $doc = Dom\HTMLDocument::createFromString("<!DOCTYPE html><body>{$html}</body>", LIBXML_NOERROR);

    expect($doc->querySelector('button[name=email]')->getAttribute('value'))
        ->toBe('go')
        ->and($doc->querySelector('button[name=email]')->hasAttribute('aria-invalid'))
        ->toBeFalse()
        ->and($doc->querySelector('input[type=submit][name=phone]')->getAttribute('value'))
        ->toBe('Call')
        ->and($doc->querySelector('[name=phone][aria-invalid]'))
        ->toBeNull()
        ->and($doc->querySelector('input[type=hidden][name=topic]')->getAttribute('value'))
        ->toBe('appointment')
        ->and($doc->querySelector('input[type=hidden][name=topic]')->hasAttribute('aria-invalid'))
        ->toBeFalse()
        ->and($doc->querySelector('input[type=password][name=name]')->hasAttribute('value'))
        ->toBeFalse()
        ->and($doc->querySelector('input[type=password][name=name]')->getAttribute('aria-invalid'))
        ->toBe('true')
        ->and($doc->querySelector('input[type=password][name=name] + small.form-error')?->id)
        ->toBe('form-contact-name-error')
        ->and($html)
        ->toContain('<p class="form-error" role="alert">E-mail address: Bad e-mail.</p>')
        ->toContain('<p class="form-error" role="alert">Phone number: Bad phone.</p>')
        ->toContain('<p class="form-error" role="alert">Topic: Bad topic.</p>')
        ->not->toContain('Name: Too short.');
});

it('puts the field error after a wrapping label in own markup', function () {
    $form = $this->container->get(Lapis\Forms\FormRegistry::class)->get('contact');
    $markup = <<<'HTML'
    <label class="r1"><input type="radio" name="topic" value="appointment"> Appointment</label>
    <label class="r2"><input type="radio" name="topic" value="question"> Question</label>
    <label class="check"><input type="checkbox" name="privacy" value="1"> I agree</label>
    HTML;

    $html = Lapis\Forms\OwnMarkup::render($form, $markup, [], ['topic' => 'Pick one.', 'privacy' => 'Tick this.'])[0];
    $doc = Dom\HTMLDocument::createFromString("<!DOCTYPE html><body>{$html}</body>", LIBXML_NOERROR);

    expect($doc->querySelector('label small.form-error'))
        ->toBeNull()
        ->and($doc->querySelector('label.r1 + small.form-error'))
        ->toBeNull()
        ->and($doc->querySelector('label.r2 + small.form-error')?->id)
        ->toBe('form-contact-topic-error')
        ->and($doc->querySelector('label.check + small.form-error')?->id)
        ->toBe('form-contact-privacy-error')
        ->and($doc->querySelector('label.check')?->textContent)
        ->toBe(' I agree');
});

it('keeps own markup byte for byte when nothing was submitted and adds the hidden submit button only when needed', function () {
    $pageHtml = (string) $this->visit('/own-form-page')->assertOk()->body;
    $pageForm = Dom\HTMLDocument::createFromString($pageHtml, LIBXML_NOERROR)->querySelector('form.own');

    expect($pageForm->querySelector('button[hidden]'))->toBeNull();

    $form = $this->container->get(Lapis\Forms\FormRegistry::class)->get('contact');
    $renderer = $this->container->get(Lapis\Forms\FormRenderer::class);

    $withSubmit = "<input name='email' disabled /><button>Send</button>";
    expect($renderer->render($form, markup: $withSubmit))
        ->toContain($withSubmit)
        ->not->toContain('display:none');

    $withoutSubmit = "<input name='email' disabled /><button type='button'>Help</button>";
    expect($renderer->render($form, markup: $withoutSubmit))
        ->toContain($withoutSubmit)
        ->toContain('<button type="submit" hidden style="display:none"');
});

it('places the captcha before the first submit button in own markup', function () {
    Helpers::withCaptcha($this->container, new Turnstile('site-key', 'secret'));

    $pageHtml = (string) $this->visit('/own-form-page')->assertOk()->body;
    $pageForm = Dom\HTMLDocument::createFromString($pageHtml, LIBXML_NOERROR)->querySelector('form.own');

    expect($pageHtml)
        ->toContain('<div class="cf-turnstile" data-sitekey="site-key"></div>')
        ->and(strpos($pageHtml, needle: 'cf-turnstile'))
        ->toBeLessThan(strpos($pageHtml, needle: 'Send it'))
        ->and($pageForm->querySelector('button[hidden]'))
        ->toBeNull();

    $form = $this->container->get(Lapis\Forms\FormRegistry::class)->get('contact');
    $renderer = $this->container->get(Lapis\Forms\FormRenderer::class);

    $wrapped = '<input name="email"><button type="button">Cancel</button><div class="actions"><input type="image" src="/go.png" alt="Go"></div>';
    $wrappedHtml = $renderer->render($form, markup: $wrapped);
    $wrappedDoc = Dom\HTMLDocument::createFromString("<!DOCTYPE html><body>{$wrappedHtml}</body>", LIBXML_NOERROR);

    expect($wrappedDoc->querySelector('.actions > .cf-turnstile:has(+ script, + input[type=image])'))
        ->not
        ->toBeNull()
        ->and($wrappedDoc->querySelector('button[hidden]'))
        ->toBeNull();

    $withoutSubmit = "<input name='email' /><button type='button'>Help</button>";
    $withoutSubmitHtml = $renderer->render($form, markup: $withoutSubmit);

    expect($withoutSubmitHtml)
        ->toContain($withoutSubmit)
        ->toContain('<button type="submit" hidden style="display:none"')
        ->and(strpos($withoutSubmitHtml, needle: 'Help'))
        ->toBeLessThan(strpos($withoutSubmitHtml, needle: 'cf-turnstile'));
});

it('answers htmx with the form in place', function () {
    $errorResponse = $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...['name' => '']]), headers: [
        'HX-Request' => 'true',
    ])->assertOk();
    $errors = (string) $errorResponse->body;
    expect($errors)->toStartWith('<div class="lapis-form" id="form-contact">')->toContain('Please fill in this field.');
    $errorResponse->assertDoesNotHaveHeader('HX-Retarget');

    $successResponse = $this->http
        ->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: ['HX-Request' => 'true'])
        ->assertOk()
        ->assertHeaderContains('HX-Retarget', 'closest .lapis-form')
        ->assertHeaderContains('HX-Reswap', 'outerHTML')
        ->assertHeaderContains('HX-Reselect', '.lapis-form')
        ->assertHeaderContains('HX-Trigger', '{"lapis:form-submitted":{"form":"contact"}}');
    $success = (string) $successResponse->body;
    expect(html_entity_decode($success))
        ->toContain('data-lapis-form-submitted="contact"')
        ->toContain('<div class="done" role="status">')
        ->toContain('Thank you!');
});

it('silently drops spam: honeypot, missing or too fresh token', function (array $overrides) {
    $mail = $this->fakeMail();

    if (($overrides[SpamGuard::STAMP] ?? null) === 'FRESH') {
        $overrides[SpamGuard::STAMP] = $this->container->get(SpamGuard::class)->token();
    }

    $httpResponse = $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...$overrides]), headers: [
        'HX-Request' => 'true',
    ])->assertOk();
    $httpResponse->assertDoesNotHaveHeader('HX-Trigger');
    $response = (string) $httpResponse->body;

    expect(html_entity_decode($response))->toContain('Thank you!')->not->toContain('data-lapis-form-submitted');
    expect($this->container->get(Submissions::class)->list('contact'))->toBeEmpty()->and($mail->sent)->toBeEmpty();
})->with([
    'honeypot' => [[SpamGuard::HONEYPOT => 'http://spam.example']],
    'no token' => [[SpamGuard::STAMP => '']],
    'forged token' => [[SpamGuard::STAMP => (time() - 60) . '.hamis']],
    'too fast' => [[SpamGuard::STAMP => 'FRESH']],
]);

it('limits submissions per IP', function () {
    $this->http->fromIp('203.0.113.20');

    foreach (range(1, end: 3) as $_) {
        $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: ['HX-Request' => 'true']);
    }

    $html = html_entity_decode((string) $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: ['HX-Request' => 'true'])->body);
    expect($html)->toContain('Too many submissions')->and($this->container->get(Submissions::class)->list('contact'))->toHaveCount(3);
});

it('never redirects to another site after a submission', function () {
    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...['name' => '']]), headers: [
        'Referer' => 'https://evil.example/x',
    ])->assertRedirect('/?form=contact#form-contact');
});

it('gives editors the submissions, read state, CSV and deletion', function () {
    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: ['HX-Request' => 'true']);
    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...['name' => '=HYPERLINK("x")']]), headers: ['HX-Request' => 'true']);
    $this->actingAsEditor();

    $forms = $this->http->get('/_lapis/api/forms')->assertOk()->body['items'];
    expect($forms[0])->toMatchArray(['name' => 'contact', 'title' => 'Contact', 'total' => 2, 'unread' => 2]);

    $items = $this->http->get('/_lapis/api/forms/submissions', ['form' => 'contact'])->body['items'];
    $this->api()->post('forms/read', ['id' => $items[0]['id']])->assertOk();
    expect($this->http->get('/_lapis/api/forms')->body['items'][0]['unread'])->toBe(1);

    $csv = (string) $this->http->get('/_lapis/api/forms/export', ['form' => 'contact'])->assertOk()->body;
    expect($csv)
        ->toStartWith("\xEF\xBB\xBF")
        ->toContain('Name;"E-mail address"')
        ->toContain("'=HYPERLINK") // no formulas from visitors in a spreadsheet
        ->toContain("\"'+36 30 123 4567\""); // a leading + would be a formula in Excel too

    $this->api()->post('forms/delete', ['id' => $items[0]['id']])->assertOk();
    expect($this->container->get(Submissions::class)->list('contact'))->toHaveCount(1);
});

it('deletes submissions after the retention period', function () {
    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: ['HX-Request' => 'true']);
    $this->container->get(Db::class)->run("UPDATE form_submissions SET created_at = '2000-01-01 00:00:00'");

    $this->console->call('forms:prune')->assertSuccess()->assertContains('1 old submissions deleted');
    expect($this->container->get(Submissions::class)->list('contact'))->toBeEmpty();
});

it('answers 404 for unknown forms', function () {
    $this->http->post('/_lapis/forms/nincs', Helpers::formInput([...$this->formToken(), ...[]]))->assertNotFound();
});

it('asks the captcha: its widget in the form, a failed answer refused, a passed one stored', function () {
    $http = $this->fakeHttp(['challenges.cloudflare.com/turnstile/v0/siteverify' => '{"success":false}']);
    Helpers::withCaptcha($this->container, new Turnstile('site-key', 'secret'));

    expect((string) $this->visit('/form-page')->body)->toContain('<div class="cf-turnstile" data-sitekey="site-key"></div>');

    $post = fn (array $input): string => html_entity_decode((string) $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...$input]), headers: [
        'HX-Request' => 'true',
    ])->body);

    expect($post([]))->toContain('Please try again'); // no answer at all
    expect($post(['cf-turnstile-response' => 'wrong']))->toContain('Please try again');
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    expect($http->posted[0]['body'])->toMatchArray(['secret' => 'secret', 'response' => 'wrong']);
    expect($this->container->get(Submissions::class)->list('contact'))->toBeEmpty();

    $http->respond('challenges.cloudflare.com/turnstile/v0/siteverify', '{"success":true}');
    expect($post(['cf-turnstile-response' => 'right']))->toContain('Thank you!');
    expect($this->container->get(Submissions::class)->list('contact'))->toHaveCount(1);
});

it('lets a submission through when the captcha service does not answer', function () {
    Helpers::withCaptcha($this->container, new class implements Captcha {
        public function enabled(): bool
        {
            return true;
        }

        public function widget(): string
        {
            return '';
        }

        public function verify(array $input, ?string $ip, HttpFetcher $http): ?bool
        {
            return null;
        }
    });

    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: ['HX-Request' => 'true'])->assertOk();

    expect($this->container->get(Submissions::class)->list('contact'))
        ->toHaveCount(1)
        ->and(new HttpResult(0)->verdict())
        ->toBeNull()
        ->and(new HttpResult(503)->verdict())
        ->toBeNull()
        ->and(new HttpResult(200, '{"success":true}')->verdict())
        ->toBeTrue()
        ->and(new HttpResult(400, 'nonsense')->verdict())
        ->toBeFalse();
});
