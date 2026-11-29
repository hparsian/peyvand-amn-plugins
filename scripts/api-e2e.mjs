import WebSocket from 'ws';

const BASE = process.env.BASE || 'http://127.0.0.1:3100';
const SECRET = process.env.AUDIT_INGEST_SECRET || 'e2e-secret';
let pass = 0;
const failures = [];

function check(name, cond, extra = '') {
  if (cond) {
    pass++;
    console.log(`PASS  ${name}`);
  } else {
    failures.push(`${name}${extra ? ` :: ${extra}` : ''}`);
    console.log(`FAIL  ${name}${extra ? ` :: ${extra}` : ''}`);
  }
}

async function req(path, { method = 'GET', body, headers = {}, redirect = 'manual' } = {}) {
  const opts = { method, redirect, headers: { ...headers } };
  if (body !== undefined) {
    opts.headers['content-type'] = 'application/json';
    opts.body = JSON.stringify(body);
  }
  const res = await fetch(BASE + path, opts);
  const text = await res.text();
  return { status: res.status, headers: res.headers, text, location: res.headers.get('location') || '' };
}

async function form(path, fields, headers = {}) {
  const res = await fetch(BASE + path, {
    method: 'POST',
    redirect: 'manual',
    headers: { 'content-type': 'application/x-www-form-urlencoded', ...headers },
    body: new URLSearchParams(fields).toString(),
  });
  return { status: res.status, location: res.headers.get('location') || '', text: await res.text() };
}

async function auditEntries(query = '') {
  const r = await req(`/dashboard/api/audit?limit=200${query}`);
  const json = JSON.parse(r.text);
  return json.entries || [];
}

async function latestEntity(action) {
  const entries = await auditEntries();
  const hit = entries.find((e) => e.action === action);
  return hit ? hit.entity_id : null;
}

// --- basic / health ---
{
  const r = await req('/health');
  const json = JSON.parse(r.text);
  check('GET /health 200 + ok', r.status === 200 && json.ok === true, r.text.slice(0, 120));
  const root = await req('/');
  check('GET / redirects to overview', root.status === 302 && root.location.includes('/dashboard?module=overview'), root.location);
  const headersRes = await req('/health');
  check('security headers present', headersRes.headers.get('x-content-type-options') === 'nosniff');
}

// --- every dashboard module renders ---
const modules = ['overview', 'patients', 'case_files', 'assessments', 'appointments', 'reports', 'communications', 'followup', 'notifications', 'ecosystem', 'system_health', 'settings', 'audit'];
for (const m of modules) {
  const r = await req(`/dashboard?module=${m}`);
  check(`GET /dashboard?module=${m} renders HTML`, r.status === 200 && /<html/i.test(r.text) && r.text.length > 1000, `status=${r.status} len=${r.text.length}`);
}
{
  const r = await req('/dashboard?module=does_not_exist');
  check('unknown module falls back and renders', r.status === 200 && r.text.length > 1000, `status=${r.status}`);
  const html = await req('/dashboard?module=ecosystem');
  check('ecosystem module lists plugin versions', html.status === 200 && html.text.includes('pivand-amn-core'), 'no plugin list found');
}

// --- cases API ---
let caseId = null;
{
  const r = await form('/dashboard/api/cases', { full_name: 'تست ئی‌پی‌آی', phone: '09120000001', age: '33' });
  const m = r.location.match(/case_id=(\d+)/);
  caseId = m ? Number(m[1]) : null;
  check('POST /api/cases creates case', r.status === 302 && caseId !== null, `loc=${r.location}`);
  const page = await req(`/dashboard?module=case_files&case_id=${caseId}`);
  check('created case visible in module page', page.status === 200 && page.text.includes('تست ئی‌پی‌آی'));

  const upd = await form('/dashboard/api/cases', { case_id: String(caseId), full_name: 'تست ویرایش', phone: '09120000001' });
  check('POST /api/cases updates existing case', upd.status === 302 && upd.location.includes(`case_id=${caseId}`), upd.location);

  const missing = await form('/dashboard/api/cases', { full_name: 'بی‌شماره' });
  check('POST /api/cases rejects missing phone', missing.status === 302 && missing.location.includes('new=1'), missing.location);

  const intakeMissing = await form('/dashboard/api/cases/999999/intake', { overwrite: '1' });
  check('POST /api/cases/:id/intake unknown case handled', intakeMissing.status === 302 && intakeMissing.location.includes('case_files'));
  const intake = await form(`/dashboard/api/cases/${caseId}/intake`, { overwrite: '1' });
  check('POST /api/cases/:id/intake applies', intake.status === 302 && intake.location.includes(`case_id=${caseId}`), intake.location);

  const remind = await form(`/dashboard/api/cases/${caseId}/reminder`, {});
  check('POST /api/cases/:id/reminder', remind.status === 302 && remind.location.includes(`case_id=${caseId}`), remind.location);
}

// --- notes API ---
let noteId = null;
{
  const empty = await req('/dashboard/api/notes/save', { method: 'POST', body: { case_id: caseId, content: '   ' } });
  check('POST /api/notes/save rejects empty content', empty.status === 400 && JSON.parse(empty.text).success === false, `status=${empty.status}`);

  const saved = await req('/dashboard/api/notes/save', { method: 'POST', body: { case_id: caseId, content: 'یادداشت تستی', session_number: 1 } });
  const savedJson = JSON.parse(saved.text);
  noteId = savedJson?.data?.note?.id ?? null;
  check('POST /api/notes/save creates note', saved.status === 200 && savedJson.success === true && noteId !== null, saved.text.slice(0, 160));

  const edited = await req('/dashboard/api/notes/save', { method: 'POST', body: { case_id: caseId, note_id: noteId, content: 'یادداشت ویرایش‌شده', session_number: 2 } });
  check('POST /api/notes/save edits note', edited.status === 200 && JSON.parse(edited.text).success === true);

  const page = await req(`/dashboard?module=case_files&case_id=${caseId}`);
  const histMatch = page.text.match(/data-history-id="(\d+)"/);
  check('note history exposed in case page', Boolean(histMatch), 'no data-history-id');
  if (histMatch) {
    const restored = await req('/dashboard/api/notes/restore', { method: 'POST', body: { case_id: caseId, history_id: Number(histMatch[1]) } });
    check('POST /api/notes/restore restores history', restored.status === 200 && JSON.parse(restored.text).success === true, restored.text.slice(0, 160));
  }

  const del = await req('/dashboard/api/notes/delete', { method: 'POST', body: { case_id: caseId, note_id: noteId } });
  check('POST /api/notes/delete', del.status === 200 && JSON.parse(del.text).success === true);
  const delAgain = await req('/dashboard/api/notes/delete', { method: 'POST', body: { case_id: caseId, note_id: noteId } });
  check('POST /api/notes/delete unknown -> 404', delAgain.status === 404);
  const badRestore = await req('/dashboard/api/notes/restore', { method: 'POST', body: { case_id: caseId, history_id: 999999 } });
  check('POST /api/notes/restore unknown -> 404', badRestore.status === 404);
  const badCase = await req('/dashboard/api/notes/save', { method: 'POST', body: { case_id: 999999, content: 'x' } });
  check('POST /api/notes/save unknown case -> 404', badCase.status === 404);
}

// --- assessments API ---
{
  const inv = await form('/dashboard/api/assessments/invite', { quiz_id: 'phq9', client_name: 'مراجع تست', client_phone: '09120000002', notify: '1' });
  check('POST /api/assessments/invite creates invitation', inv.status === 302 && inv.location.includes('module=assessments'), inv.location);
  const id = await latestEntity('assessment.invite');
  check('invitation id discoverable via audit API', id !== null);

  const bad = await form('/dashboard/api/assessments/invite', { client_name: '', client_phone: '' });
  check('POST /api/assessments/invite rejects missing fields', bad.status === 302 && bad.location.includes('module=assessments'));

  if (id !== null) {
    const notify = await form(`/dashboard/api/assessments/${id}/notify`, {});
    check('POST /api/assessments/:id/notify', notify.status === 302 && notify.location.includes('module=assessments'), notify.location);
    const revoke = await form(`/dashboard/api/assessments/${id}/revoke`, {});
    check('POST /api/assessments/:id/revoke', revoke.status === 302 && revoke.location.includes('module=assessments'), revoke.location);
  }
  const notifyMissing = await form('/dashboard/api/assessments/999999/notify', {});
  check('POST /api/assessments/:id/notify unknown handled', notifyMissing.status === 302);
  const revokeMissing = await form('/dashboard/api/assessments/999999/revoke', {});
  check('POST /api/assessments/:id/revoke unknown handled', revokeMissing.status === 302);
}

// --- bookings API ---
{
  const create = await form('/dashboard/api/bookings', { full_name: 'نوبت تست', mobile: '09120000003', booking_date_jalali: '1405/09/08', booking_time: '16:30', session_type: 'online' });
  check('POST /api/bookings creates booking', create.status === 302 && create.location.includes('module=appointments'), create.location);
  const id = await latestEntity('booking.create');
  check('booking id discoverable via audit API', id !== null);

  const bad = await form('/dashboard/api/bookings', { full_name: '' });
  check('POST /api/bookings rejects missing fields', bad.status === 302 && bad.location.includes('module=appointments'));

  if (id !== null) {
    const status = await form(`/dashboard/api/bookings/${id}/status`, { status: 'تایید شده' });
    check('POST /api/bookings/:id/status valid', status.status === 302 && status.location.includes('module=appointments'));
    const badStatus = await form(`/dashboard/api/bookings/${id}/status`, { status: 'نامعتبر' });
    check('POST /api/bookings/:id/status rejects invalid value', badStatus.status === 302);
    const upd = await form(`/dashboard/api/bookings/${id}/update`, { booking_time: '17:15', session_type: 'couple', therapist_note: 'تست' });
    check('POST /api/bookings/:id/update', upd.status === 302);
    const rem = await form(`/dashboard/api/bookings/${id}/reminder`, {});
    check('POST /api/bookings/:id/reminder', rem.status === 302);
    const del = await form(`/dashboard/api/bookings/${id}/delete`, {});
    check('POST /api/bookings/:id/delete', del.status === 302);
    const delAgain = await form(`/dashboard/api/bookings/${id}/delete`, {});
    check('POST /api/bookings/:id/delete unknown handled', delAgain.status === 302);
  }
  const statusMissing = await form('/dashboard/api/bookings/999999/status', { status: 'تایید شده' });
  check('POST /api/bookings/:id/status unknown handled', statusMissing.status === 302);
  const updMissing = await form('/dashboard/api/bookings/999999/update', {});
  check('POST /api/bookings/:id/update unknown handled', updMissing.status === 302);
  const remMissing = await form('/dashboard/api/bookings/999999/reminder', {});
  check('POST /api/bookings/:id/reminder unknown handled', remMissing.status === 302);
}

// --- notifications / settings / export ---
{
  const n = await req('/dashboard/api/notifications/read', { method: 'POST', body: {} });
  check('POST /api/notifications/read all', n.status === 200 && JSON.parse(n.text).success === true);
  const n2 = await req('/dashboard/api/notifications/read', { method: 'POST', body: { notification_id: 1 } });
  check('POST /api/notifications/read single', n2.status === 200);

  const s = await form('/dashboard/api/settings', { per_page: '25', default_range_days: '60', enable_notes: 'on', enable_notifications: 'on' });
  check('POST /api/settings saves settings', s.status === 302 && s.location.includes('module=settings'), s.location);

  const csv = await req('/dashboard/api/export/cases', { method: 'POST', body: {} });
  check('POST /api/export/cases returns CSV', csv.status === 200 && (csv.headers.get('content-type') || '').includes('text/csv'));
  check('cases CSV is de-identified', csv.text.includes('case_id,status,therapist,notes_count,updated_at') && !csv.text.includes('full_name') && !csv.text.includes('0912'));
}

// --- audit API ---
{
  const read = await req('/dashboard/api/audit');
  const json = JSON.parse(read.text);
  check('GET /api/audit returns entries + stats', read.status === 200 && json.ok === true && Array.isArray(json.entries) && json.entries.length > 0 && json.total > 0 && Boolean(json.stats));
  check('audit read has no clinical identifiers', !read.text.includes('09120000001') && !read.text.includes('تست ئی‌پی‌آی'));

  const filtered = await req('/dashboard/api/audit?plugin=pivand-amn-quiz-enterprise&status=ok&severity=info&actor_role=therapist&limit=5');
  const fjson = JSON.parse(filtered.text);
  check('GET /api/audit filters work', filtered.status === 200 && fjson.entries.length <= 5 && fjson.entries.every((e) => e.plugin === 'pivand-amn-quiz-enterprise' && e.status === 'ok'), JSON.stringify(fjson.entries.slice(0, 1)));

  const verify = await req('/dashboard/api/audit/verify');
  const vjson = JSON.parse(verify.text);
  check('GET /api/audit/verify chain valid', verify.status === 200 && vjson.ok === true && vjson.verification.valid === true && vjson.verification.checked > 0, verify.text.slice(0, 200));

  const denied = await req('/dashboard/api/audit/events', { method: 'POST', body: { plugin: 'pivand-amn-core', action: 'test.event', entity_type: 'case', detail: 'x' } });
  check('POST /api/audit/events without auth -> 401', denied.status === 401 && JSON.parse(denied.text).ok === false, `status=${denied.status}`);

  const wrong = await req('/dashboard/api/audit/events', { method: 'POST', headers: { 'x-audit-secret': 'wrong' }, body: { plugin: 'pivand-amn-core', action: 'test.event', entity_type: 'case', detail: 'x' } });
  check('POST /api/audit/events wrong secret -> 401', wrong.status === 401);

  const good = await req('/dashboard/api/audit/events', { method: 'POST', headers: { 'x-audit-secret': SECRET }, body: { plugin: 'pivand-amn-core', action: 'e2e.event', entity_type: 'case', entity_id: 7, detail: 'رویداد تست اکوسیستم', actor_role: 'system', severity: 'info' } });
  const gjson = JSON.parse(good.text);
  check('POST /api/audit/events authenticated -> 201', good.status === 201 && gjson.ok === true && gjson.entry.action === 'e2e.event' && Boolean(gjson.stats), good.text.slice(0, 200));

  const bearer = await req('/dashboard/api/audit/events', { method: 'POST', headers: { authorization: `Bearer ${SECRET}` }, body: { plugin: 'pivand-amn-core', action: 'e2e.bearer', entity_type: 'note', detail: 'توکن bearer' } });
  check('POST /api/audit/events accepts bearer token', bearer.status === 201 && JSON.parse(bearer.text).ok === true);

  for (const [name, payload] of [
    ['invalid plugin', { plugin: 'unknown-plugin', action: 'x.y', entity_type: 'case', detail: 'd' }],
    ['invalid action', { plugin: 'pivand-amn-core', action: 'x', entity_type: 'case', detail: 'd' }],
    ['invalid entity type', { plugin: 'pivand-amn-core', action: 'a.b', entity_type: 'bad type!', detail: 'd' }],
    ['negative entity id', { plugin: 'pivand-amn-core', action: 'a.b', entity_type: 'case', entity_id: -1, detail: 'd' }],
    ['invalid status', { plugin: 'pivand-amn-core', action: 'a.b', entity_type: 'case', status: 'meh', detail: 'd' }],
    ['invalid actor role', { plugin: 'pivand-amn-core', action: 'a.b', entity_type: 'case', actor_role: 'hacker', detail: 'd' }],
    ['empty detail', { plugin: 'pivand-amn-core', action: 'a.b', entity_type: 'case', detail: '' }],
  ]) {
    const r = await req('/dashboard/api/audit/events', { method: 'POST', headers: { 'x-audit-secret': SECRET }, body: payload });
    check(`POST /api/audit/events rejects ${name} -> 400`, r.status === 400 && JSON.parse(r.text).ok === false, `status=${r.status}`);
  }

  const exp = await req('/dashboard/api/audit/export', { method: 'POST', body: { plugin: 'pivand-amn-case-file' } });
  check('POST /api/audit/export returns CSV', exp.status === 200 && (exp.headers.get('content-type') || '').includes('text/csv') && exp.text.includes('integrity_hash'));
  check('audit CSV has no clinical data', !exp.text.includes('09120000001') && !exp.text.includes('تست ئی‌پی‌آی'));

  // alias mount without /dashboard prefix
  const alias = await req('/api/audit?limit=1');
  check('root-mounted /api/audit alias works', alias.status === 200 && JSON.parse(alias.text).ok === true);
}

// --- legacy API stubs ---
for (const path of ['/api/legacy/wp-cron', '/api/legacy/sync/x', '/api/legacy/content-writer/x', '/api/legacy/daily-feed/x', '/api/legacy/2fa/x', '/api/legacy/contact/x', '/api/legacy/site-operator/x']) {
  const r = await req(path);
  check(`GET ${path} -> 501 JSON`, r.status === 501 && JSON.parse(r.text).error === 'Not yet migrated', `status=${r.status}`);
}

// --- client portal ---
{
  for (const tab of ['appointments', 'assessments', 'messages', 'intake', 'survey']) {
    const r = await req(`/portal?tab=${tab}`);
    check(`GET /portal?tab=${tab} renders`, r.status === 200 && /<html/i.test(r.text) && r.text.length > 1000, `status=${r.status}`);
  }
  const bogus = await req('/portal?tab=bogus');
  check('GET /portal unknown tab falls back', bogus.status === 200 && bogus.text.length > 1000);

  const book = await form('/portal/book', { booking_date_jalali: '1405/09/09', booking_time: '18:00', session_type: 'individual' });
  check('POST /portal/book creates booking', book.status === 302 && book.location.includes('tab=appointments'), book.location);
  const msg = await form('/portal/message', { body: 'پیام تستی از پنل' });
  check('POST /portal/message', msg.status === 302 && msg.location.includes('tab=messages'), msg.location);
  const survey = await form('/portal/survey', {});
  check('POST /portal/survey', survey.status === 302 && survey.location.includes('tab=survey'), survey.location);
  const logout = await req('/portal/logout');
  check('GET /portal/logout', logout.status === 302 && logout.location === '/portal', logout.location);
  const deniedBook = await form('/portal/book', { booking_date_jalali: '1405/09/10' });
  check('POST /portal/book blocked when logged out', deniedBook.status === 302 && deniedBook.location === '/portal', deniedBook.location);
  const deniedMsg = await form('/portal/message', { body: 'x' });
  check('POST /portal/message blocked when logged out', deniedMsg.status === 302 && deniedMsg.location === '/portal');
  const login = await form('/portal/login', {});
  check('POST /portal/login restores session', login.status === 302 && login.location === '/portal', login.location);
}

// --- WebSocket audit stream ---
{
  const wsResult = await new Promise((resolve) => {
    const ws = new WebSocket(`${BASE.replace('http', 'ws')}/ws/audit`);
    const timer = setTimeout(() => { try { ws.close(); } catch {} resolve({ ok: false, reason: 'timeout' }); }, 5000);
    let init = null;
    ws.on('message', (raw) => {
      try {
        const msg = JSON.parse(String(raw));
        if (msg.type === 'audit:init') {
          init = msg;
          ws.send(JSON.stringify({ type: 'ping' }));
        } else if (msg.type === 'pong' && init) {
          ws.send(JSON.stringify({ type: 'sync', sinceId: 1 }));
        } else if (msg.type === 'audit:sync' && init) {
          clearTimeout(timer);
          ws.close();
          resolve({ ok: Array.isArray(init.entries) && Boolean(init.plugins) && Array.isArray(msg.entries), init, sync: msg });
        }
      } catch (err) {
        clearTimeout(timer);
        resolve({ ok: false, reason: String(err) });
      }
    });
    ws.on('error', (err) => { clearTimeout(timer); resolve({ ok: false, reason: String(err) }); });
  });
  check('WS /ws/audit init + ping + sync', wsResult.ok === true, JSON.stringify(wsResult).slice(0, 200));
}

console.log(`\n${pass} passed, ${failures.length} failed`);
if (failures.length) {
  console.log(failures.map((f) => ` - ${f}`).join('\n'));
  process.exitCode = 1;
}
