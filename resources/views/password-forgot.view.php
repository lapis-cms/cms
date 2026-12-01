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
    <title>{{ translate('lapis.auth.forgotten_password') }} – Lapis</title>
    <style>{!! $__css !!}</style>
</head>
<body>
<main class="side">
    <div class="mark"><span class="stone" aria-hidden="true"></span>Lapis</div>
    <h1>{{ translate('lapis.auth.forgotten_password') }}</h1>
    <p class="sub">{{ translate('lapis.auth.enter_e_mail_address_send') }}</p>
    <form method="post" :action="$prefix . '/password/forgot'">
        <div class="error" role="alert" :if="$error">{{ $error }}</div>
        <div class="notice" role="status" :if="$notice">{{ $notice }}</div>
        <label>{{ translate('lapis.common.e_mail_address') }}
            <input type="email" name="email" :value="$email" autocomplete="username" required autofocus>
        </label>
        <div class="row">
            <button class="btn" type="submit">{{ translate('lapis.auth.send_link') }}</button>
            <a class="quiet" :href="$prefix . '/login'">{{ translate('lapis.auth.back_sign_in') }}</a>
        </div>
    </form>
</main>
</body>
</html>
