import { pathToFileURL } from 'node:url';

// EVP-191: main ya no excluye el módulo de IA y conversaciones (revierte debb84f, autorizado por producto el
// 2026-12-14). La política queda solo en los nombres de rama: develop recibe tickets (y main tras cada release);
// main recibe solo release/* o hotfix/*. En producción el módulo llega apagado por variables (go-live.md, Fase 1).
export function checkBranch(base, head) {
  if (base === 'develop' && (head === 'main' || /^ticket\/EVP-(L[0-9]+|[0-9]+(\.[0-9]+)?)-[a-z0-9][a-z0-9-]*$/.test(head))) return;
  if (base === 'main' && /^(release|hotfix)\/[a-z0-9][a-z0-9._/-]*$/.test(head)) return;
  throw new Error(base === 'main'
    ? 'main solo admite release/* o hotfix/*; develop no puede integrarse directamente.'
    : 'develop requiere ticket/EVP-XX-descripcion (o EVP-LXX); única excepción: main.');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    checkBranch(process.env.BASE, process.env.HEAD);
    console.log(`OK: ${process.env.HEAD} → ${process.env.BASE}`);
  } catch (error) {
    console.error(error.message);
    process.exitCode = 1;
  }
}
