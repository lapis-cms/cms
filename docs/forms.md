---
title: Forms
description: A form is a file in forms/ that returns a Form. Lapis renders it, validates it, keeps spam out, stores the submissions and tells you about them.
section: Data and code
order: 20
---

# Forms

A form is a file in `forms/` that returns a `Form`, like a Tempest config: an object with named arguments. From that one definition, Lapis renders the form, validates what visitors send, keeps spam out, stores the submissions and tells you about them by e-mail or webhook.

## Defining a form

The fields come from `Lapis\Forms\Fields`, and the other arguments set the texts, the styling and what happens with a submission:

```php
<?php // forms/contact.php
use Lapis\Forms\{FieldGroup, Form};
use Lapis\Forms\Fields\{Checkbox, Email, Select, Tel, Text, Textarea};

return new Form(
    title: 'Contact',
    fields: [
        'name' => new Text('Your name', required: true, autocomplete: 'name'),
        'email' => new Email('Your e-mail', required: true),
        'phone' => new Tel('Phone'),
        'topic' => new Select('Topic', ['appointment' => 'Appointment', 'question' => 'Question'], required: true),
        'message' => new Textarea('Message', required: true, max: 2000),
        'privacy' => new Checkbox('I accept the privacy policy', required: true),
    ],
    groups: [new FieldGroup(['name', 'email'], class: 'two')],   // side by side, <div class="two">
    submit: 'Send',
    submitClass: 'btn',
    successTitle: 'Thank you!',
    successText: 'We will get back to you soon.',
    successClass: 'done',
    successTitleClass: 'big',
    notifySetting: 'email',                    // e-mail to the address in a setting (and/or notify: ['…'])
    webhooks: ['https://hooks.example.com/…'], // JSON POST
    retentionDays: 365,                        // submissions are deleted after this
    rateLimit: 5,                              // per IP, per 10 minutes
);
```

These field types are available: `Text`, `Email`, `Tel`, `Url`, `Number`, `Date`, `Textarea`, `Select`, `Radio`, `Checkbox` and `File`. Webhook URLs must use `https://`. Notifications go to `notifySetting` (the address in a global setting), to any addresses listed in `notify`, or both.

To scaffold a new form file in `forms/`, run `./lapis make:form <name>`.

## Conditional fields

A field, a `FieldGroup` or a `Step` can depend on what the visitor has chosen. Give it `showWhen`, with the names of the other fields and the values that show it:

```php
'type' => new Radio('Account type', ['personal' => 'Personal', 'business' => 'Business'], required: true),
'company' => new Text('Company', required: true, showWhen: ['type' => 'business']),
'seats' => new Number('Seats', required: true)->showWhen(['plan' => ['pro', 'enterprise']]),
'frequency' => new Select('How often', ['weekly' => 'Weekly', 'monthly' => 'Monthly'], showWhen: ['subscribe' => true]),

groups: [new FieldGroup(['vat', 'invoice_email'], class: 'two', showWhen: ['plan' => 'enterprise'])],
```

- A single value shows the field when the other field has that value.
- A list shows it when the other field has any of the values.
- `true` shows it when a checkbox is ticked, and `false` when it is not.
- With more than one field named, all of them must match.

The server decides on the submitted values. A hidden field is not checked, so a hidden `required` field never blocks the form, and its value is not stored, mailed or sent to the webhooks. A field that depends on a hidden field sees it as empty.

In the browser, a small script shows and hides the fields as the visitor fills in the form, and disables the hidden ones, so the browser does not ask for them either. It is only on the page when a form uses `showWhen` or steps, and it carries the [CSP nonce](security.md#csp-nonces). Without JavaScript every field shows, and the server still ignores the hidden ones. The script hides with the `hidden` attribute, so a group class that sets `display` needs `[hidden] { display: none }` in your CSS too.

## Multi-step forms

A long form reads better in steps. List the fields of each step in `steps`, like the fields of a group. Every field must be in one of the steps:

```php
use Lapis\Forms\Step;

return new Form(
    title: 'Sign up',
    fields: [/* … */],
    steps: [
        new Step('Your details', ['name', 'email', 'type']),
        new Step('Company', ['company', 'vat'], showWhen: ['type' => 'business']),
        new Step('Anything else?', ['message', 'privacy']),
    ],
);
```

The form gets a step indicator (`<ol class="lapis-form-steps">`, the current step marked with `aria-current="step"`), a "Step 2 of 3" line, and Back and Next buttons in the button's `submitClass`. Next checks the fields of the current step first, and Enter in a field moves on too. A step hidden by its `showWhen` is skipped and left out of the count. The captcha and the submit button appear on the last step.

All the steps are sent together as one submission. When the server finds an error, the form opens at the first step with an error. Without JavaScript all the steps show one after the other, with the submit button at the end.

## On a page

Put the form into a template with `<x-form>` and the name of its file:

```html
<x-form name="contact" class="contact-form" />
```

Editors may change the labels, the help texts, the button and the success message on the page. The texts are the same on every page that shows the form.

The form works without JavaScript: it sends a POST, and the visitor comes back to the same page. The `?form=` parameter of that answer keeps it out of the page cache. With htmx on the page, the form is swapped in place instead. Errors show next to their fields, and the typed data stays.

On a successful, non-spam submission (never for bot submissions), Lapis sets `data-lapis-form-submitted="<name>"` on the rendered `.lapis-form` container. For htmx requests, the response also includes `HX-Trigger: {"lapis:form-submitted":{"form":"<name>"}}`. Analytics and conversion scripts can listen for `lapis:form-submitted` on htmx swaps or check for `[data-lapis-form-submitted]` after a full-page redirect.

### Your own fields

Between the tags of `<x-form>`, write the fields and the button yourself when the form needs HTML of its own. The inputs carry the names of the fields in `forms/contact.php`:

```html
<x-form name="contact" class="contact-form">
    <div class="row">
        <label>Name <input name="name" class="input" required></label>
        <label>E-mail <input name="email" type="email" class="input" required></label>
    </div>
    <textarea name="message" placeholder="How can we help?" required></textarea>
    <x-block name="contact_send" tag="button">Send</x-block>
</x-form>
```

Lapis adds the address, the spam protection and the captcha (right before the first submit button, or at the end when there is none). After an error it puts back what the visitor typed (never into `<input type="password">` or `<input type="hidden">`), shows each error after its input or after its wrapping `<label>` (`<small class="form-error">`) and marks the input with `aria-invalid`. An error for a field without a visible input shows at the top. The success message is the form's usual one.

- The rules are still those of `forms/contact.php`. The `required` in your HTML only helps the browser.
- A checkbox needs `value="1"`, and radio buttons and options need the values listed in the form's file.
- `showWhen` and steps show and hide only the fields Lapis renders. The server applies their rules either way.
- With htmx on the page such a form is sent as a normal page load.

## File uploads

Add a `File` field to accept attachments such as resumes or photos:

```php
use Lapis\Forms\Fields\File;

'cv' => new File(
    label: 'Resume (PDF)',
    required: true,
    accept: ['pdf', 'docx'], // default: ['pdf', 'jpg', 'jpeg', 'png', 'webp']
    maxMb: 5,                // default: 5, capped by lapis.config.php maxUploadMb
    attach: true,            // attach to notification e-mails (default: true)
),
```

When a form contains a `File` field, Lapis automatically adds `enctype="multipart/form-data"` to `<form>` and renders the `accept` attribute along with a hint showing the allowed types and size limit.

Every uploaded file is checked against both the extension allow-list and its real MIME type (`finfo`), so executable scripts or HTML disguised as a PDF or image are rejected. Accepted files are stored privately under `storage/forms/` outside `public/`, with random filenames. They are never directly web-accessible.

Signed-in editors download attached files from the Submissions panel through an authenticated endpoint (`/_lapis/api/forms/{form}/submissions/{id}/file/{field}`) that sends `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`. When `attach: true` is set, Lapis also attaches the file to the notification e-mail. Deleting a submission or pruning expired ones with `./lapis forms:prune` automatically removes its stored files from disk.

## Spam protection

Every form is protected in several ways at once:

- a honeypot field, and a signed time trap for submissions sent within 3 seconds,
- a limit per IP address (`rateLimit`), where the stored key is only a hash,
- optionally a captcha.

Name one in `lapis.config.php`, and put its keys into `.env`. Without both keys it is off, so a local copy of the site works without them.

```php
use Lapis\Forms\FriendlyCaptcha;
use Lapis\Forms\HCaptcha;
use Lapis\Forms\ReCaptcha;
use Lapis\Forms\Turnstile;

captcha: Turnstile::fromEnv(),                     // TURNSTILE_SITE_KEY, TURNSTILE_SECRET
captcha: HCaptcha::fromEnv(),                      // HCAPTCHA_SITE_KEY, HCAPTCHA_SECRET
captcha: ReCaptcha::fromEnv(),                     // v2, the box: RECAPTCHA_SITE_KEY, RECAPTCHA_SECRET
captcha: ReCaptcha::fromEnv(version: 3),           // v3, no box: a score of at least 0.5 (minScore:)
captcha: FriendlyCaptcha::fromEnv(),               // FRIENDLY_CAPTCHA_SITE_KEY, FRIENDLY_CAPTCHA_API_KEY (eu: true for EU)
```

| Captcha | What the visitor sees | Cookies |
|---|---|---|
| Cloudflare Turnstile | a small box, it mostly solves itself | none, as the service says |
| hCaptcha | a box, sometimes a puzzle | yes |
| reCAPTCHA v2 | the "I'm not a robot" box | yes (Google) |
| reCAPTCHA v3 | nothing, a score in the background | yes (Google) |
| Friendly Captcha | a small box that solves itself | none, as the service says |

The widget goes before the form's button, and the server asks the service before the submission is stored. A failed answer shows the form again with "The check failed. Please try again." When the service does not answer, the submission goes through to the other checks, so an outage loses no message. The reCAPTCHA v3 token is fetched when the visitor sends the form (with htmx too), and it counts when its score reaches `minScore`.

The keys stay in `.env`, not in the editor's settings: a secret there would be in the database and in every backup. A captcha that sets cookies is a service to list in your cookie notice. A captcha of your own implements `Lapis\Forms\Captcha` (`enabled()`, `widget()`, and `verify()`, which returns `null` when the service did not answer).

Bots get a success answer, so they do not learn anything, but nothing they send is stored or passed on.

## Submissions

Submissions are stored in the database, without the visitor's IP address or user agent. They are deleted after `retentionDays` by `./lapis forms:prune`, which runs daily.

When [mail](email.md) is configured, Lapis sends a notification with the visitor's address as Reply-To, and it posts the submission to the webhooks, which are retried until they answer (see [Outgoing webhooks](plugins.md#outgoing-webhooks)). Both happen after the visitor has the answer, so a slow mail server does not slow down the form. To reject a validated submission before anything is stored or mailed, listen to the `FormSubmitting` [event](plugins.md#events) and call `$event->fail($message, $field)`. For your own handling after a submission is saved, listen to `FormSubmitted`.

Editors read the submissions in the toolbar's Submissions panel. They can mark them read or unread, delete them, and download them as CSV (separated by semicolons, in UTF-8, and protected against spreadsheet formulas).

## GDPR lookup, export and erasure

Admins can handle data subject requests for any e-mail address across every form at once.

In the editor, open the **Submissions** panel and switch to the **GDPR lookup** tab. Enter an e-mail address to list all matching submissions across all forms (case-insensitive exact match on any stored field), then export them as JSON or CSV, or permanently erase all of them after confirming in the modal.

From the command line:

```bash
./lapis gdpr:find alice@example.com
./lapis gdpr:export alice@example.com --format=json --output=storage/alice.json
./lapis gdpr:export alice@example.com --format=csv
./lapis gdpr:delete alice@example.com --force
```

Every erasure records a single `gdpr.erased` entry in the audit log with a redacted address, its SHA-256 hash and the number of deleted submissions per form, so no erased personal data stays in the log.

## Visual Form Builder

Admins can also build and edit forms directly in the editor without writing PHP files. Open the **Submissions** panel and switch to the **Form builder** tab.

- Click **+ New form** to set a title, slug, submit button label, thank-you message and optional notification e-mail.
- Add, reorder or remove fields of type `Text`, `Email`, `Textarea`, `Select`, `Radio`, `Checkbox`, `Number`, `Date`, `Tel` and `Url`, with required toggles, help texts, option lists and conditional `showWhen` rules.
- Copy the generated `<x-form name="event-rsvp" />` snippet into any template.

Custom forms are stored in the `custom_forms` database table and discovered automatically alongside `forms/*.php`. Validation, spam protection, mail notifications, CSV export and GDPR lookup all work the same way for both.

Code-defined forms in `forms/*.php` are marked with a **Code** badge and stay read-only in the UI so editors cannot overwrite code definitions. Deleting a custom form removes its definition while keeping existing submissions intact. Every create, update and delete action is recorded in the audit log (`form.created`, `form.updated`, `form.deleted`).

## In tests

In [tests](testing.md), `$this->submitForm('contact', [...], from: '/contact')` posts a form with a valid spam token automatically, and `$this->assertFormSubmitted()`, `$this->assertFormNotSubmitted()` and `$this->assertSubmissionCount()` verify stored submissions. When posting manually, `$this->formToken()` returns the hidden fields that a valid test submission needs.
