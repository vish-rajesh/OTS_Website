/**
 * panel_sort.js — "Sort" menus for the lists in the admin and coordinator panels.
 *
 * Each list keeps its rows in memory and has a <select> of sort choices in its toolbar. A list
 * describes its choices as { optionValue: compareFunction }, and calls:
 *   OTSSort.bind('zsSort', 'zeffy_sales', render)   restore the remembered choice, re-render on change
 *   OTSSort.apply(rows, SORTS, 'zsSort')             sorted copy of rows, by the menu's current choice
 * The choice is remembered on this device (browser storage), so each list opens the way it was left.
 */
(function () {
  'use strict';
  const collator = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true });
  const blank = v => v === null || v === undefined || String(v).trim() === '';

  // Comparisons for building sort choices. dir = 1 ascending, -1 descending.
  // Blank values (no date, no name, ...) always go last, whichever way the list is sorted.
  const by = {
    text: (a, b, dir = 1) => (blank(a) || blank(b)) ? blank(a) - blank(b) : collator.compare(String(a).trim(), String(b).trim()) * dir,
    num:  (a, b, dir = 1) => (blank(a) || blank(b)) ? blank(a) - blank(b) : (Number(a) - Number(b)) * dir,
    // Dates and times as stored ("2026-11-14" or "2026-11-14 18:30:00") sort correctly as text.
    date: (a, b, dir = 1) => (blank(a) || blank(b)) ? blank(a) - blank(b) : (a < b ? -1 : a > b ? 1 : 0) * dir,
  };

  const key = name => 'ots_sort_' + name;

  function bind(select, name, render) {
    select = typeof select === 'string' ? document.getElementById(select) : select;
    if (!select) return;
    let saved = null;
    try { saved = localStorage.getItem(key(name)); } catch (e) { /* storage blocked: use the default */ }
    if (saved && [...select.options].some(o => o.value === saved)) select.value = saved;
    select.addEventListener('change', () => {
      try { localStorage.setItem(key(name), select.value); } catch (e) { /* not remembered, still sorted */ }
      render();
    });
  }

  function apply(rows, sorts, select) {
    const el = typeof select === 'string' ? document.getElementById(select) : select;
    const compare = sorts[el?.value] || Object.values(sorts)[0];
    return rows.slice().sort(compare);
  }

  // Events Management (admin and coordinator panels). An event with no date yet counts as later
  // than every dated one, so it leads "newest first" and ends "oldest first".
  const day = ev => ev.event_date || '9999-12-31';
  const title = (a, b) => by.text(a.title, b.title);
  const EVENTS = {
    date_desc: (a, b) => by.date(day(a), day(b), -1) || title(a, b),
    date_asc:  (a, b) => by.date(day(a), day(b), 1) || title(a, b),
    upcoming:  (a, b) => (+b.is_upcoming - +a.is_upcoming)              // coming up soonest first,
                      || by.date(day(a), day(b), +a.is_upcoming ? 1 : -1)   // then past ones newest first
                      || title(a, b),
    title,
    added:     (a, b) => b.id - a.id,
  };

  window.OTSSort = { by, bind, apply, EVENTS };
})();
