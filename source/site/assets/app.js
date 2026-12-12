/* =========================================================
   YZZ 云盘 · 交互脚本
   ========================================================= */
(function () {
  'use strict';

  var APP = window.APP || {};
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

  /* ---------------- 主题 ---------------- */
  var rootEl = document.documentElement;
  var savedTheme = null;
  try { savedTheme = localStorage.getItem('yzz-theme'); } catch (e) {}
  if (!rootEl.dataset.theme) {
    rootEl.dataset.theme = savedTheme || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
  }
  var themeBtn = $('#themeToggle');
  if (themeBtn) {
    themeBtn.addEventListener('click', function () {
      var next = rootEl.dataset.theme === 'dark' ? 'light' : 'dark';
      rootEl.dataset.theme = next;
      try { localStorage.setItem('yzz-theme', next); } catch (e) {}
    });
  }

  /* ---------------- 提示 ---------------- */
  var toastEl = $('#toast');
  var toastTimer = null;
  function toast(message, type) {
    if (!toastEl || !message) return;
    toastEl.textContent = message;
    toastEl.className = 'toast' + (type === 'error' ? ' error' : '');
    toastEl.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.hidden = true; }, type === 'error' ? 4200 : 2600);
  }

  /* ---------------- 弹窗 ---------------- */
  function openDialog(dialog) {
    if (!dialog) return;
    if (typeof dialog.showModal === 'function') {
      if (!dialog.open) dialog.showModal();
    } else {
      dialog.setAttribute('open', '');
    }
  }
  function closeDialog(dialog) {
    if (!dialog) return;
    if (typeof dialog.close === 'function') dialog.close();
    else dialog.removeAttribute('open');
  }

  $$('dialog').forEach(function (dialog) {
    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) closeDialog(dialog);
    });
  });

  $$('[data-close-dialog]').forEach(function (btn) {
    btn.addEventListener('click', function () { closeDialog(btn.closest('dialog')); });
  });

  $$('[data-open-login]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var dlg = $('#loginDialog');
      openDialog(dlg);
      var input = $('#loginPassword');
      if (input) setTimeout(function () { input.focus(); }, 60);
    });
  });

  if (APP.openLogin) {
    var loginDlg = $('#loginDialog');
    openDialog(loginDlg);
    var loginInput = $('#loginPassword');
    if (loginInput) setTimeout(function () { loginInput.focus(); }, 80);
  }

  if (APP.flash) {
    toast(APP.flash, APP.flashType === 'error' ? 'error' : 'ok');
  }

  /* ---------------- 通用请求 ---------------- */
  function request(payload) {
    var body = new FormData();
    body.append('csrf', APP.csrf);
    Object.keys(payload).forEach(function (key) { body.append(key, payload[key]); });
    return fetch('action.php', {
      method: 'POST',
      body: body,
      headers: { 'X-CSRF-Token': APP.csrf, 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (json) {
        if (!res.ok || !json || !json.ok) {
          throw new Error((json && json.error) || ('操作失败（HTTP ' + res.status + '）'));
        }
        return json;
      });
    });
  }

  function reloadSoon(delay) {
    setTimeout(function () { location.reload(); }, delay || 350);
  }

  /* ---------------- 复制链接 ---------------- */
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve, reject) {
      var area = document.createElement('textarea');
      area.value = text;
      area.style.position = 'fixed';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      try {
        document.execCommand('copy') ? resolve() : reject(new Error('copy failed'));
      } catch (e) {
        reject(e);
      } finally {
        document.body.removeChild(area);
      }
    });
  }

  $$('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var url = new URL(btn.getAttribute('data-copy'), location.href).href;
      copyText(url).then(function () {
        toast('下载链接已复制');
      }).catch(function () {
        window.prompt('复制下面的链接：', url);
      });
    });
  });

  /* ---------------- 排序 ---------------- */
  var sortSelect = $('#sortSelect');
  if (sortSelect) {
    sortSelect.addEventListener('change', function () {
      var url = new URL(location.href);
      url.searchParams.set('sort', sortSelect.value);
      url.searchParams.delete('q');
      location.href = url.toString();
    });
  }

  /* ---------------- 新建文件夹 ---------------- */
  var folderDialog = $('#folderDialog');
  var folderForm = $('#folderForm');
  if ($('#btnNewFolder')) {
    $('#btnNewFolder').addEventListener('click', function () {
      if (folderForm) folderForm.reset();
      openDialog(folderDialog);
      setTimeout(function () { var input = $('#folderName'); if (input) input.focus(); }, 60);
    });
  }
  if (folderForm) {
    folderForm.addEventListener('submit', function (event) {
      event.preventDefault();
      var name = ($('#folderName').value || '').trim();
      if (!name) return;
      request({ action: 'mkdir', dir: APP.dir, name: name }).then(function () {
        closeDialog(folderDialog);
        toast('文件夹已创建');
        reloadSoon();
      }).catch(function (err) { toast(err.message, 'error'); });
    });
  }

  /* ---------------- 重命名 ---------------- */
  var renameDialog = $('#renameDialog');
  var renameId = null;
  $$('[data-rename]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      renameId = btn.getAttribute('data-rename');
      $('#renameName').value = btn.getAttribute('data-name') || '';
      openDialog(renameDialog);
      setTimeout(function () {
        var input = $('#renameName');
        if (input) { input.focus(); input.select(); }
      }, 60);
    });
  });
  if ($('#renameForm')) {
    $('#renameForm').addEventListener('submit', function (event) {
      event.preventDefault();
      var name = ($('#renameName').value || '').trim();
      if (!name || !renameId) return;
      request({ action: 'rename', id: renameId, name: name }).then(function () {
        closeDialog(renameDialog);
        toast('已重命名');
        reloadSoon();
      }).catch(function (err) { toast(err.message, 'error'); });
    });
  }

  /* ---------------- 删除 ---------------- */
  $$('[data-delete]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var name = btn.getAttribute('data-name') || '';
      var type = btn.getAttribute('data-type');
      var hint = type === 'dir' ? '文件夹内的所有文件也会一并删除，' : '';
      if (!window.confirm('确定要删除「' + name + '」吗？\n' + hint + '此操作不可恢复。')) return;
      request({ action: 'delete', id: btn.getAttribute('data-delete') }).then(function () {
        toast('已删除');
        reloadSoon();
      }).catch(function (err) { toast(err.message, 'error'); });
    });
  });

  /* ---------------- 修改密码 ---------------- */
  var passwordDialog = $('#passwordDialog');
  if ($('#btnPassword')) {
    $('#btnPassword').addEventListener('click', function () {
      var form = $('#passwordForm');
      if (form) form.reset();
      openDialog(passwordDialog);
    });
  }
  if ($('#passwordForm')) {
    $('#passwordForm').addEventListener('submit', function (event) {
      event.preventDefault();
      var current = $('#pwCurrent').value;
      var next = $('#pwNew').value;
      var repeat = $('#pwRepeat').value;
      request({ action: 'password', current: current, new: next, repeat: repeat }).then(function () {
        closeDialog(passwordDialog);
        toast('密码已更新，下次请使用新密码登录');
      }).catch(function (err) { toast(err.message, 'error'); });
    });
  }

  /* ---------------- 文本笔记 ---------------- */
  var noteDialog = $('#noteDialog');
  var noteForm = $('#noteForm');

  function openNoteEditor(note) {
    if (!noteForm) return;
    note = note || {};
    $('#noteId').value = note.id || '';
    $('#noteTitle').value = note.title || '';
    $('#noteBody').value = note.body || '';
    $('#noteDialogTitle').textContent = note.id ? '编辑笔记' : '写笔记';
    openDialog(noteDialog);
    setTimeout(function () {
      var input = $('#noteTitle');
      if (input) input.focus();
    }, 60);
  }

  $$('[data-new-note]').forEach(function (btn) {
    btn.addEventListener('click', function () { openNoteEditor(null); });
  });

  $$('[data-note-edit]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      openNoteEditor({
        id: btn.getAttribute('data-note-edit'),
        title: btn.getAttribute('data-title') || '',
        body: btn.getAttribute('data-body') || ''
      });
    });
  });

  if (noteForm) {
    noteForm.addEventListener('submit', function (event) {
      event.preventDefault();
      var title = ($('#noteTitle').value || '').trim();
      var body = $('#noteBody').value || '';
      if (!title) { toast('请填写笔记标题', 'error'); return; }
      if (!body.trim()) { toast('请填写笔记内容', 'error'); return; }
      request({ action: 'note_save', id: $('#noteId').value || '', title: title, body: body })
        .then(function () {
          closeDialog(noteDialog);
          toast('笔记已保存');
          reloadSoon();
        })
        .catch(function (err) { toast(err.message, 'error'); });
    });
  }

  $$('[data-note-delete]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var title = btn.getAttribute('data-title') || '';
      if (!window.confirm('确定要删除笔记「' + title + '」吗？\n此操作不可恢复。')) return;
      request({ action: 'note_delete', id: btn.getAttribute('data-note-delete') })
        .then(function () { toast('笔记已删除'); reloadSoon(); })
        .catch(function (err) { toast(err.message, 'error'); });
    });
  });

  /* ---------------- 网页链接 ---------------- */
  var linkDialog = $('#linkDialog');
  var linkForm = $('#linkForm');

  function openLinkEditor(link) {
    if (!linkForm) return;
    link = link || {};
    $('#linkId').value = link.id || '';
    $('#linkTitle').value = link.title || '';
    $('#linkUrl').value = link.url || '';
    $('#linkDesc').value = link.desc || '';
    $('#linkDialogTitle').textContent = link.id ? '编辑链接' : '添加链接';
    openDialog(linkDialog);
    setTimeout(function () {
      var input = $('#linkTitle');
      if (input) input.focus();
    }, 60);
  }

  $$('[data-new-link]').forEach(function (btn) {
    btn.addEventListener('click', function () { openLinkEditor(null); });
  });

  $$('[data-link-edit]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      openLinkEditor({
        id: btn.getAttribute('data-link-edit'),
        title: btn.getAttribute('data-title') || '',
        url: btn.getAttribute('data-url') || '',
        desc: btn.getAttribute('data-desc') || ''
      });
    });
  });

  if (linkForm) {
    linkForm.addEventListener('submit', function (event) {
      event.preventDefault();
      var title = ($('#linkTitle').value || '').trim();
      var url = ($('#linkUrl').value || '').trim();
      var desc = ($('#linkDesc').value || '').trim();
      if (!title) { toast('请填写链接标题', 'error'); return; }
      if (!/^https?:\/\//i.test(url)) { toast('网址需要以 http:// 或 https:// 开头', 'error'); return; }
      request({ action: 'link_save', id: $('#linkId').value || '', title: title, url: url, desc: desc })
        .then(function () {
          closeDialog(linkDialog);
          toast('链接已保存');
          reloadSoon();
        })
        .catch(function (err) { toast(err.message, 'error'); });
    });
  }

  $$('[data-link-delete]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var title = btn.getAttribute('data-title') || '';
      if (!window.confirm('确定要删除链接「' + title + '」吗？')) return;
      request({ action: 'link_delete', id: btn.getAttribute('data-link-delete') })
        .then(function () { toast('链接已删除'); reloadSoon(); })
        .catch(function (err) { toast(err.message, 'error'); });
    });
  });

  /* ---------------- 上传 ---------------- */
  if (!APP.isAdmin || APP.view !== 'files') {
    ['dragenter', 'dragover', 'drop'].forEach(function (name) {
      window.addEventListener(name, function (event) {
        if (event.dataTransfer && Array.prototype.indexOf.call(event.dataTransfer.types || [], 'Files') !== -1) {
          event.preventDefault();
        }
      });
    });
    return;
  }

  var CHUNK = Math.max(1, APP.chunkMB || 2) * 1024 * 1024;
  var panel = $('#uploadPanel');
  var listEl = $('#uploadList');
  var statusEl = $('#uploadStatus');
  var countEl = $('#uploadCount');
  var refreshBtn = $('#uploadRefresh');
  var fileInput = $('#fileInput');
  var dropzone = $('#dropzone');
  var queue = [];
  var running = false;
  var stats = { ok: 0, fail: 0, total: 0, finished: 0 };
  var items = {};

  function randomHex(len) {
    var bytes = new Uint8Array(len / 2);
    (window.crypto || window.msCrypto).getRandomValues(bytes);
    return Array.prototype.map.call(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
  }

  function createItem(file) {
    var id = 'up-' + Math.random().toString(36).slice(2, 10);
    var el = document.createElement('div');
    el.className = 'upload-item';
    el.innerHTML = '<div class="upload-item-top">' +
      '<span class="upload-name"></span><span class="upload-pct">等待中</span></div>' +
      '<div class="upload-bar"><i></i></div><div class="upload-note"></div>';
    el.querySelector('.upload-name').textContent = file.name;
    listEl.appendChild(el);
    items[id] = { el: el, pct: el.querySelector('.upload-pct'), bar: el.querySelector('.upload-bar i'), note: el.querySelector('.upload-note') };
    return id;
  }

  function setProgress(id, percent) {
    var item = items[id];
    if (!item) return;
    var pct = Math.max(0, Math.min(100, percent));
    item.bar.style.width = pct.toFixed(1) + '%';
    item.pct.textContent = pct >= 100 ? '完成' : Math.floor(pct) + '%';
  }

  function markDone(id) {
    var item = items[id];
    if (!item) return;
    item.el.classList.add('done');
    item.bar.style.width = '100%';
    item.pct.textContent = '完成';
  }

  function markError(id, message) {
    var item = items[id];
    if (!item) return;
    item.el.classList.add('error');
    item.pct.textContent = '失败';
    item.note.textContent = message || '上传失败';
  }

  function uploadChunk(blob, fields, onProgress) {
    return new Promise(function (resolve, reject) {
      var xhr = new XMLHttpRequest();
      xhr.open('POST', 'action.php', true);
      xhr.setRequestHeader('X-CSRF-Token', APP.csrf);
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      xhr.upload.onprogress = function (event) {
        if (event.lengthComputable) onProgress(event.loaded);
      };
      xhr.onload = function () {
        var json = null;
        try { json = JSON.parse(xhr.responseText); } catch (e) {}
        if (xhr.status >= 200 && xhr.status < 300 && json && json.ok) resolve(json);
        else reject(new Error((json && json.error) || ('上传失败（HTTP ' + xhr.status + '）')));
      };
      xhr.onerror = function () { reject(new Error('网络错误，请检查连接')); };
      xhr.ontimeout = function () { reject(new Error('请求超时')); };
      var body = new FormData();
      body.append('csrf', APP.csrf);
      Object.keys(fields).forEach(function (key) { body.append(key, fields[key]); });
      body.append('chunk', blob, 'chunk');
      xhr.send(body);
    });
  }

  function sleep(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

  function uploadOne(file, itemId) {
    var total = Math.ceil(file.size / CHUNK);
    var uploadId = randomHex(32);
    var chain = Promise.resolve();

    for (var i = 0; i < total; i++) {
      (function (index) {
        chain = chain.then(function () {
          var start = index * CHUNK;
          var blob = file.slice(start, Math.min(file.size, start + CHUNK));
          var attempt = 0;
          function trySend() {
            return uploadChunk(blob, {
              action: 'upload',
              dir: APP.dir,
              upload_id: uploadId,
              index: index,
              total: total,
              name: file.name
            }, function (loaded) {
              var done = Math.min(file.size, start + loaded);
              setProgress(itemId, (done / file.size) * 100);
            }).catch(function (err) {
              attempt++;
              if (attempt >= 3) throw err;
              return sleep(500 * attempt).then(trySend);
            });
          }
          return trySend();
        });
      })(i);
    }

    return chain.then(function () {
      setProgress(itemId, 100);
      markDone(itemId);
      stats.ok++;
    });
  }

  function updateStatus() {
    var remaining = queue.length + (running ? 1 : 0);
    countEl.textContent = stats.total ? '（' + stats.finished + '/' + stats.total + '）' : '';
    if (remaining > 0) {
      statusEl.textContent = '正在上传…';
    } else if (stats.total > 0) {
      statusEl.textContent = stats.fail ? '上传结束，' + stats.fail + ' 个文件失败' : '全部上传完成';
    }
  }

  function pump() {
    if (running) return;
    if (!queue.length) {
      running = false;
      updateStatus();
      if (stats.total > 0) {
        refreshBtn.hidden = false;
        if (stats.fail === 0) setTimeout(function () { location.reload(); }, 1000);
      }
      return;
    }

    running = true;
    var task = queue.shift();
    updateStatus();

    uploadOne(task.file, task.id).catch(function (err) {
      stats.fail++;
      markError(task.id, err.message);
    }).then(function () {
      stats.finished++;
      running = false;
      updateStatus();
      pump();
    });
  }

  function enqueue(fileList) {
    var files = Array.prototype.slice.call(fileList || []);
    if (!files.length) return;
    var maxBytes = (APP.maxFileMB || 1024) * 1024 * 1024;

    files.forEach(function (file) {
      if (!file.size) {
        toast('「' + file.name + '」是空文件，已跳过', 'error');
        return;
      }
      if (file.size > maxBytes) {
        toast('「' + file.name + '」超过单文件 ' + APP.maxFileMB + ' MB 限制', 'error');
        return;
      }
      var id = createItem(file);
      stats.total++;
      queue.push({ file: file, id: id });
    });

    if (!stats.total) return;
    panel.hidden = false;
    refreshBtn.hidden = true;
    updateStatus();
    pump();
  }

  if ($('#btnUpload') && fileInput) {
    $('#btnUpload').addEventListener('click', function () { fileInput.click(); });
  }
  if (fileInput) {
    fileInput.addEventListener('change', function () {
      enqueue(fileInput.files);
      fileInput.value = '';
    });
  }
  if ($('#uploadClose')) {
    $('#uploadClose').addEventListener('click', function () { panel.hidden = true; });
  }
  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () { location.reload(); });
  }

  /* ---------------- 拖拽上传 ---------------- */
  var dragDepth = 0;

  window.addEventListener('dragenter', function (event) {
    if (!event.dataTransfer || Array.prototype.indexOf.call(event.dataTransfer.types || [], 'Files') === -1) return;
    event.preventDefault();
    dragDepth++;
    if (dropzone) dropzone.hidden = false;
  });

  window.addEventListener('dragover', function (event) {
    if (!event.dataTransfer) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'copy';
  });

  window.addEventListener('dragleave', function (event) {
    if (!event.dataTransfer) return;
    dragDepth = Math.max(0, dragDepth - 1);
    if (dragDepth === 0 && dropzone) dropzone.hidden = true;
  });

  window.addEventListener('drop', function (event) {
    event.preventDefault();
    dragDepth = 0;
    if (dropzone) dropzone.hidden = true;
    if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files.length) {
      enqueue(event.dataTransfer.files);
    }
  });
})();
