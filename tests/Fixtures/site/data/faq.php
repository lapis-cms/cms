<?php

declare(strict_types=1);


use Lapis\Data\Columns\Integer;
use Lapis\Data\Columns\Slug;
use Lapis\Data\Columns\Text;
use Lapis\Data\Columns\Textarea;
use Lapis\Data\Table;

// A document collection: the rows are JSON, so changing the columns needs no migration.
return new Table(
    label: 'Frequently asked questions',
    columns: [
        'question' => new Text('Question', required: true),
        'slug' => new Slug(from: 'question'),
        'answer' => new Textarea('Answer'),
        'priority' => new Integer('Priority'),
    ],
    title: 'question',
    sortable: true,
    documents: true,
);
