/**
 * panel_upload.js — Picture uploads in the admin and coordinator panels (post, event and committee pictures).
 *
 *   const pic = await OTSUpload.crop(file, 'posts'); // the cropped picture, the original, or null (cancelled)
 *   const r = await OTSUpload.send(pic, 'posts');    // { success: true, path } or { success: false, error }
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

  // ── Crop before uploading ──────────────────────────────────────────────
  // Shapes offered for each kind of picture; the first is selected when the cropper opens.
  const SHAPES = {
    posts:     [['Free', NaN], ['Wide', 16 / 9], ['Poster', 4 / 5], ['Square', 1]],
    events:    [['Wide', 16 / 9], ['Free', NaN], ['Poster', 4 / 5], ['Square', 1]],
    committee: [['Square', 1]],
  };
  const CROPPER = 'https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min';
  let cropperLoading = null;
  function loadCropper() {
    if (window.Cropper) return Promise.resolve(true);
    cropperLoading ??= new Promise(resolve => {
      const css = document.createElement('link');
      css.rel = 'stylesheet'; css.href = CROPPER + '.css';
      document.head.appendChild(css);
      const js = document.createElement('script');
      js.src = CROPPER + '.js';
      js.onload = () => resolve(!!window.Cropper);
      js.onerror = () => { cropperLoading = null; resolve(false); };
      document.head.appendChild(js);
    });
    return cropperLoading;
  }

  // Shows the picture with a crop frame. Resolves to a File (cropped or untouched) or null if cancelled.
  // If the cropper can't load (no connection to the library), the picture goes up as it is.
  async function crop(file, dir) {
    if (/gif$/i.test(file.type) || !(await loadCropper())) return file;   // animated GIFs: as they are
    const shapes = SHAPES[dir] || SHAPES.posts;
    const url = URL.createObjectURL(file);
    return new Promise(resolve => {
      const wrap = document.createElement('div');
      wrap.className = 'ots-crop';
      wrap.innerHTML = `
        <div class="ots-crop-box" role="dialog" aria-modal="true" aria-label="Crop the picture">
          <div class="ots-crop-head"><strong>Crop the picture</strong>
            <div class="ots-crop-shapes" role="group" aria-label="Shape"></div></div>
          <div class="ots-crop-stage"><img alt=""></div>
          <div class="ots-crop-actions">
            <button type="button" class="btn-secondary" data-act="cancel">Cancel</button>
            <button type="button" class="btn-outline" data-act="whole">Use Whole Picture</button>
            <button type="button" class="btn-primary" data-act="crop"><i class="bi bi-crop"></i> Crop &amp; Upload</button>
          </div>
        </div>`;
      document.body.appendChild(wrap);
      const img = wrap.querySelector('img');
      const bar = wrap.querySelector('.ots-crop-shapes');
      let cropper = null;
      shapes.forEach(([label, ratio], i) => {
        const b = document.createElement('button');
        b.type = 'button'; b.textContent = label; b.className = 'btn-sm ' + (i === 0 ? 'btn-primary' : 'btn-outline');
        b.addEventListener('click', () => {
          bar.querySelectorAll('button').forEach(x => x.className = 'btn-sm btn-outline');
          b.className = 'btn-sm btn-primary';
          cropper?.setAspectRatio(ratio);
        });
        bar.appendChild(b);
      });
      if (shapes.length < 2) bar.hidden = true;
      const finish = result => {
        cropper?.destroy(); wrap.remove(); URL.revokeObjectURL(url);
        document.removeEventListener('keydown', onKey, true);
        resolve(result);
      };
      const onKey = e => { if (e.key === 'Escape') { e.stopPropagation(); finish(null); } };
      document.addEventListener('keydown', onKey, true);
      wrap.querySelector('[data-act="cancel"]').addEventListener('click', () => finish(null));
      wrap.querySelector('[data-act="whole"]').addEventListener('click', () => finish(file));
      wrap.querySelector('[data-act="crop"]').addEventListener('click', () => {
        // At most 2400 px on the long side: plenty for the website, and a quicker upload.
        const canvas = cropper.getCroppedCanvas({ maxWidth: 2400, maxHeight: 2400, imageSmoothingQuality: 'high',
                                                  fillColor: /png|webp/i.test(file.type) ? 'transparent' : '#fff' });
        if (!canvas) return finish(file);
        const type = /png/i.test(file.type) ? 'image/png' : 'image/jpeg';
        canvas.toBlob(blob => {
          if (!blob) return finish(file);
          const name = (file.name || 'picture').replace(/\.[^.]+$/, '') + (type === 'image/png' ? '.png' : '.jpg');
          finish(new File([blob], name, { type }));
        }, type, 0.9);
      });
      img.onload = () => {
        cropper = new Cropper(img, { aspectRatio: shapes[0][1], viewMode: 1, autoCropArea: 1, background: false, responsive: true });
      };
      img.src = url;
    });
  }

  window.OTSUpload = { check, send, crop, idle, busy, failed, HINT };
})();
