<!doctype html>
<html :lang="$cms->locale()">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-seo />
    <x-importmap />
</head>
<body>
    <header>
        <a href="/">{{ $site->site_name }}</a>
        <nav class="menu"><a :foreach="$cms->menu() as $item" :href="$item['url']" :aria-current="$item['active'] ? 'page' : null">{{ $item['label'] }}</a></nav>
    </header>
    <main><x-slot /></main>
    <footer>
        <x-block name="footer_note" global>Default footer</x-block>
        <span class="phone">{{ $site->phone }}</span>
    </footer>
</body>
</html>
