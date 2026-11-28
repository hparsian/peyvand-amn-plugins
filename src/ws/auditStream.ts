import type { IncomingMessage, Server as HttpServer } from 'node:http';
import { WebSocketServer, WebSocket } from 'ws';
import {
  AUDIT_PLUGINS,
  AuditEntry,
  auditBus,
  buildAuditStats,
  filterAuditEntries,
} from '../audit.js';
import { todayIso } from '../jalali.js';
import { store } from '../store.js';

interface AliveWebSocket extends WebSocket {
  isAlive?: boolean;
}

function isAllowedWsOrigin(req: IncomingMessage): boolean {
  const originHeader = req.headers.origin;
  if (!originHeader) {
    return true;
  }
  const forwardedHost = req.headers['x-forwarded-host'];
  const rawHost = Array.isArray(forwardedHost)
    ? forwardedHost[0]
    : typeof forwardedHost === 'string' && forwardedHost.trim()
      ? forwardedHost.split(',')[0].trim()
      : req.headers.host || '';
  if (!rawHost) {
    return false;
  }
  try {
    const originUrl = new URL(originHeader);
    return originUrl.host === rawHost;
  } catch {
    return false;
  }
}

function safeSend(ws: WebSocket, payload: unknown): void {
  if (ws.readyState === WebSocket.OPEN) {
    ws.send(JSON.stringify(payload));
  }
}

export function attachAuditWebSocketServer(server: HttpServer): WebSocketServer {
  const wss = new WebSocketServer({
    server,
    path: '/ws/audit',
    maxPayload: 4096,
    verifyClient: (info, done) => {
      if (!isAllowedWsOrigin(info.req)) {
        done(false, 403, 'Forbidden origin');
        return;
      }
      done(true);
    },
  });

  const broadcast = (payload: unknown): void => {
    const serialized = JSON.stringify(payload);
    for (const client of wss.clients) {
      if (client.readyState === WebSocket.OPEN) {
        client.send(serialized);
      }
    }
  };

  const broadcastPresence = (): void => {
    broadcast({
      type: 'audit:presence',
      activeObservers: wss.clients.size,
    });
  };

  const onAuditRecorded = (entry: AuditEntry): void => {
    const stats = buildAuditStats(store.auditLog, todayIso());
    broadcast({
      type: 'audit:entry',
      entry,
      stats,
      activeObservers: wss.clients.size,
    });
  };

  auditBus.on('audit:recorded', onAuditRecorded);

  wss.on('connection', (ws: AliveWebSocket, req: IncomingMessage) => {
    ws.isAlive = true;

    let sinceId = 0;
    try {
      const parsed = new URL(req.url || '/ws/audit', 'http://localhost');
      const rawSince = Number(parsed.searchParams.get('since_id') || 0);
      if (Number.isFinite(rawSince) && rawSince > 0) {
        sinceId = Math.trunc(rawSince);
      }
    } catch {
      sinceId = 0;
    }

    const stats = buildAuditStats(store.auditLog, todayIso());
    const entries =
      sinceId > 0
        ? filterAuditEntries(store.auditLog, { sinceId, limit: 200 })
        : store.auditLog.slice(0, 100);

    safeSend(ws, {
      type: 'audit:init',
      entries,
      stats,
      plugins: AUDIT_PLUGINS,
      activeObservers: wss.clients.size,
      isCatchup: sinceId > 0,
    });

    broadcastPresence();

    ws.on('pong', () => {
      ws.isAlive = true;
    });

    ws.on('message', (raw) => {
      try {
        const msg = JSON.parse(String(raw)) as { type?: unknown; sinceId?: unknown };
        if (!msg || typeof msg.type !== 'string') return;
        if (msg.type === 'ping') {
          safeSend(ws, { type: 'pong', ts: Date.now() });
          return;
        }
        if (msg.type === 'sync') {
          const requestedSince = Number(msg.sinceId || 0);
          const safeSince =
            Number.isFinite(requestedSince) && requestedSince > 0
              ? Math.trunc(requestedSince)
              : 0;
          const missed = filterAuditEntries(store.auditLog, {
            sinceId: safeSince,
            limit: 200,
          });
          safeSend(ws, {
            type: 'audit:sync',
            entries: missed,
            stats: buildAuditStats(store.auditLog, todayIso()),
            activeObservers: wss.clients.size,
          });
        }
      } catch {
        // Ignore malformed client frames cleanly
      }
    });

    ws.on('close', () => {
      broadcastPresence();
    });
  });

  const heartbeat = setInterval(() => {
    for (const client of wss.clients) {
      const sock = client as AliveWebSocket;
      if (sock.isAlive === false) {
        sock.terminate();
        continue;
      }
      sock.isAlive = false;
      if (sock.readyState === WebSocket.OPEN) {
        sock.ping();
      }
    }
  }, 30_000);

  wss.on('close', () => {
    clearInterval(heartbeat);
    auditBus.off('audit:recorded', onAuditRecorded);
  });

  return wss;
}
