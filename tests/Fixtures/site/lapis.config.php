<?php

declare(strict_types=1);


use Lapis\LapisConfig;
use Lapis\Settings\Fields\Email;
use Lapis\Settings\Fields\Menu;
use Lapis\Settings\Fields\Text;
use Lapis\Settings\Fields\Toggle;
use Lapis\Media\ImageSize;

return new LapisConfig(
    settings: [
        'site_name' => new Text('Site name', default: 'Test site'),
        'menu' => new Menu('Main menu', default: [['label' => 'Home', 'url' => '/']]),
        'newsletter' => new Toggle('Newsletter'),
        'phone' => new Text('Phone number', default: '+36 1 000 0000', group: 'Contact details'),
        'contact_email' => new Email('Notification e-mail', default: 'owner@example.com', group: 'Contact details'),
    ],
    pageTypes: ['page' => 'Page', 'post' => 'Post', 'landing' => 'Landing'],
    pageCache: true,
    imageSizes: ['card' => new ImageSize(300, 200, fit: 'cover', quality: 70)],
);
