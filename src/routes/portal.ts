import { Router, Request, Response } from 'express';
import { store, SESSION_TYPES } from '../store.js';
import { formatJalali, parseJalaliInputToIso, toPersianDigits, todayIso, todayJalaliAscii } from '../jalali.js';
import { getClientIp } from '../audit.js';

export const portalRouter = Router();

const PORTAL_TABS = ['appointments', 'assessments', 'messages', 'intake', 'survey'] as const;

let portalLoggedIn = true;

portalRouter.get('/', (req: Request, res: Response) => {
  const rawTab = typeof req.query.tab === 'string' ? req.query.tab : 'appointments';
  const activeTab = (PORTAL_TABS as readonly string[]).includes(rawTab) ? rawTab : 'appointments';
  const clientPhone = '09121234567';
  const clientBookings = store.bookings.filter((b) => b.mobile === clientPhone);
  const clientInvites = store.invitations.filter((i) => i.client_phone === clientPhone);
  const nextBooking = clientBookings.find(
    (b) => b.booking_date >= todayIso() && b.status === 'تایید شده'
  );

  res.render('portal', {
    loggedIn: portalLoggedIn,
    activeTab,
    clientName: 'مریم رضایی',
    clientMobile: '۰۹۱۲۱۲۳۴۵۶۷',
    nextBooking,
    bookings: clientBookings,
    invitations: clientInvites,
    pendingAssessments: clientInvites.filter((i) => i.status !== 'completed' && i.status !== 'revoked').length,
    messages: store.portalMessages,
    surveyDone: store.portalSurveyDone,
    sessionTypes: SESSION_TYPES,
    todayJalaliAscii: todayJalaliAscii(),
    h: {
      jalali: formatJalali,
      persianNum: toPersianDigits,
    },
  });
});

portalRouter.post('/login', (req: Request, res: Response) => {
  portalLoggedIn = true;
  store.recordAudit('portal.login', 'portal', 1, 'ok', 'ورود مراجع به پنل اختصاصی', {
    plugin: 'pivand-amn-client-portal',
    actor: 'مریم رضایی',
    actorRole: 'client',
    severity: 'notice',
    ip: getClientIp(req),
  });
  res.redirect('/portal');
});

portalRouter.get('/logout', (req: Request, res: Response) => {
  portalLoggedIn = false;
  store.recordAudit('portal.logout', 'portal', 1, 'ok', 'خروج مراجع از پنل اختصاصی', {
    plugin: 'pivand-amn-client-portal',
    actor: 'مریم رضایی',
    actorRole: 'client',
    severity: 'info',
    ip: getClientIp(req),
  });
  res.redirect('/portal');
});

portalRouter.post('/book', (req: Request, res: Response) => {
  if (!portalLoggedIn) {
    store.recordAudit('booking.create', 'booking', 0, 'denied', 'تلاش ثبت نوبت بدون نشست فعال در پنل', {
      plugin: 'pivand-amn-client-portal',
      actor: 'ناشناس',
      actorRole: 'client',
      severity: 'critical',
      ip: getClientIp(req),
    });
    return res.redirect('/portal');
  }
  const jalaliDate = String(req.body.booking_date_jalali || '');
  const timeRaw = String(req.body.booking_time || '16:30').trim();
  const time = /^([01]\d|2[0-3]):[0-5]\d$/.test(timeRaw) ? timeRaw : '16:30';
  const sessionTypeRaw = String(req.body.session_type || 'individual');
  const sessionType = Object.prototype.hasOwnProperty.call(SESSION_TYPES, sessionTypeRaw)
    ? sessionTypeRaw
    : 'individual';
  const isoDate = parseJalaliInputToIso(jalaliDate) ?? todayIso();

  store.createBooking({
    full_name: 'مریم رضایی',
    mobile: '09121234567',
    booking_date: isoDate,
    booking_time: time,
    session_type: sessionType,
    booking_source: 'portal',
  });
  return res.redirect('/portal?tab=appointments');
});

portalRouter.post('/message', (req: Request, res: Response) => {
  if (!portalLoggedIn) {
    return res.redirect('/portal');
  }
  const body = String(req.body.body || '').trim().slice(0, 2000);
  if (body) {
    store.addPortalMessage(body, getClientIp(req));
  }
  return res.redirect('/portal?tab=messages');
});

portalRouter.post('/survey', (req: Request, res: Response) => {
  if (!portalLoggedIn) {
    return res.redirect('/portal');
  }
  store.portalSurveyDone = true;
  store.recordAudit('portal.survey', 'portal', 1, 'ok', 'ثبت فرم نظرسنجی رضایت مراجع از جلسه', {
    plugin: 'pivand-amn-client-portal',
    actor: 'مریم رضایی',
    actorRole: 'client',
    severity: 'notice',
    ip: getClientIp(req),
  });
  return res.redirect('/portal?tab=survey');
});
