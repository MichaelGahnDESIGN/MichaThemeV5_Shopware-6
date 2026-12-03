// Theme Seiten haben denselben Kopf wie die Baukasten Seiten: Logo-Kachel vorne
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const lies = (p) => readFileSync(new URL('../' + p, import.meta.url), 'utf8');
const kachel = /<svg class="mgd-tools-mark mgd-ui-mark"[^>]*>.*?<\/svg>/;

test('mt-sw-head zeigt die gleiche Logo-Kachel wie der Baukasten', () => {
  const kit = lies('src/Kit/Platform/Shopware/administration/mgd-kit.js').split('\n').find((z) => z.includes('<header class="mgd-tools-head'));
  const eigen = lies('src/Resources/app/administration/src/module/michatheme-v5/component/mt-sw-head.js');
  assert.equal(eigen.match(kachel)?.[0], kit.match(kachel)[0]);
  assert.ok(eigen.indexOf('mgd-ui-mark') < eigen.indexOf('mgd-ui-head__text'), 'Kachel steht vor dem Titel');
  // und im gebauten Bundle
  assert.ok(lies('src/Resources/public/administration/js/micha-theme-v5.js').split('mgd-tools-mark mgd-ui-mark').length >= 3);
});
