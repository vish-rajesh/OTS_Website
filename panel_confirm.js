/**
 * panel_confirm.js — warning dialogs for actions that are hard to undo (deactivating or deleting
 * an account), used by the admin, coordinator and member panels.
 *
 *   const done = await OTSConfirm.open({
 *     title:    'Deactivate Jane Doe?',
 *     intro:    'A paragraph under the title.',                       (optional)
 *     points:   ['One consequence', 'Another'],                        (optional bullet list)
 *     sections: [{ heading: 'Deleted', points: [...] }, ...],          (optional headed lists)
 *     note:     'Small print.',                                        (optional)
 *     tick:     'I understand only an admin can reactivate it.',       (a box they must tick)
 *     typeWord: 'DELETE',                                              (a word they must type)
 *     password: true,                                                  (a password box)
 *     confirmLabel: 'Deactivate', danger: true,
 *     onConfirm: async ({ password }) => null or 'error message',
 *   });
 *
 * `done` is true once onConfirm succeeds (or, without onConfirm, once they press the button).
 * When onConfirm returns an error message the dialog stays open and shows it. All text is set
 * as plain text, so names can't inject markup. { okOnly: true } shows a message with one button.
 */
(function () {
  'use strict';

  function el(tag, cls, text) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined && text !== null) e.textContent = text;
    return e;
  }
  function list(points) {
    const ul = el('ul', 'ots-dialog-points');
    points.forEach(p => ul.appendChild(el('li', '', p)));
    return ul;
  }

  let seq = 0;

  function open(opts) {
    opts = opts || {};
    return new Promise(resolve => {
      const id = 'otsDialog' + (++seq);
      const wrap = el('div', 'ots-dialog');
      wrap.setAttribute('role', opts.danger ? 'alertdialog' : 'dialog');
      wrap.setAttribute('aria-modal', 'true');
      wrap.setAttribute('aria-labelledby', id + 'Title');
      wrap.appendChild(el('div', 'ots-dialog-backdrop'));

      const box = el('div', 'panel-modal-inner ots-dialog-box' + (opts.danger ? ' is-danger' : ''));
      const h = el('h3', 'ots-dialog-title');
      h.id = id + 'Title';
      if (opts.danger) h.appendChild(el('i', 'bi bi-exclamation-triangle-fill'));
      h.appendChild(document.createTextNode(opts.title || 'Are you sure?'));
      box.appendChild(h);

      if (opts.intro) box.appendChild(el('p', 'ots-dialog-intro', opts.intro));
      if (opts.points && opts.points.length) box.appendChild(list(opts.points));
      (opts.sections || []).forEach(s => {
        const sec = el('div', 'ots-dialog-section' + (s.tone ? ' tone-' + s.tone : ''));
        sec.appendChild(el('h4', '', s.heading));
        sec.appendChild(list(s.points || []));
        box.appendChild(sec);
      });
      if (opts.note) box.appendChild(el('p', 'ots-dialog-note', opts.note));

      let tickBox = null, wordBox = null, pwBox = null;
      if (opts.tick) {
        const lab = el('label', 'ots-dialog-tick');
        tickBox = el('input');
        tickBox.type = 'checkbox';
        lab.appendChild(tickBox);
        lab.appendChild(el('span', '', opts.tick));
        box.appendChild(lab);
      }
      if (opts.typeWord) {
        const g = el('div', 'form-group ots-dialog-field');
        const lab = el('label', '', 'Type ');
        lab.appendChild(el('strong', '', opts.typeWord));
        lab.appendChild(document.createTextNode(' to confirm'));
        lab.htmlFor = id + 'Word';
        wordBox = el('input');
        wordBox.type = 'text';
        wordBox.id = id + 'Word';
        wordBox.autocomplete = 'off';
        wordBox.spellcheck = false;
        g.appendChild(lab);
        g.appendChild(wordBox);
        box.appendChild(g);
      }
      if (opts.password) {
        const g = el('div', 'form-group ots-dialog-field');
        const lab = el('label', '', typeof opts.password === 'string' ? opts.password : 'Your password');
        lab.htmlFor = id + 'Pw';
        pwBox = el('input');
        pwBox.type = 'password';
        pwBox.id = id + 'Pw';
        pwBox.autocomplete = 'current-password';
        g.appendChild(lab);
        g.appendChild(pwBox);
        box.appendChild(g);
      }

      const err = el('div', 'panel-alert alert-error ots-dialog-error');
      err.setAttribute('role', 'alert');
      err.hidden = true;
      box.appendChild(err);

      const actions = el('div', 'ots-dialog-actions');
      const cancel = el('button', 'btn-secondary', opts.cancelLabel || 'Cancel');
      cancel.type = 'button';
      const go = el('button', opts.danger ? 'btn-primary btn-destructive' : 'btn-primary',
        opts.confirmLabel || (opts.okOnly ? 'OK' : 'Confirm'));
      go.type = 'button';
      if (!opts.okOnly) actions.appendChild(cancel);
      actions.appendChild(go);
      box.appendChild(actions);
      wrap.appendChild(box);

      const ready = () => (!tickBox || tickBox.checked)
        && (!wordBox || wordBox.value.trim().toUpperCase() === String(opts.typeWord).toUpperCase())
        && (!pwBox || pwBox.value !== '');
      const refresh = () => { go.disabled = busy || !ready(); };
      let busy = false;
      [tickBox, wordBox, pwBox].forEach(i => i && i.addEventListener('input', () => { err.hidden = true; refresh(); }));
      tickBox && tickBox.addEventListener('change', refresh);

      const prevOverflow = document.body.style.overflow;
      function close(result) {
        document.removeEventListener('keydown', onKey, true);
        wrap.remove();
        document.body.style.overflow = prevOverflow;
        resolve(result);
      }
      function onKey(e) {
        if (e.key === 'Escape' && !busy) { e.stopPropagation(); close(false); }
        if (e.key === 'Enter' && e.target && e.target.tagName === 'INPUT' && e.target.type !== 'checkbox' && !go.disabled) {
          e.preventDefault(); go.click();
        }
      }
      cancel.addEventListener('click', () => { if (!busy) close(false); });
      wrap.querySelector('.ots-dialog-backdrop').addEventListener('click', () => { if (!busy && !opts.danger) close(false); });
      go.addEventListener('click', async () => {
        if (go.disabled) return;
        if (!opts.onConfirm) return close(true);
        busy = true; refresh();
        const label = go.textContent;
        go.textContent = 'Working…';
        cancel.disabled = true;
        let problem = null;
        try {
          problem = await opts.onConfirm({ password: pwBox ? pwBox.value : undefined });
        } catch (e) {
          problem = 'That didn\'t work. Please check your connection and try again.';
        }
        busy = false;
        go.textContent = label;
        cancel.disabled = false;
        if (problem) {
          err.textContent = problem;
          err.hidden = false;
          if (pwBox) { pwBox.value = ''; pwBox.focus(); }
          refresh();
          return;
        }
        close(true);
      });

      refresh();
      document.addEventListener('keydown', onKey, true);
      document.body.appendChild(wrap);
      document.body.style.overflow = 'hidden';
      // Start on the first thing to fill in; otherwise on Cancel, so Enter never confirms by accident.
      (wordBox || pwBox || tickBox || (opts.okOnly ? go : cancel)).focus();
    });
  }

  window.OTSConfirm = { open };
})();
