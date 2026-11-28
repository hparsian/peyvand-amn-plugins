import crypto from 'node:crypto';
import { EventEmitter } from 'node:events';
import type { Request } from 'express';

export type AuditPluginId =
  | 'pivand-amn-core'
  | 'peyvand-amn-unified-dashboard'
  | 'pivand-amn-case-file'
  | 'pivand-amn-client-portal'
  | 'pivand-amn-quiz-enterprise'
  | 'pivand-amn-sms-bridge'
  | 'pivand-amn-2fa';

export type AuditActorRole = 'therapist' | 'client' | 'admin' | 'system';
export type AuditStatus = 'ok' | 'denied' | 'error';
export type AuditSeverity = 'info' | 'notice' | 'warning' | 'critical';

export interface AuditPluginMeta {
  id: AuditPluginId;
  label: string;
  shortLabel: string;
  tone: 'primary' | 'accent' | 'info' | 'warn' | 'good';
}

export const AUDIT_PLUGINS: Record<AuditPluginId, AuditPluginMeta> = {
  'pivand-amn-case-file': {
    id: 'pivand-amn-case-file',
    label: 'پرونده‌های بالینی',
    shortLabel: 'پرونده بالینی',
    tone: 'primary',
  },
  'pivand-amn-client-portal': {
    id: 'pivand-amn-client-portal',
    label: 'پنل مراجعان و نوبت‌دهی',
    shortLabel: 'پنل مراجعان',
    tone: 'good',
  },
  'pivand-amn-quiz-enterprise': {
    id: 'pivand-amn-quiz-enterprise',
    label: 'سامانهٔ آزمون‌های روان‌شناختی',
    shortLabel: 'آزمون‌ها',
    tone: 'info',
  },
  'pivand-amn-core': {
    id: 'pivand-amn-core',
    label: 'هستهٔ مشترک پیوند امن',
    shortLabel: 'هسته مشترک',
    tone: 'accent',
  },
  'peyvand-amn-unified-dashboard': {
    id: 'peyvand-amn-unified-dashboard',
    label: 'داشبورد یکپارچه درمانگر',
    shortLabel: 'داشبورد',
    tone: 'primary',
  },
  'pivand-amn-sms-bridge': {
    id: 'pivand-amn-sms-bridge',
    label: 'پل پیامک و OTP',
    shortLabel: 'پل پیامک',
    tone: 'warn',
  },
  'pivand-amn-2fa': {
    id: 'pivand-amn-2fa',
    label: 'احراز هویت دو مرحله‌ای',
    shortLabel: 'امنیت ۲FA',
    tone: 'info',
  },
};

export const AUDIT_ROLE_LABELS: Record<AuditActorRole, string> = {
  therapist: 'درمانگر',
  client: 'مراجع',
  admin: 'مدیر کلینیک',
  system: 'سیستم',
};

export const AUDIT_STATUS_LABELS: Record<AuditStatus, string> = {
  ok: 'موفق',
  denied: 'رد شده',
  error: 'خطا',
};

export interface AuditEntry {
  id: number;
  action: string;
  entity_type: string;
  entity_id: number;
  actor: string;
  actor_role: AuditActorRole;
  plugin: AuditPluginId;
  plugin_label: string;
  status: AuditStatus;
  severity: AuditSeverity;
  detail: string;
  ip: string;
  correlation_id: string;
  integrity_hash: string;
  created_at: string;
}

export interface AuditMetadataInput {
  plugin?: AuditPluginId;
  actor?: string;
  actorRole?: AuditActorRole;
  severity?: AuditSeverity;
  ip?: string;
  correlationId?: string;
  createdAt?: string;
}

export interface AuditStats {
  total: number;
  todayCount: number;
  deniedOrErrorCount: number;
  activePluginsCount: number;
  byPlugin: Record<string, number>;
  byStatus: Record<AuditStatus, number>;
}

export const AUDIT_SEVERITY_LABELS: Record<AuditSeverity, string> = {
  info: 'اطلاع',
  notice: 'توجه',
  warning: 'هشدار',
  critical: 'بحرانی',
};

export interface AuditFilterOptions {
  plugin?: string;
  status?: string;
  actorRole?: string;
  severity?: string;
  q?: string;
  sinceId?: number;
  beforeId?: number;
  limit?: number;
}

export interface AuditChainVerification {
  valid: boolean;
  checked: number;
  brokenId: number | null;
  windowStartId: number | null;
  latestId: number | null;
  latestHash: string;
  verifiedAt: string;
}

class AuditEventBus extends EventEmitter {}
export const auditBus = new AuditEventBus();
auditBus.setMaxListeners(100);

export function resolvePluginForAction(action: string, entityType: string): AuditPluginId {
  const act = String(action || '').toLowerCase();
  const ent = String(entityType || '').toLowerCase();

  if (act.startsWith('case.') || act.startsWith('note.') || ent === 'case' || ent === 'note') {
    return 'pivand-amn-case-file';
  }
  if (act.startsWith('assessment.') || act.startsWith('quiz.') || ent === 'assessment') {
    return 'pivand-amn-quiz-enterprise';
  }
  if (act.startsWith('portal.') || act.startsWith('booking.') || ent === 'booking' || ent === 'portal') {
    return 'pivand-amn-client-portal';
  }
  if (act.startsWith('patient.') || act.startsWith('core.') || ent === 'patient' || ent === 'identity') {
    return 'pivand-amn-core';
  }
  if (act.startsWith('sms.') || ent === 'sms') {
    return 'pivand-amn-sms-bridge';
  }
  if (act.startsWith('2fa.') || act.startsWith('auth.') || ent === 'security') {
    return 'pivand-amn-2fa';
  }
  return 'peyvand-amn-unified-dashboard';
}

export function resolveDefaultSeverity(action: string, status: AuditStatus): AuditSeverity {
  if (status === 'denied' || status === 'error') {
    return 'critical';
  }
  const act = String(action || '').toLowerCase();
  if (act.includes('delete') || act.includes('revoke') || act.includes('export') || act.includes('restore')) {
    return 'warning';
  }
  if (act.includes('create') || act.includes('update') || act.includes('settings') || act.includes('login')) {
    return 'notice';
  }
  return 'info';
}

export function sanitizeAuditText(input: unknown, maxLen = 180): string {
  return String(input ?? '')
    .replace(/[\u0000-\u001F\u007F<>]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, maxLen);
}

export function getClientIp(req: Request): string {
  const fwd = req.headers['x-forwarded-for'];
  const raw = Array.isArray(fwd) ? fwd[0] : typeof fwd === 'string' ? fwd.split(',')[0] : req.ip || '';
  const cleaned = sanitizeAuditText(raw, 48).replace(/^::ffff:/, '');
  return cleaned || 'local';
}

export function computeAuditDigest(
  prevHash: string,
  entry: Pick<AuditEntry, 'id' | 'plugin' | 'action' | 'entity_type' | 'entity_id' | 'actor' | 'status' | 'created_at'>
): string {
  const material = [
    prevHash || 'GENESIS',
    String(entry.id),
    entry.plugin,
    entry.action,
    entry.entity_type,
    String(entry.entity_id),
    entry.actor,
    entry.status,
    entry.created_at,
  ].join('|');
  return crypto.createHash('sha256').update(material).digest('hex').slice(0, 16);
}

export function buildAuditStats(entries: AuditEntry[], todayIsoPrefix: string): AuditStats {
  const byPlugin: Record<string, number> = {};
  for (const key of Object.keys(AUDIT_PLUGINS)) {
    byPlugin[key] = 0;
  }
  const byStatus: Record<AuditStatus, number> = { ok: 0, denied: 0, error: 0 };

  let todayCount = 0;
  let deniedOrErrorCount = 0;

  for (const e of entries) {
    byPlugin[e.plugin] = (byPlugin[e.plugin] || 0) + 1;
    if (e.status === 'ok' || e.status === 'denied' || e.status === 'error') {
      byStatus[e.status]++;
    }
    if (e.status !== 'ok') {
      deniedOrErrorCount++;
    }
    if (e.created_at.startsWith(todayIsoPrefix)) {
      todayCount++;
    }
  }

  const activePluginsCount = Object.values(byPlugin).filter((cnt) => cnt > 0).length;

  return {
    total: entries.length,
    todayCount,
    deniedOrErrorCount,
    activePluginsCount,
    byPlugin,
    byStatus,
  };
}

export function filterAuditEntries(entries: AuditEntry[], opts: AuditFilterOptions = {}): AuditEntry[] {
  const plugin = sanitizeAuditText(opts.plugin || '', 64);
  const status = sanitizeAuditText(opts.status || '', 16);
  const actorRole = sanitizeAuditText(opts.actorRole || '', 16);
  const severity = sanitizeAuditText(opts.severity || '', 16);
  const q = sanitizeAuditText(opts.q || '', 120).toLowerCase();
  const sinceId = Number(opts.sinceId || 0);
  const beforeId = Number(opts.beforeId || 0);
  const limit = Math.max(1, Math.min(500, Number(opts.limit || 200)));

  const filtered = entries.filter((e) => {
    if (sinceId > 0 && e.id <= sinceId) return false;
    if (beforeId > 0 && e.id >= beforeId) return false;
    if (plugin && e.plugin !== plugin) return false;
    if (status && e.status !== status) return false;
    if (actorRole && e.actor_role !== actorRole) return false;
    if (severity && e.severity !== severity) return false;
    if (q) {
      const hay = `${e.action} ${e.entity_type} ${e.entity_id} ${e.actor} ${e.plugin_label} ${e.detail} ${e.correlation_id}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  return filtered.slice(0, limit);
}

/**
 * زنجیرهٔ هش ممیزی را بازبینی می‌کند.
 *
 * هر رکورد هش خود را از هش رکورد قبلی می‌سازد؛ بنابراین تغییر یا حذف یک
 * رکورد، همهٔ هش‌های بعدی را نامعتبر می‌کند. قدیمی‌ترین رکورد نگه‌داری‌شده
 * (پنجرهٔ حافظه) هش قبلی‌اش را از دست داده است، پس بازبینی از دومین رکورد
 * نگه‌داری‌شده آغاز می‌شود.
 */
export function verifyAuditChain(entries: AuditEntry[]): AuditChainVerification {
  const ascending = entries.slice().sort((a, b) => a.id - b.id);
  const verifiedAt = new Date().toISOString().replace('T', ' ').slice(0, 19);

  if (!ascending.length) {
    return {
      valid: true,
      checked: 0,
      brokenId: null,
      windowStartId: null,
      latestId: null,
      latestHash: '',
      verifiedAt,
    };
  }

  let checked = 0;
  let brokenId: number | null = null;
  for (let i = 1; i < ascending.length; i++) {
    const prev = ascending[i - 1];
    const cur = ascending[i];
    checked++;
    if (computeAuditDigest(prev.integrity_hash, cur) !== cur.integrity_hash) {
      brokenId = cur.id;
      break;
    }
  }

  const latest = ascending[ascending.length - 1];
  return {
    valid: brokenId === null,
    checked,
    brokenId,
    windowStartId: ascending[0].id,
    latestId: latest.id,
    latestHash: latest.integrity_hash,
    verifiedAt,
  };
}

export function isValidPluginId(value: string): value is AuditPluginId {
  return Object.prototype.hasOwnProperty.call(AUDIT_PLUGINS, value);
}

export function isValidAuditStatus(value: string): value is AuditStatus {
  return value === 'ok' || value === 'denied' || value === 'error';
}

export function isValidActorRole(value: string): value is AuditActorRole {
  return value === 'therapist' || value === 'client' || value === 'admin' || value === 'system';
}

export function isValidSeverity(value: string): value is AuditSeverity {
  return value === 'info' || value === 'notice' || value === 'warning' || value === 'critical';
}
