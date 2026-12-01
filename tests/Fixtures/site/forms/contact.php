<?php

declare(strict_types=1);


use Lapis\Forms\FieldGroup;
use Lapis\Forms\Fields\Checkbox;
use Lapis\Forms\Fields\Email;
use Lapis\Forms\Fields\Select;
use Lapis\Forms\Fields\Tel;
use Lapis\Forms\Fields\Text;
use Lapis\Forms\Fields\Textarea;
use Lapis\Forms\Form;

return new Form(
    title: 'Contact',
    fields: [
        'name' => new Text('Name', required: true, autocomplete: 'name'),
        'email' => new Email('E-mail address', required: true),
        'phone' => new Tel('Phone number', help: 'If you would rather talk on the phone.'),
        'topic' => new Select('Topic', ['appointment' => 'Appointment', 'question' => 'Question'], required: true),
        'message' => new Textarea('Message', required: true, max: 500),
        'privacy' => new Checkbox('I accept the privacy policy', required: true),
    ],
    groups: [new FieldGroup(['name', 'email'], class: 'two')],
    submit: 'Send',
    submitClass: 'btn',
    successTitle: 'Thank you!',
    successText: 'We will get back to you soon.',
    successClass: 'done',
    notify: ['office@example.com'],
    notifySetting: 'contact_email',
    webhooks: ['https://hooks.example.com/lapis'],
    retentionDays: 30,
    rateLimit: 3,
);
