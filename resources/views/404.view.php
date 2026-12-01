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
    <title>{{ translate('lapis.view.page_not_found') }}</title>
    <style>{!! $__css !!}</style>
</head>
<body>
<main class="side">
    <h1>{{ translate('lapis.view.page_not_exist') }}</h1>
    <p class="sub">{{ translate('lapis.view.may_have_moved_typo_in') }}</p>
    <a class="btn" href="/">{{ translate('lapis.view.go_home_page') }}</a>
</main>
</body>
</html>
