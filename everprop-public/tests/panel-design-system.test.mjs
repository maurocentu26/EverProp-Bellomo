import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const read = (relativePath) => fs.readFileSync(new URL(relativePath, import.meta.url), 'utf8');

function hexLuminance(hex) {
  const rgb = hex.replace('#', '').match(/[a-f0-9]{2}/gi).map((v) => {
    const c = parseInt(v, 16) / 255;
    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  return rgb[0] * 0.2126 + rgb[1] * 0.7152 + rgb[2] * 0.0722;
}

function contrastRatio(hexA, hexB) {
  const [hi, lo] = [hexLuminance(hexA), hexLuminance(hexB)].sort((a, b) => b - a);
  return (hi + 0.05) / (lo + 0.05);
}

function extractTokens(cssBlock) {
  const map = {};
  for (const match of cssBlock.matchAll(/(--panel-[a-z0-9-]+):\s*(#[0-9a-fA-F]{6})\s*;/g)) {
    map[match[1]] = match[2];
  }
  return map;
}

test('EVP-257: panel-tokens.css defines Light, Dark, Chica and Grande semantic tokens meeting WCAG 2.2 AA contrast', () => {
  const tokensCss = read('../src/app/panel-tokens.css');
  const layoutTsx = read('../src/app/layout.tsx');

  assert.match(layoutTsx, /import "\.\/panel-tokens\.css";/);

  const lightSection = tokensCss.slice(0, tokensCss.indexOf('.dark .admin-workspace'));
  const darkSection = tokensCss.slice(tokensCss.indexOf('.dark .admin-workspace'), tokensCss.indexOf('html[data-panel-text-size="grande"]'));

  const light = extractTokens(lightSection);
  const dark = extractTokens(darkSection);

  for (const [themeName, t] of [['light', light], ['dark', dark]]) {
    for (const surface of ['--panel-surface-canvas', '--panel-surface-card', '--panel-surface-subtle']) {
      for (const ink of ['--panel-ink-primary', '--panel-ink-secondary', '--panel-ink-muted', '--panel-ink-link']) {
        const ratio = contrastRatio(t[ink], t[surface]);
        assert.ok(ratio >= 4.5, `${themeName} ${ink} (${t[ink]}) on ${surface} (${t[surface]}) contrast ${ratio.toFixed(2)} < 4.5`);
      }
    }
    for (const role of ['neutral', 'info', 'success', 'warning', 'danger', 'accent']) {
      const ratio = contrastRatio(t[`--panel-${role}-ink`], t[`--panel-${role}-bg`]);
      assert.ok(ratio >= 4.5, `${themeName} semantic ${role} contrast ${ratio.toFixed(2)} < 4.5`);
    }
    const borderRatio = contrastRatio(t['--panel-border-strong'], t['--panel-surface-card']);
    assert.ok(borderRatio >= 3.0, `${themeName} --panel-border-strong contrast ${borderRatio.toFixed(2)} < 3.0 (WCAG 1.4.11)`);
  }

  // Normalized typography tokens in Chica and Grande
  assert.match(tokensCss, /--panel-body:\s*15px;/);
  assert.match(tokensCss, /--panel-body:\s*17\.5px;/);
  assert.match(tokensCss, /--panel-tag-text:\s*12px;/);
  assert.match(tokensCss, /--panel-tag-text:\s*13\.5px;/);
  assert.match(tokensCss, /--panel-kpi-count:\s*clamp\([^)]*cqi[^)]*\);/);
  assert.match(tokensCss, /--panel-kpi-amount:\s*clamp\([^)]*cqi[^)]*\);/);
});

test('EVP-257: stylesheets enforce Container Queries, uniform KPI heights, select rules and WCAG 2.2 controls', () => {
  const designCss = read('../src/app/admin-design.css');
  const catalogCss = read('../src/app/admin-catalog.css');
  const textSizeCss = read('../src/app/panel-text-size.css');
  const convCss = read('../src/app/conversation-typography.css');

  // Container queries on KPIs and lead rows
  assert.match(designCss, /container:\s*kpi-grid\s*\/\s*inline-size;/);
  assert.match(designCss, /container:\s*kpi-card\s*\/\s*inline-size;/);
  assert.match(designCss, /@container kpi-card \(max-width: 140px\)/);
  assert.match(designCss, /@container lead-row \(max-width: 540px\)/);
  assert.match(designCss, /\.admin-workspace \.mi-day\.day-board \.day-traffic-card > :is\(svg, span\) \{\s*display:\s*none;/);
  assert.match(designCss, /\.admin-workspace \.mi-day\.day-board \.day-heading-actions label \{\s*flex-wrap:\s*nowrap;/);
  assert.match(designCss, /\.admin-workspace \[data-state="collapsed"\] nav\[aria-label="Navegación administrativa"\] a \{\s*width:\s*100%;\s*min-width:\s*0;/);
  assert.match(designCss, /\.day-mobile-all-filter/);
  assert.match(read('../src/components/admin/advisor/AdvisorCockpit.tsx'), /day-mobile-all-filter/);
  assert.doesNotMatch(read('../src/components/sidebar/Sidebar.tsx'), /SidebarRail/);
  assert.match(read('../src/components/admin/LeadTable.tsx'), /lead-mobile-card[\s\S]*lead-more-trigger[\s\S]*lead-mobile-interest[\s\S]*lead-mobile-stage[\s\S]*lead-mobile-actions/);
  // EVP-257: la card mobile de Mis Leads sigue a Mi Día: etapa de solo lectura, sin precio y Llamar como acción principal.
  const mobileCard = read('../src/components/admin/LeadTable.tsx').match(/lead-mobile-card[\s\S]*?Vista Desktop/)[0];
  assert.doesNotMatch(mobileCard, /<select|Precio a consultar|toLocaleString/);
  assert.match(mobileCard, /href=\{callHref\} className="lead-mobile-btn-primary"[\s\S]*Llamar/);
  const leadsPage = read('../src/app/admin/leads/page.tsx');
  assert.match(leadsPage, /<SheetContent side="bottom"[\s\S]*\{filterLine\}/);
  assert.match(leadsPage, /className="leads-filter-inline">\{filterLine\}/);
  assert.match(read('../src/components/admin/advisor/AdvisorCockpit.tsx'), /day-mobile-more[\s\S]*day-property-box/);
  assert.match(designCss, /\.lead-mobile-card[\s\S]*\.day-property-box/);

  // Controls: icon buttons, table actions, modal close, checkboxes/radios, pagination, selects
  assert.match(designCss, /min-width:\s*var\(--panel-icon-btn-size\)/);
  assert.match(designCss, /min-height:\s*var\(--panel-table-action-h\)/);
  assert.match(designCss, /\[data-slot="dialog-close"\],\s*\[data-slot="sheet-close"\]/);
  assert.match(designCss, /width:\s*var\(--panel-check-size\)/);
  assert.match(designCss, /min-width:\s*max-content;/);
  assert.match(designCss, /padding-inline:\s*12px 34px;/);
  assert.match(designCss, /\[aria-invalid="true"\]/);
  assert.match(designCss, /scroll-margin-block:\s*84px 96px;/);

  // Catalog & conversations consume tokens cleanly
  assert.match(catalogCss, /\.collections-summary article strong \{[^}]*font-size:\s*var\(--panel-kpi-amount\);/);
  assert.match(textSizeCss, /html\[data-panel-text-size="grande"\] \{ font-size: 115%; \}/);
  assert.match(convCss, /--conversation-text:\s*var\(--panel-body\);/);
});

test('EVP-257: Dialog, Sheet, Popover and DropdownMenu primitives keep 44px close targets and viewport collision guards', () => {
  const dialog = read('../src/components/ui/dialog.tsx');
  const sheet = read('../src/components/ui/sheet.tsx');
  const popover = read('../src/components/ui/popover.tsx');
  const dropdown = read('../src/components/ui/dropdown-menu.tsx');

  assert.match(dialog, /size-11/);
  assert.match(dialog, /pr-12/);
  assert.match(sheet, /size-11/);
  assert.match(sheet, /pr-14/);
  assert.match(popover, /collisionPadding=\{12\}/);
  assert.match(popover, /--available-height/);
  assert.match(dropdown, /collisionPadding=\{12\}/);
  assert.match(dropdown, /--available-height/);
});
