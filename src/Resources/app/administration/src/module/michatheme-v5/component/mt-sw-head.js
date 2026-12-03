// Dunkler Kopf mit Hell/Dunkel Umschalter, mgd-mode.js kommt aus dem Baukasten (steckt im selben Bundle)
(function () {
    'use strict';

    if (typeof Shopware === 'undefined') {
        return;
    }

    Shopware.Component.register('mt-sw-head', {
        template: `
<header class="mgd-ui-head">
    <!-- Logo-Kachel wie im Baukasten -->
    <svg class="mgd-tools-mark mgd-ui-mark" width="44" height="44" viewBox="0 0 32 32" aria-hidden="true" focusable="false"><rect width="32" height="32" rx="7" fill="#ce1517"/><path d="M7 23V9h3l6 7.5L22 9h3v14h-3v-9l-6 7.4L10 14v9z" fill="#ffffff"/></svg>
    <div class="mgd-ui-head__text"><h1>{{ title }}</h1><p>{{ sub }}</p></div>
    <div class="mgd-ui-head__actions">
        <div class="mgd-ui-mode" role="group" :aria-label="$tc('michatheme-v5.head.mode')">
            <button type="button" data-mgd-mode="auto" aria-pressed="true">{{ $tc('michatheme-v5.head.auto') }}</button>
            <button type="button" data-mgd-mode="light" aria-pressed="false">{{ $tc('michatheme-v5.head.light') }}</button>
            <button type="button" data-mgd-mode="dark" aria-pressed="false">{{ $tc('michatheme-v5.head.dark') }}</button>
        </div>
    </div>
</header>`,

        props: { title: { type: String, required: true }, sub: { type: String, default: '' } },

        mounted: function () {
            // gemerkte Wahl anwenden sobald die Seite wirklich im DOM ist
            this.$nextTick(function () { if (window.mgdMode) { window.mgdMode.apply(); } });
        }
    });

    // Karte wie mgd-ui-card, ersetzt sw-card (die kann kein dunkel)
    Shopware.Component.register('mt-sw-card', {
        template: '<section class="mgd-ui-card mt-sw-card"><h2>{{ title }}</h2><slot></slot></section>',
        props: { title: { type: String, default: '' } }
    });
})();
