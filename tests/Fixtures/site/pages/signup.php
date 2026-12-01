<?php

declare(strict_types=1);

use Lapis\Forms\Fields\Email;
use Lapis\Forms\Fields\Number;
use Lapis\Forms\Fields\Text;
use Lapis\Routing\Get;
use Lapis\Routing\Post;
use Tempest\Http\Request;
use Tempest\Http\Responses\Redirect;

use function Lapis\validate;

$load = #[Get] fn () => ['places' => 3];

// Invalid input: the page is rendered again (422) with $errors and $old.
$send = #[Post] function (Request $request) {
    $values = validate($request, [
        'name' => new Text('Name', required: true, max: 80),
        'email' => new Email('E-mail', required: true),
        'people' => new Number('People'),
    ]);

    return new Redirect('/signup?ok=' . rawurlencode($values['name']));
};
?>
<x-layout>
    <h1>Sign up ({{ $places }} places)</h1>
    <?php if (isset($errors)): ?><p class="error">{{ $error }}</p><?php endif; ?>
    <form method="post">
        <input name="name" value="{{ $old['name'] ?? '' }}">
        <?php if (isset($errors['name'])): ?><span class="field-error name">{{ $errors['name'] }}</span><?php endif; ?>
        <input name="email" value="{{ $old['email'] ?? '' }}">
        <?php if (isset($errors['email'])): ?><span class="field-error email">{{ $errors['email'] }}</span><?php endif; ?>
        <button>Send</button>
    </form>
</x-layout>
