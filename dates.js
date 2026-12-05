/**
 * dates.js — one date style everywhere on the site: 2026-Dec-04 (year, short month, day).
 * otsDate('2026-12-04') → '2026-Dec-04'; otsDate('2026-12-04 18:30:00') → '2026-Dec-04'
 * otsDateTime('2026-12-04 18:30:00') → '2026-Dec-04 6:30 PM'
 * Text that isn't a date comes back unchanged; empty values give the fallback ('-' unless set).
 * The parts are joined with a non-breaking hyphen (looks the same), so a date never splits across two lines.
 * The same style in PHP: fmtDate() / fmtDateTime() in auth.php.
 */
(function () {
  'use strict';
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const pad = n => String(n).padStart(2, '0');
  const H = '\u2011';                              // non-breaking hyphen
  function parse(v) {
    if (v instanceof Date) return isNaN(v) ? null : { d: v, time: true };
    const s = String(v ?? '').trim();
    const m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/);
    if (!m) return null;
    return { y: +m[1], mo: +m[2], day: +m[3], h: m[4] !== undefined ? +m[4] : null, mi: m[5] !== undefined ? +m[5] : 0 };
  }
  function otsDate(v, fallback = '-') {
    if (v === null || v === undefined || v === '') return fallback;
    const p = parse(v);
    if (!p) return String(v);
    if (p.d) return `${p.d.getFullYear()}${H}${MONTHS[p.d.getMonth()]}${H}${pad(p.d.getDate())}`;
    return `${p.y}${H}${MONTHS[p.mo - 1] || pad(p.mo)}${H}${pad(p.day)}`;
  }
  function otsDateTime(v, fallback = '-') {
    if (v === null || v === undefined || v === '') return fallback;
    const p = parse(v);
    if (!p) return String(v);
    const h = p.d ? p.d.getHours() : p.h, mi = p.d ? p.d.getMinutes() : p.mi;
    if (h === null) return otsDate(v, fallback);
    return `${otsDate(v)} ${(h % 12) || 12}:${pad(mi)} ${h < 12 ? 'AM' : 'PM'}`;
  }
  window.otsDate = otsDate;
  window.otsDateTime = otsDateTime;
})();

/** A timestamp the database recorded in UTC ('2026-12-05 03:00:00') as a Date, for otsDate/otsDateTime. */
window.otsUtc = function (v) {
  const m = String(v ?? '').trim().match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/);
  return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0))) : v;
};
