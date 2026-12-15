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
            <!-- nur Icons wie im Baukasten 1.28+, Name als Hinweis und aria-label -->
            <button type="button" data-mgd-mode="auto" aria-pressed="true" :aria-label="$tc('michatheme-v5.head.auto')" :title="$tc('michatheme-v5.head.autoTitle')"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 3v18"/><path d="M12 3a9 9 0 0 1 0 18z" fill="currentColor" stroke="none"/></svg></button>
            <button type="button" data-mgd-mode="light" aria-pressed="false" :aria-label="$tc('michatheme-v5.head.light')" :title="$tc('michatheme-v5.head.light')"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/></svg></button>
            <button type="button" data-mgd-mode="dark" aria-pressed="false" :aria-label="$tc('michatheme-v5.head.dark')" :title="$tc('michatheme-v5.head.dark')"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg></button>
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
