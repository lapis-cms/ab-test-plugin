<?php
/**
 * Any one-segment path with a page record (/about, /services …).
 * Create one in the toolbar: Pages → New page.
 */
?>
<x-layout>
    <article>
        <h1>{{ $page->title }}</h1>
        <x-block name="lead" tag="p" class="lead" placeholder="An opening sentence…" />
        <x-block name="body" type="richtext" class="prose">
            <p>Click here and start writing.</p>
        </x-block>
    </article>
</x-layout>
