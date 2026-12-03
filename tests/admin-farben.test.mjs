// Farbregel: Modulfarben im Admin nur Rot oder Grau
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';

const wurzel = new URL('../src/Resources/app/administration/src/module/', import.meta.url);

function dateien(ordner) {
  return readdirSync(ordner, { withFileTypes: true }).flatMap((e) => {
    const url = new URL(e.name + (e.isDirectory() ? '/' : ''), ordner);
    return e.isDirectory() ? dateien(url) : e.name.endsWith('.js') ? [url] : [];
  });
}

const rotOderGrau = (hex) => {
  const [r, g, b] = [0, 2, 4].map((i) => parseInt(hex.slice(i, i + 2), 16));
  if (Math.max(r, g, b) - Math.min(r, g, b) < 14) { return true; }
  return r > g && r > b && Math.abs(g - b) < 30;
};

test('Admin-Module nutzen keine bunten Modulfarben', () => {
  const funde = [];
  for (const datei of dateien(wurzel)) {
    for (const [, hex] of readFileSync(datei, 'utf8').matchAll(/\bcolor: *'#([0-9a-fA-F]{6})'/g)) {
      if (!rotOderGrau(hex)) { funde.push(datei.pathname.split('/module/')[1] + ' #' + hex); }
    }
  }
  assert.deepEqual(funde, []);
});
