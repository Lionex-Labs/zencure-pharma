/* Zencure admin: image picker preview / drag & drop, and product list search. */
(function () {
  'use strict';

  /* ---- Image picker ------------------------------------------------------ */
  document.querySelectorAll('[data-image-field]').forEach(function (field) {
    var input = field.querySelector('[data-file]');
    var zone = field.querySelector('[data-dropzone]');
    var img = field.querySelector('[data-preview]');
    var empty = field.querySelector('[data-preview-empty]');
    var box = img.parentElement;
    var nameEl = field.querySelector('[data-file-name]');
    var errEl = field.querySelector('[data-file-error]');
    var remove = field.querySelector('[data-remove]');
    var removeWrap = field.querySelector('[data-remove-wrap]');
    var maxBytes = Number(field.getAttribute('data-max-bytes')) || 5 * 1024 * 1024;
    var types = ['image/jpeg', 'image/png', 'image/webp'];
    var original = img.getAttribute('src') || '';
    var objectUrl = null;

    function showPreview(src) {
      if (objectUrl && src !== objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
      img.hidden = !src;
      empty.hidden = !!src;
      box.classList.toggle('is-empty', !src);
      if (src) { img.src = src; } else { img.removeAttribute('src'); }
    }

    function fmtSize(bytes) {
      return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function clearFile() {
      input.value = '';
      nameEl.hidden = true;
      nameEl.textContent = '';
      zone.classList.remove('has-file');
      if (removeWrap) { removeWrap.hidden = false; }
      showPreview(remove && remove.checked ? '' : original);
    }

    function onFile() {
      var file = input.files && input.files[0];
      errEl.hidden = true;
      if (!file) { clearFile(); return; }
      if (types.indexOf(file.type) === -1) {
        errEl.textContent = 'Please choose a JPG, PNG or WebP image.';
        errEl.hidden = false;
        clearFile();
        return;
      }
      if (file.size > maxBytes) {
        errEl.textContent = 'That image is ' + fmtSize(file.size) + '. The limit is ' + fmtSize(maxBytes) + '.';
        errEl.hidden = false;
        clearFile();
        return;
      }
      objectUrl = URL.createObjectURL(file);
      showPreview(objectUrl);
      zone.classList.add('has-file');
      nameEl.innerHTML = '';
      var label = document.createElement('span');
      label.textContent = file.name + ' · ' + fmtSize(file.size);
      var undo = document.createElement('button');
      undo.type = 'button';
      undo.className = 'link';
      undo.textContent = 'Undo';
      undo.addEventListener('click', clearFile);
      nameEl.appendChild(label);
      nameEl.appendChild(undo);
      nameEl.hidden = false;
      // A new upload replaces the old image anyway, so "remove" no longer applies.
      if (remove) { remove.checked = false; }
      if (removeWrap) { removeWrap.hidden = true; }
    }

    input.addEventListener('change', onFile);

    if (remove) {
      remove.addEventListener('change', function () {
        showPreview(remove.checked ? '' : original);
        box.classList.toggle('is-removed', remove.checked);
      });
    }

    ['dragenter', 'dragover'].forEach(function (ev) {
      zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-drag'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-drag'); });
    });
    zone.addEventListener('drop', function (e) {
      if (e.dataTransfer && e.dataTransfer.files.length) {
        input.files = e.dataTransfer.files;
        onFile();
      }
    });
  });

  /* ---- Product list search / filter -------------------------------------- */
  var toolbar = document.querySelector('[data-toolbar]');
  if (toolbar) {
    var search = toolbar.querySelector('[data-search]');
    var cat = toolbar.querySelector('[data-category-filter]');
    var countEl = toolbar.querySelector('[data-result-count]');
    var emptyMsg = document.querySelector('[data-empty]');
    var rows = Array.prototype.slice.call(document.querySelectorAll('[data-row]'));
    var params = new URLSearchParams(location.search);

    toolbar.hidden = false;
    search.value = params.get('q') || '';
    cat.value = params.get('cat') || '';

    function apply() {
      var terms = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
      var c = cat.value;
      var shown = 0;
      rows.forEach(function (row) {
        var text = row.getAttribute('data-text');
        var ok = (!c || row.getAttribute('data-category') === c) &&
          terms.every(function (t) { return text.indexOf(t) !== -1; });
        row.hidden = !ok;
        if (ok) { shown++; }
      });
      emptyMsg.hidden = shown !== 0;
      countEl.textContent = terms.length || c ? shown + ' of ' + rows.length : '';
      // Keep the filter in the URL so it survives Edit → back.
      var p = new URLSearchParams();
      if (search.value.trim()) { p.set('q', search.value.trim()); }
      if (c) { p.set('cat', c); }
      var qs = p.toString();
      history.replaceState(null, '', qs ? '?' + qs : location.pathname);
    }

    search.addEventListener('input', apply);
    cat.addEventListener('change', apply);
    search.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { search.value = ''; apply(); }
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === '/' && document.activeElement !== search && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) {
        e.preventDefault();
        search.focus();
      }
    });
    apply();
  }
})();
