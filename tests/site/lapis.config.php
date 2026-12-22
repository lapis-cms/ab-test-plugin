<?php

declare(strict_types=1);

use Lapis\LapisConfig;
use Lapis\Settings\Fields\Image;
use Lapis\Settings\Fields\Menu;
use Lapis\Settings\Fields\Text;
use Lapis\Settings\Fields\Textarea;

return new LapisConfig(
    // The language of the site and the editor (Lapis ships `en` and `hu`).
    locale: 'en',

    // Global settings, edited in the toolbar (Settings). In templates: {{ $site->site_name }}
    settings: [
        'site_name' => new Text('Site name', default: 'My site', help: 'Browser tab, search engines, footer.'),
        'site_description' => new Textarea('Default description', default: 'A new site built with Lapis.', help: 'For search engines and sharing, when a page has none of its own.'),
        'og_image' => new Image('Sharing image'),
        // The fallback menu: $cms->menu() gives this until pages are marked "Show in the menu".
        'menu' => new Menu('Main menu', default: [
            ['label' => 'Home', 'url' => '/'],
        ]),
    ],

    // Page types for new pages (toolbar → Pages → New page); also from pages/[slug].{type}.php.
    pageTypes: [
        'page' => 'Page',
    ],
);
