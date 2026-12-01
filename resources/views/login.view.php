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
    <title>{{ translate('lapis.auth.sign_in') }} – Lapis</title>
    <style>{!! $__css !!}</style>
</head>
<body>
<main class="side">
    <div class="mark"><span class="stone" aria-hidden="true"></span>Lapis</div>
    <h1>{{ translate('lapis.auth.sign_in') }}</h1>
    <p class="sub">{{ translate('lapis.auth.afterwards_take_back_site_in') }}</p>
    <form method="post" :action="$prefix . '/login'">
        <div class="error" role="alert" :if="$error">{{ $error }}</div>
        <div class="notice" role="status" :if="$notice ?? null">{{ $notice }}</div>
        <input type="hidden" name="redirect" :value="$redirect">
        <label>{{ translate('lapis.common.e_mail_address') }}
            <input type="email" name="email" :value="$email" autocomplete="username" required autofocus>
        </label>
        <label>{{ translate('lapis.common.password') }}
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <a class="quiet" :if="$canReset ?? false" :href="$prefix . '/password/forgot'">{{ translate('lapis.auth.forgot_password') }}</a>
        <div class="row">
            <button class="btn" type="submit">{{ translate('lapis.auth.sign_in') }}</button>
            <a class="quiet" :href="$redirect">{{ translate('lapis.auth.back_site') }}</a>
        </div>
    </form>
</main>
</body>
</html>
