<?php
/** Test page exercising <x-ab> conditional rendering and cache bypass. */
?>
<x-layout>
    <div id="hero-slot">
        <x-ab experiment="hero-cta" variant="a"><span data-variant="a">Variant A CTA</span></x-ab>
        <x-ab experiment="hero-cta" variant="b"><span data-variant="b">Variant B CTA</span></x-ab>
    </div>
</x-layout>
