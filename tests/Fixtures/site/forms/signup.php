<?php

declare(strict_types=1);

use Lapis\Forms\FieldGroup;
use Lapis\Forms\Fields\Checkbox;
use Lapis\Forms\Fields\Email;
use Lapis\Forms\Fields\Number;
use Lapis\Forms\Fields\Radio;
use Lapis\Forms\Fields\Select;
use Lapis\Forms\Fields\Text;
use Lapis\Forms\Fields\Textarea;
use Lapis\Forms\Form;
use Lapis\Forms\Step;

return new Form(
    title: 'Sign up',
    fields: [
        'name' => new Text('Name', required: true),
        'type' => new Radio('Account type', ['personal' => 'Personal', 'business' => 'Business'], required: true),
        'subscribe' => new Checkbox('Send me the newsletter'),
        'frequency' => new Select('How often', ['weekly' => 'Weekly', 'monthly' => 'Monthly'], required: true, showWhen: ['subscribe' => true]),
        'plan' => new Select('Plan', ['free' => 'Free', 'pro' => 'Pro', 'enterprise' => 'Enterprise'], required: true),
        'seats' => new Number('Seats', required: true)->showWhen(['plan' => ['pro', 'enterprise']]),
        'vat' => new Text('VAT number', required: true),
        'invoice_email' => new Email('Invoice e-mail', required: true),
        'company' => new Text('Company', required: true),
        'notes' => new Textarea('Notes'),
    ],
    groups: [new FieldGroup(['vat', 'invoice_email'], class: 'two', showWhen: ['plan' => 'enterprise'])],
    submitClass: 'btn',
    rateLimit: 50,
    steps: [
        new Step('Your details', ['name', 'type', 'subscribe', 'frequency']),
        new Step('Plan', ['plan', 'seats', 'vat', 'invoice_email']),
        new Step('Company', ['company'], showWhen: ['type' => 'business']),
        new Step('Anything else?', ['notes']),
    ],
);
