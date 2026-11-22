/**
 * panel_upload.js — Picture uploads in the admin and coordinator panels (post and event pictures).
 *
 *   const r = await OTSUpload.send(file, 'posts');   // { success: true, path } or { success: false, error }
 *
 * Always settles with a result the page can show: a refusal, a too-large file, a dropped connection
 * or an answer that isn't JSON used to leave the drop zone saying "Uploading…" for ever.
 */
(function () {
  'use strict';
  const MAX_MB = 25;                                   // same limit as the server (handleImageUpload)
  const HINT = `JPEG, PNG, WebP or GIF · up to ${MAX_MB} MB`;

  // A reason not to send this file, or '' if it looks fine.
  function check(file) {
    if (!file) return 'No picture was chosen.';
    const name = (file.name || '').toLowerCase(), type = (file.type || '').toLowerCase();
    if (/\.(heic|heif)$/.test(name) || /hei[cf]/.test(type))
      return 'This picture is HEIC (the iPhone/Mac photo format). Export it as JPEG first (in Photos: File → Export), then upload that.';
    if (type === 'application/pdf' || name.endsWith('.pdf'))
      return 'This is a PDF. Save the poster as a JPEG or PNG picture first, then upload that.';
    if (type && !/^image\/(jpeg|png|webp|gif)$/.test(type))
      return 'Please choose a JPEG, PNG, WebP or GIF picture.';
    if (file.size > MAX_MB * 1024 * 1024)
      return `This picture is ${(file.size / 1048576).toFixed(1)} MB. Please use one under ${MAX_MB} MB.`;
    return '';
  }

  async function send(file, dir) {
    const problem = check(file);
    if (problem) return { success: false, error: problem };
    const fd = new FormData();
    fd.append('image', file);
    fd.append('upload_dir', dir);
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 180000);   // 3 minutes, for a big picture on a slow connection
    try {
      const r = await fetch('api.php?action=upload_image', { method: 'POST', body: fd, signal: ctrl.signal });
      let d = null;
      try { d = await r.json(); } catch (e) { /* not JSON: described below */ }
      if (d && typeof d === 'object') return d.success ? d : { success: false, error: d.error || 'The picture could not be uploaded.' };
      if (r.status === 413) return { success: false, error: `The picture is too large for the server. Please use one under ${MAX_MB} MB.` };
      return { success: false, error: `The server didn't accept the picture (error ${r.status}). Please try again.` };
    } catch (e) {
      return { success: false, error: e.name === 'AbortError'
        ? 'The upload took too long. Please check your connection, or try a smaller picture.'
        : 'The upload didn\'t go through. Please check your connection and try again.' };
    } finally {
      clearTimeout(timer);
    }
  }

  // Drop-zone contents: the prompt, a spinner, or an error (as text, never as markup).
  function idle(zone) {
    zone.innerHTML = `<i class="bi bi-cloud-upload"></i><p>Drag &amp; drop or click to upload</p><small>${HINT}</small>`;
  }
  function busy(zone) {
    zone.innerHTML = '<div class="upload-spinner"><i class="bi bi-arrow-repeat spin"></i> Uploading…</div>';
  }
  function failed(zone, message) {
    zone.innerHTML = '<i class="bi bi-exclamation-triangle" style="color:#b91c1c"></i>';
    const p = document.createElement('p'); p.className = 'upload-error'; p.textContent = message;
    const s = document.createElement('small'); s.textContent = 'Click to choose another picture';
    zone.append(p, s);
  }

  window.OTSUpload = { check, send, idle, busy, failed, HINT };
})();
