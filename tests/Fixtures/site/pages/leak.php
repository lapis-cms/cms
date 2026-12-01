<?php

declare(strict_types=1);

// Variables with the names of component attributes must not leak into components.
$title = 'LEAKED TITLE';
$description = 'LEAKED DESCRIPTION';
$type = 'richtext';
$global = true;
$size = '10x10';
?>
<x-layout>
    <x-block name="title" tag="h1">Own title</x-block>
</x-layout>
