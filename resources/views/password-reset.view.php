<?php
use function Tempest\Intl\translate;
use function Tempest\Support\Filesystem\read_file;
$__css = read_file(\Tempest\Container\get(\Lapis\Paths::class)->package('resources/views/_theme.css'));
$__lang = \Tempest\Container\get(\Lapis\LapisConfig::class)->locale;
?>
<!DOCTYPE html>
<html :lang="$__lang">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ translate('lapis.auth.new_password') }} – Lapis</title>
    <style>{!! $__css !!}</style>
</head>
<body>
<main class="side">
    <div class="mark"><span class="stone" aria-hidden="true"></span>Lapis</div>
    <h1>{{ translate('lapis.auth.new_password') }}</h1>
    <p class="sub">{{ translate('lapis.auth.at_least_8_characters_after') }}</p>
    <form method="post" :action="$prefix . '/password/reset'">
        <div class="error" role="alert" :if="$error">{{ $error }}</div>
        <input type="hidden" name="token" :value="$token">
        <label>{{ translate('lapis.auth.new_password') }}
            <input type="password" name="password" autocomplete="new-password" minlength="8" required autofocus>
        </label>
        <label>{{ translate('lapis.auth.new_password_again') }}
            <input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required>
        </label>
        <div class="row">
            <button class="btn" type="submit">{{ translate('lapis.auth.save_password') }}</button>
            <a class="quiet" :href="$prefix . '/login'">{{ translate('lapis.auth.back_sign_in') }}</a>
        </div>
    </form>
</main>
</body>
</html>
