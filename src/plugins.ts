import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { AUDIT_PLUGINS } from './audit.js';

export interface EcosystemPlugin {
  key: string;
  label: string;
  version: string;
  /** آیا این افزونه رویداد ممیزی به کنسول می‌فرستد؟ */
  audited: boolean;
  auditLabel: string;
  health: 'ok' | 'warn';
}

let cachedCatalog: EcosystemPlugin[] | null = null;

function locatePluginsDir(): string | null {
  const here = path.dirname(fileURLToPath(import.meta.url));
  const candidates = [
    here,
    path.resolve(here, '..'),
    path.resolve(here, '..', '..'),
    process.cwd(),
  ];
  for (const base of candidates) {
    const dir = path.join(base, 'plugins');
    if (fs.existsSync(dir)) return dir;
  }
  return null;
}

function readHead(file: string, limit = 4096): string {
  try {
    return fs.readFileSync(file, 'utf8').slice(0, limit);
  } catch {
    return '';
  }
}

function headerValue(head: string, field: string): string {
  const match = head.match(new RegExp(`^[\\s*]*${field}\\s*:\\s*(.+)$`, 'm'));
  return match ? match[1].trim() : '';
}

function readStableTag(readme: string): string {
  const match = readme.match(/^Stable tag:\s*([0-9][0-9A-Za-z._-]*)\s*$/m);
  return match ? match[1].trim() : '';
}

function auditMetaFor(key: string): { audited: boolean; auditLabel: string } {
  if (!Object.prototype.hasOwnProperty.call(AUDIT_PLUGINS, key)) {
    return { audited: false, auditLabel: 'ثبت نمی‌شود' };
  }
  const meta = AUDIT_PLUGINS[key as keyof typeof AUDIT_PLUGINS];
  return { audited: true, auditLabel: meta.shortLabel };
}

/**
 * فهرست واقعی افزونه‌های اکوسیستم را از سورس مخزن می‌خواند تا داشبورد
 * نسخه‌های نمونه/کهنه نشان ندهد. نتیجه یک‌بار در حافظه کش می‌شود.
 */
export function loadEcosystemPlugins(): EcosystemPlugin[] {
  if (cachedCatalog) return cachedCatalog;

  const pluginsDir = locatePluginsDir();
  const catalog: EcosystemPlugin[] = [];

  if (pluginsDir) {
    let slugs: string[] = [];
    try {
      slugs = fs
        .readdirSync(pluginsDir, { withFileTypes: true })
        .filter((entry) => entry.isDirectory() && !entry.name.startsWith('.'))
        .map((entry) => entry.name)
        .sort();
    } catch {
      slugs = [];
    }

    for (const slug of slugs) {
      const mainFile = path.join(pluginsDir, slug, `${slug}.php`);
      if (!fs.existsSync(mainFile)) continue;

      const head = readHead(mainFile);
      const version = headerValue(head, 'Version') || readStableTag(readHead(path.join(pluginsDir, slug, 'readme.txt'), 8192));
      const { audited, auditLabel } = auditMetaFor(slug);

      catalog.push({
        key: slug,
        label: headerValue(head, 'Plugin Name') || slug,
        version: version || '—',
        audited,
        auditLabel,
        health: version ? 'ok' : 'warn',
      });
    }
  }

  // اگر سورس افزونه‌ها در دسترس نبود، حداقل افزونه‌های شناخته‌شدهٔ ممیزی را نشان بده.
  if (!catalog.length) {
    for (const meta of Object.values(AUDIT_PLUGINS)) {
      catalog.push({
        key: meta.id,
        label: meta.label,
        version: '—',
        audited: true,
        auditLabel: meta.shortLabel,
        health: 'warn',
      });
    }
  }

  cachedCatalog = catalog;
  return catalog;
}
