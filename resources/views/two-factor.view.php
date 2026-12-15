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
    <title>{{ translate('lapis.auth.two_factor_sign_in') }} – Lapis</title>
    <style>{!! $__css !!}</style>
</head>
<body>
<main class="side">
    <div class="mark"><span class="stone" aria-hidden="true"></span>Lapis</div>
    <h1>{{ translate('lapis.auth.two_factor_sign_in') }}</h1>
    <p class="sub" :if="! $recovery">{{ translate('lapis.auth.two_factor_enter_app_code', email: $email) }}</p>
    <p class="sub" :if="$recovery">{{ translate('lapis.auth.two_factor_enter_recovery_code', email: $email) }}</p>
    <form method="post" :action="$prefix . '/login/2fa'">
        <div class="error" role="alert" :if="$error">{{ $error }}</div>
        <input type="hidden" name="recovery" value="1" :if="$recovery">
        <label :if="! $recovery">{{ translate('lapis.auth.two_factor_code') }}
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="12" placeholder="123 456" required autofocus>
        </label>
        <label :if="$recovery">{{ translate('lapis.auth.two_factor_recovery_code') }}
            <input type="text" name="code" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="16" placeholder="XXXX-XXXX" required autofocus>
        </label>
        <div class="row">
            <button class="btn" type="submit">{{ translate('lapis.auth.sign_in') }}</button>
            <a class="quiet" :if="! $recovery" :href="$prefix . '/login/2fa?recovery=1'">{{ translate('lapis.auth.two_factor_use_recovery') }}</a>
            <a class="quiet" :if="$recovery" :href="$prefix . '/login/2fa'">{{ translate('lapis.auth.two_factor_use_app') }}</a>
        </div>
        <a class="quiet" :href="$prefix . '/login'">{{ translate('lapis.auth.two_factor_different_account') }}</a>
    </form>
</main>
</body>
</html>
