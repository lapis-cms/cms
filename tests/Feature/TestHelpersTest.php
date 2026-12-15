<?php

declare(strict_types=1);

use Lapis\Forms\SpamGuard;
use Lapis\Tests\Helpers;
use PHPUnit\Framework\AssertionFailedError;

it('submits a form with a valid spam token and redirects back to the source page', function () {
    $this->fakeMail();
    $this->fakeHttp();

    $this->submitForm('contact', Helpers::formInput(), from: '/form-page')->assertRedirect('/form-page?form=contact#form-contact');

    $this
        ->assertFormSubmitted('contact')
        ->assertFormSubmitted('contact', ['name' => 'Test User', 'email' => 'user@example.com', 'privacy' => true])
        ->assertSubmissionCount('contact', 1);
});

it('defaults submitForm() to the root path and supports custom headers such as htmx', function () {
    $this->fakeMail();
    $this->fakeHttp();

    $this->submitForm('contact', Helpers::formInput())->assertRedirect('/?form=contact#form-contact');

    $this
        ->submitForm('contact', Helpers::formInput(['name' => 'Ada', 'email' => 'ada@example.com']), headers: ['HX-Request' => 'true'])
        ->assertOk()
        ->assertHeaderContains('HX-Trigger', '{"lapis:form-submitted":{"form":"contact"}}');

    $this
        ->assertSubmissionCount('contact', 2)
        ->assertFormSubmitted('contact', ['name' => 'Test User'])
        ->assertFormSubmitted('contact', ['name' => 'Ada', 'email' => 'ada@example.com']);
});

it('lets callers override spam fields and rejects invalid or unknown form submissions', function () {
    $this->submitForm('contact', Helpers::formInput([SpamGuard::HONEYPOT => 'http://spam.example']), headers: ['HX-Request' => 'true'])->assertOk();

    $this->submitForm('contact', Helpers::formInput(['email' => 'not-an-email']), headers: ['HX-Request' => 'true'])->assertOk();

    $this->submitForm('does-not-exist', Helpers::formInput())->assertNotFound();

    $this->assertFormNotSubmitted('contact')->assertSubmissionCount('contact', 0);
});

it('fails form submission assertions when expectations are not met', function () {
    expect(fn () => $this->assertFormSubmitted('contact'))->toThrow(AssertionFailedError::class);

    $this->fakeMail();
    $this->fakeHttp();
    $this->submitForm('contact', Helpers::formInput(), headers: ['HX-Request' => 'true'])->assertOk();

    expect(fn () => $this->assertFormSubmitted('contact', ['email' => 'other@example.com']))
        ->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->assertFormNotSubmitted('contact'))
        ->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->assertSubmissionCount('contact', 2))
        ->toThrow(AssertionFailedError::class);
});

it('asserts record presence, absence and count on SQL data tables', function () {
    $this->assertRecordCount('products', 0)->assertRecordMissing('products', ['slug' => 'yoga-pass']);

    $products = $this->table('products');
    $products->create(['name' => 'Yoga Pass', 'price' => 55_000, 'category' => 'yoga', 'available' => true]);
    $products->create(['name' => 'Gift Card', 'price' => null, 'available' => false]);

    $this
        ->assertRecordCount('products', 2)
        ->assertRecordExists('products', ['slug' => 'yoga-pass', 'price' => 55_000, 'available' => true])
        ->assertRecordExists('products', ['name' => 'Gift Card', 'price' => null, 'available' => false])
        ->assertRecordMissing('products', ['slug' => 'yoga-pass', 'available' => false])
        ->assertRecordMissing('products', ['slug' => 'unknown']);
});

it('asserts record presence, absence and count on document collections', function () {
    $this->assertRecordCount('faq', 0)->assertRecordMissing('faq', ['question' => 'How does it work?']);

    $this->table('faq')->create(['question' => 'How does it work?', 'answer' => 'Simply.', 'priority' => 1]);

    $this
        ->assertRecordCount('faq', 1)
        ->assertRecordExists('faq', ['question' => 'How does it work?', 'priority' => 1])
        ->assertRecordMissing('faq', ['question' => 'Other question']);
});

it('fails data table assertions when expectations are not met', function () {
    $this->table('products')->create(['name' => 'Single', 'price' => 12_000]);

    expect(fn () => $this->assertRecordExists('products', ['slug' => 'single', 'price' => 99_999]))
        ->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->assertRecordMissing('products', ['slug' => 'single']))
        ->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->assertRecordCount('products', 5))
        ->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->assertRecordExists('nonexistent', ['name' => 'x']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->assertRecordExists('products', ['unknown_column' => 'x']))
        ->toThrow(InvalidArgumentException::class);
});
