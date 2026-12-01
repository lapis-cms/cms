<?php

declare(strict_types=1);

use Lapis\Routing\Get;

$load = #[Get] function ($cms) {
    $count = max(0, (int) $cms->query('count', 5));
    $perPage = max(1, (int) $cms->query('per', 2));
    $maxLinks = max(1, (int) $cms->query('max', 7));
    $param = is_string($cms->query('param')) && '' !== $cms->query('param') ? $cms->query('param') : 'page';
    $preserve = '0' !== (string) $cms->query('preserve', '1');
    $all = [];

    for ($i = 1; $i <= $count; $i++) {
        $all[] = "Item {$i}";
    }

    return [
        'items' => $cms->paginate($all, perPage: $perPage, param: $param, maxLinks: $maxLinks),
        'param' => $param,
        'preserve' => $preserve,
    ];
};
?>
<ul>
    <li :foreach="$items->data as $item">{{ $item }}</li>
</ul>
<x-pagination :pages="$items" :param="$param" :preserve="$preserve" class="custom-pager" hx-boost="true" />
