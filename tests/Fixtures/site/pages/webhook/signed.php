<?php

declare(strict_types=1);


use Lapis\Routing\CrossSite;
use Lapis\Routing\Post;
use Lapis\Routing\Webhook;
use Tempest\Http\Request;
use Tempest\Http\Responses\Forbidden;

return #[Post, CrossSite] function (Request $request) {
    if (! Webhook::verify($request, 'testkey', header: 'X-Hub-Signature-256', prefix: 'sha256=')) {
        return new Forbidden('Bad signature');
    }

    return ['ok' => true];
};
