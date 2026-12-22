<?php
/**
 * The frame of every page: <x-layout title="Optional title"> … </x-layout>
 *
 * Everywhere: $page (the current page), $site (global settings), $cms (helpers).
 * Read the component's own attributes from $attributes: Tempest also passes
 * the calling page's variables, so isset($title) would see a page's $title.
 */
$__title = null;
foreach ($attributes ?? [] as $__key => $__value) {
    if ($__key === 'title') {
        $__title = $__value . ' – ' . $site->site_name;
    }
}
?>
<html :lang="$cms->locale()">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-seo :title="$__title" />
    <x-importmap />
</head>
<body>
<header class="wrap top">
    <a class="logo" href="/">{{ $site->site_name }}</a>
    <nav aria-label="Main menu">
        <a :foreach="$cms->menu() as $item" :href="$item['url']" :aria-current="$item['active'] ? 'page' : null">{{ $item['label'] }}</a>
    </nav>
</header>

<main class="wrap">
    <x-slot />
</main>

<footer class="wrap">
    <x-block name="footer" global>© {{ date('Y') }} {{ $site->site_name }}</x-block>
</footer>
</body>
</html>
