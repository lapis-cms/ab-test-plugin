<?php
/**
 * The home page (/). Every <x-block> is editable once you sign in
 * (/_lapis/login); the text here is only the default.
 */
?>
<x-layout>
    <section class="hero">
        <x-block name="title" tag="h1">Welcome</x-block>
        <x-block name="lead" tag="p" class="lead">This site runs on Lapis. Sign in to edit any text on the page.</x-block>
    </section>

    <x-block name="body" type="richtext" class="prose">
        <p>Start here: edit this text, then add pages in the toolbar (Pages → New page).</p>
        <p>Templates live in <code>pages/</code>, shared parts in <code>components/</code>, styles and scripts in <code>assets/</code>.</p>
    </x-block>
</x-layout>
