<?php

declare(strict_types=1);

use Lapis\Forms\Fields\Email;
use Lapis\Forms\Fields\File;
use Lapis\Forms\Fields\Text;
use Lapis\Forms\Form;

return new Form(
    title: 'Job Application',
    fields: [
        'name' => new Text('Name', required: true),
        'email' => new Email('E-mail address', required: true),
        'cv' => new File(
            label: 'Resume (PDF)',
            required: true,
            accept: ['pdf', 'png'],
            maxMb: 1,
            attach: true,
        ),
        'portfolio' => new File(
            label: 'Portfolio',
            required: false,
            accept: ['pdf'],
            maxMb: 2,
            attach: false,
        ),
    ],
    notify: ['hr@example.com'],
    retentionDays: 30,
    rateLimit: 20,
);
