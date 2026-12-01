<?php

declare(strict_types=1);


use Lapis\Data\Columns\Email;
use Lapis\Data\Columns\Image;
use Lapis\Data\Columns\Integer;
use Lapis\Data\Columns\RichText;
use Lapis\Data\Columns\Select;
use Lapis\Data\Columns\Slug;
use Lapis\Data\Columns\Text;
use Lapis\Data\Columns\Toggle;
use Lapis\Data\Table;

return new Table(
    label: 'Products',
    columns: [
        'name' => new Text('Name', required: true),
        'slug' => new Slug(from: 'name'),
        'price' => new Integer('Price', index: true),
        'category' => new Select('Category', ['yoga' => 'Yoga', 'massage' => 'Massage']),
        'image' => new Image('Image'),
        'description' => new RichText('Description'),
        'available' => new Toggle('Available', default: true, index: true),
        'contact' => new Email('Contact e-mail'),
    ],
    title: 'name',
    sortable: true,
);
