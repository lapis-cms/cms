<?php

declare(strict_types=1);

use Lapis\Data\Columns\Text;
use Lapis\Data\Columns\Toggle;
use Lapis\Routing\Post;
use Tempest\Http\Request;

use function Lapis\validate;

// POST /api/signup: JSON in, JSON out; invalid input → 422 with errors by field.
return #[Post] fn (Request $request) => ['ok' => true, 'values' => validate($request, [
    'name' => new Text('Name', required: true),
    'newsletter' => new Toggle('Newsletter'),
])];
