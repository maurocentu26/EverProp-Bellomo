import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { test } from 'node:test';

const css = readFileSync(new URL('../src/components/public/chat-widget.css', import.meta.url), 'utf8');
const tokens = (block) => Object.fromEntries([...block.matchAll(/(--chat-[\w-]+):\s*(#[0-9a-f]{3,6});/gi)].map(([, name, value]) => [name, value]));
const light = tokens(css.match(/^\.bellomo-chat \{([^}]+)\}/m)[1]);
const dark = { ...light, ...tokens(css.match(/^:where\(\.dark\) \.bellomo-chat \{([^}]+)\}/m)[1]) };

function luminance(hex) {
  const value = hex.slice(1);
  const expanded = value.length === 3 ? [...value].map((c) => c + c).join('') : value;
  const channels = expanded.match(/../g).map((c) => Number.parseInt(c, 16) / 255).map((c) =>
    c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
  return channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
}

for (const [theme, palette] of [['claro', light], ['oscuro', dark]]) {
  test(`los colores de texto y controles del widget conservan contraste AA en modo ${theme}`, () => {
    const pairs = [
      ['text', 'surface', 4.5], ['text', 'surface-raised', 4.5],
      ['muted', 'surface', 4.5], ['muted', 'surface-raised', 4.5],
      ['accent', 'surface-raised', 4.5], ['on-accent', 'accent', 4.5], ['on-accent', 'accent-hover', 4.5],
      ['warning-text', 'warning-bg', 4.5], ['error-text', 'error-bg', 4.5],
      ['border', 'surface', 3], ['border', 'surface-raised', 3],
      ['focus', 'surface', 3], ['focus', 'surface-raised', 3],
    ];
    for (const [fg, bg, minimum] of pairs) {
      const foreground = luminance(palette[`--chat-${fg}`]);
      const background = luminance(palette[`--chat-${bg}`]);
      const ratio = (Math.max(foreground, background) + 0.05) / (Math.min(foreground, background) + 0.05);
      assert.ok(ratio >= minimum, `${fg} / ${bg}: ${ratio.toFixed(2)} < ${minimum}`);
    }
    for (const color of ['navy', 'blue']) {
      assert.ok(1.05 / (luminance(palette[`--chat-${color}`]) + 0.05) >= 4.5);
    }
  });
}
