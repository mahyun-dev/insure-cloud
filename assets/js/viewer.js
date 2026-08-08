/**
 * viewer.js — 파일 뷰어 (이미지, PDF, 기타)
 * 주민번호 마스킹 모드 지원
 */

const Viewer = (() => {
  let _currentFile = null;

  function init() {
    document.getElementById('viewer-close').addEventListener('click', close);
    document.getElementById('viewer-edit').addEventListener('click', edit);
    document.getElementById('viewer-download').addEventListener('click', download);
    document.getElementById('viewer-share').addEventListener('click', share);

    // 키보드 닫기
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape' && !document.getElementById('file-viewer').classList.contains('hidden')) {
        close();
      }
    });

    // 핀치 줌 (이미지)
    _setupPinchZoom();
  }

  function _canEditFile(file) {
    if (typeof file?.can_edit === 'boolean') return file.can_edit;
    return !+(file?.is_team || 0) || Utils.canManageTeam(Auth.getUser());
  }

  function open(file) {
    if (_shouldOpenExternally(file)) {
      _openExternally(file);
      _recordRecent(file);
      return;
    }

    _currentFile = file;
    const viewer   = document.getElementById('file-viewer');
    const titleEl  = document.getElementById('viewer-title');
    const bodyEl   = document.getElementById('viewer-body');
    const editBtn  = document.getElementById('viewer-edit');

    titleEl.textContent = file.name || file.original_name;
    bodyEl.innerHTML    = '<div style="color:white;text-align:center;padding:40px">로딩 중...</div>';

    viewer.classList.remove('hidden');
    document.body.style.overflow = 'hidden';

    // 최근 접근 기록 (로컬)
    _recordRecent(file);

    const mime = file.mime_type || '';
    const isTextFile = _isTextFile(file);
    const canEdit = _canEditFile(file);

    // 텍스트 파일은 즉시 편집 모드로 진입하므로 상단 수정 버튼은 숨김
    // 팀 공용 파일에 수정 권한이 없으면 수정 버튼 숨김
    editBtn.style.display = (isTextFile || !canEdit) ? 'none' : '';

    if (mime.startsWith('image/')) {
      _renderImage(file, bodyEl);
    } else if (mime === 'application/pdf') {
      _renderPdf(file, bodyEl);
    } else if (isTextFile) {
      if (canEdit) _renderTextEditor(file, bodyEl);
      else _renderText(file, bodyEl); // 읽기 전용
    } else {
      _renderUnsupported(file, bodyEl);
    }
  }

  function close() {
    document.getElementById('file-viewer').classList.add('hidden');
    document.getElementById('viewer-body').innerHTML = '';
    document.getElementById('viewer-edit').style.display = '';
    document.body.style.overflow = '';
    _currentFile = null;
  }

  function download() {
    if (!_currentFile) return;
    const a = document.createElement('a');
    a.href     = API.files.downloadUrl(_currentFile.id);
    a.download = _currentFile.original_name || _currentFile.name;
    a.target   = '_blank';
    a.rel      = 'noopener';
    a.click();
  }

  function share() {
    if (!_currentFile) return;
    _shareFile(_currentFile);
  }

  function edit() {
    if (!_currentFile) return;

    const typeOptions = ['보장분석표', '인적사항', '제안서', '청약서', '이미지', 'PDF', '기타'];
    const canEditText = _isTextFile(_currentFile);
    Utils.Modal.open(
      '파일 수정',
      `<div class="form-group">
         <label>파일 표시 이름</label>
         <input type="text" id="file-edit-name" maxlength="255" value="${Utils.escapeHtml(_currentFile.name || _currentFile.original_name || '')}" />
       </div>
       <div class="form-group">
         <label>파일 분류</label>
         <select id="file-edit-type" style="width:100%;padding:10px;border:1px solid var(--border);border-radius:var(--radius);background:var(--bg-subtle);color:var(--text)">
           ${typeOptions.map(t => `<option value="${t}" ${(_currentFile.file_type === t) ? 'selected' : ''}>${t}</option>`).join('')}
         </select>
       </div>
       <div class="form-group">
         <label>파일 교체 (선택)</label>
         <input type="file" id="file-edit-replace" />
         <p style="margin-top:6px;font-size:12px;color:var(--text-muted)">새 파일을 선택하면 기존 파일 내용을 교체합니다.</p>
       </div>
       ${canEditText ? `<div class="form-group">
         <label>텍스트 내용 수정</label>
         <textarea id="file-edit-content" rows="12" style="width:100%;padding:10px;border:1px solid var(--border);border-radius:var(--radius);background:var(--bg-subtle);color:var(--text);resize:vertical" placeholder="텍스트 내용을 입력하세요"></textarea>
         <p style="margin-top:6px;font-size:12px;color:var(--text-muted)">파일 교체를 선택하지 않으면 이 내용으로 저장됩니다.</p>
       </div>` : ''}`,
      `<button class="btn-secondary btn-full" id="file-edit-cancel">취소</button>
       <button class="btn-primary btn-full" id="file-edit-save">저장</button>`
    );

    if (canEditText) {
      fetch(API.files.previewUrl(_currentFile.id), {
        headers: { Authorization: `Bearer ${API.getAccessToken()}` }
      })
      .then(r => r.text())
      .then(text => {
        const ta = document.getElementById('file-edit-content');
        if (ta) ta.value = text;
      })
      .catch(() => {
        Utils.toast('기존 텍스트를 불러오지 못했습니다.', 'warn');
      });
    }

    document.getElementById('file-edit-cancel').onclick = () => Utils.Modal.close();
    document.getElementById('file-edit-save').onclick = async () => {
      const name = document.getElementById('file-edit-name').value.trim();
      const fileType = document.getElementById('file-edit-type').value;
      const replaceInput = document.getElementById('file-edit-replace');
      const newFile = replaceInput.files?.[0] || null;
      const contentEl = document.getElementById('file-edit-content');
      if (!name) {
        Utils.toast('파일 이름을 입력해주세요.', 'warn');
        return;
      }

      try {
        if (newFile) {
          const fd = new FormData();
          fd.append('file', newFile);
          fd.append('name', name);
          fd.append('file_type', fileType);
          await API.files.replace(_currentFile.id, fd);
        } else if (canEditText && contentEl) {
          await API.files.updateContent(_currentFile.id, {
            name,
            file_type: fileType,
            content: contentEl.value,
          });
        } else {
          await API.files.update(_currentFile.id, { name, file_type: fileType });
        }

        const refreshed = await API.files.get(_currentFile.id);
        if (refreshed?.data) {
          _currentFile = refreshed.data;
          document.getElementById('viewer-title').textContent = _currentFile.name || _currentFile.original_name;
        }

        Utils.Modal.close();
        Utils.toast('파일이 수정되었습니다.', 'success');

        try {
          FileManager.openFolder(FileManager.getCurrentFolderId());
        } catch {
          // ignore
        }
      } catch (e) {
        Utils.toast(e.message, 'error');
      }
    };
  }

  // ── 이미지 렌더 ─────────────────────────────────────────────────
  function _renderImage(file, bodyEl) {
    const url     = API.files.previewUrl(file.id);
    const masking = Utils.isMaskingEnabled();

    const wrapper = document.createElement('div');
    wrapper.style.cssText = 'width:100%;height:100%;display:flex;align-items:center;justify-content:center;overflow:hidden';

    const img = document.createElement('img');
    img.style.cssText  = 'max-width:100%;max-height:100%;object-fit:contain;touch-action:pinch-zoom';
    img.alt            = file.name;
    img.src            = url + `&t=${Date.now()}`;

    // 마스킹 모드: canvas 위에 오버레이
    if (masking) {
      img.style.filter = 'blur(0)'; // 원본 표시 후 RRN 영역만 blur하는 건 서버 처리 필요
    }

    img.onerror = () => {
      bodyEl.innerHTML = `<div class="viewer-no-preview">
        <div style="font-size:64px;margin-bottom:16px">🖼️</div>
        <p>이미지를 불러올 수 없습니다.</p>
        <button onclick="Viewer.download()" class="btn-primary" style="margin-top:16px">다운로드</button>
      </div>`;
    };

    // 이미지 로드 후 zoom 설정
    img.onload = () => { wrapper.dataset.naturalW = img.naturalWidth; };

    wrapper.appendChild(img);
    bodyEl.innerHTML = '';
    bodyEl.appendChild(wrapper);
  }

  // ── PDF 렌더 ─────────────────────────────────────────────────────
  function _renderPdf(file, bodyEl) {
    const url = API.files.previewUrl(file.id);

    // 모바일 — iframe으로 시도, 실패시 다운로드 유도
    const isMobile = /iPhone|iPad|Android/i.test(navigator.userAgent);

    if (isMobile) {
      // Google Drive PDF 뷰어 (인터넷 환경)
      // 또는 직접 iframe
      bodyEl.innerHTML = `
        <div style="width:100%;height:100%;display:flex;flex-direction:column">
          <iframe src="${url}" style="flex:1;border:none;background:white"
                  allow="fullscreen"
                  onerror="this.style.display='none';document.getElementById('pdf-fallback').style.display='flex'">
          </iframe>
          <div id="pdf-fallback" class="viewer-no-preview" style="display:none">
            <div style="font-size:64px;margin-bottom:16px">📄</div>
            <p>이 기기에서는 PDF를 직접 미리볼 수 없습니다.</p>
            <button onclick="Viewer.download()" class="btn-primary" style="margin-top:16px">다운로드해서 열기</button>
          </div>
        </div>`;
    } else {
      bodyEl.innerHTML = `
        <iframe src="${url}" style="width:100%;height:100%;border:none;background:white"></iframe>`;
    }
  }

  // ── 텍스트 렌더 ─────────────────────────────────────────────────
  function _renderText(file, bodyEl) {
    fetch(API.files.previewUrl(file.id), {
      headers: { Authorization: `Bearer ${API.getAccessToken()}` }
    })
    .then(r => r.text())
    .then(text => {
      // 마스킹
      if (Utils.isMaskingEnabled()) {
        text = Utils.maskRRN(text);
        text = Utils.maskPhone(text);
      }
      bodyEl.innerHTML = `
        <pre style="color:white;padding:20px;white-space:pre-wrap;word-break:break-word;font-size:13px;overflow:auto;width:100%;height:100%">${Utils.escapeHtml(text)}</pre>`;
    })
    .catch(() => _renderUnsupported(file, bodyEl));
  }

  function _renderTextEditor(file, bodyEl) {
    bodyEl.innerHTML = `
      <div style="height:100%;display:flex;flex-direction:column;gap:10px;padding:12px;box-sizing:border-box">
        <textarea id="viewer-text-editor" style="flex:1;width:100%;padding:12px;border:1px solid var(--border);border-radius:var(--radius);background:#0b0f14;color:#f6f7fb;resize:none;font-family:ui-monospace, SFMono-Regular, Menlo, monospace;font-size:13px;line-height:1.55" placeholder="텍스트를 불러오는 중..."></textarea>
        <div style="display:flex;gap:10px;justify-content:flex-end">
          <button id="viewer-text-reload" class="btn-secondary">다시 불러오기</button>
          <button id="viewer-text-save" class="btn-primary">저장</button>
        </div>
      </div>`;

    const textarea = document.getElementById('viewer-text-editor');
    const reloadBtn = document.getElementById('viewer-text-reload');
    const saveBtn = document.getElementById('viewer-text-save');

    const loadText = async () => {
      textarea.disabled = true;
      try {
        const res = await fetch(API.files.previewUrl(file.id), {
          headers: { Authorization: `Bearer ${API.getAccessToken()}` }
        });
        const text = await res.text();
        textarea.value = text;
      } catch {
        Utils.toast('텍스트를 불러오지 못했습니다.', 'error');
      } finally {
        textarea.disabled = false;
      }
    };

    const saveText = async () => {
      saveBtn.disabled = true;
      try {
        await API.files.updateContent(file.id, {
          name: file.name || file.original_name,
          file_type: file.file_type || '기타',
          content: textarea.value,
        });
        Utils.toast('텍스트가 저장되었습니다.', 'success');

        const refreshed = await API.files.get(file.id);
        if (refreshed?.data) {
          _currentFile = refreshed.data;
          document.getElementById('viewer-title').textContent = _currentFile.name || _currentFile.original_name;
        }

        try {
          FileManager.openFolder(FileManager.getCurrentFolderId());
        } catch {
          // ignore
        }
      } catch (e) {
        Utils.toast(e.message, 'error');
      } finally {
        saveBtn.disabled = false;
      }
    };

    reloadBtn.onclick = loadText;
    saveBtn.onclick = saveText;
    loadText();
  }

  // ── 미지원 파일 ─────────────────────────────────────────────────
  function _renderUnsupported(file, bodyEl) {
    const icon = Utils.fileIcon(file.mime_type, file.file_type);
    bodyEl.innerHTML = `
      <div class="viewer-no-preview">
        <div style="font-size:80px;margin-bottom:20px">${icon}</div>
        <p style="font-size:16px;font-weight:600;margin-bottom:8px">${Utils.escapeHtml(file.original_name || file.name)}</p>
        <p style="font-size:13px;opacity:.7;margin-bottom:24px">${Utils.formatBytes(file.size)}</p>
        <button onclick="Viewer.download()" class="btn-primary">⬇ 다운로드</button>
      </div>`;
  }

  // ── 공유 UI ─────────────────────────────────────────────────────
  function _shareFile(file) {
    Utils.Modal.open(
      '파일 공유',
      `<div class="form-group">
         <label>공유 기간</label>
         <select id="share-expires" style="width:100%;padding:10px;border:1px solid var(--border);border-radius:var(--radius);background:var(--bg-subtle);color:var(--text)">
           <option value="1">1일</option>
           <option value="7" selected>7일</option>
           <option value="30">30일</option>
           <option value="0">무기한</option>
         </select>
       </div>
       <div class="form-group">
         <label>비밀번호 (선택)</label>
         <input type="password" id="share-pw-input" placeholder="공유 링크 비밀번호" />
       </div>`,
      `<button class="btn-secondary btn-full" id="share-cancel">취소</button>
       <button class="btn-primary btn-full" id="share-create">링크 생성</button>`
    );

    document.getElementById('share-cancel').onclick = () => Utils.Modal.close();
    document.getElementById('share-create').onclick = async () => {
      const expiresIn = +document.getElementById('share-expires').value;
      const pw        = document.getElementById('share-pw-input').value;

      try {
        const res = await API.shares.create({ file_id: file.id, expires_in: expiresIn, password: pw || undefined });
        const url = res.data?.url;
        Utils.Modal.close();

        Utils.Modal.open('공유 링크',
          `<p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">아래 링크를 공유하세요.</p>
           <div style="background:var(--bg-subtle);padding:12px;border-radius:var(--radius);word-break:break-all;font-size:12px;font-family:monospace;margin-bottom:12px">${Utils.escapeHtml(url)}</div>
           ${res.data?.expires_at ? `<p style="font-size:12px;color:var(--text-muted)">만료: ${Utils.formatDateFull(res.data.expires_at)}</p>` : ''}`,
          `<button class="btn-primary btn-full" id="share-copy">🔗 링크 복사</button>
           <button class="btn-secondary btn-full" id="share-sys">📤 공유하기</button>`
        );
        document.getElementById('share-copy').onclick = () => Utils.copyToClipboard(url);
        document.getElementById('share-sys').onclick  = () => Utils.shareViaSystem(url, file.name);

      } catch (e) { Utils.toast(e.message, 'error'); }
    };
  }

  // ── 핀치 줌 ─────────────────────────────────────────────────────
  function _setupPinchZoom() {
    const bodyEl = document.getElementById('viewer-body');
    let scale = 1, lastScale = 1, startDist = 0;

    bodyEl.addEventListener('touchstart', e => {
      if (e.touches.length === 2) {
        startDist  = _dist(e.touches[0], e.touches[1]);
        lastScale  = scale;
      }
    }, { passive: true });

    bodyEl.addEventListener('touchmove', e => {
      if (e.touches.length === 2) {
        const d   = _dist(e.touches[0], e.touches[1]);
        scale     = Math.min(5, Math.max(0.5, lastScale * (d / startDist)));
        const img = bodyEl.querySelector('img');
        if (img) img.style.transform = `scale(${scale})`;
      }
    }, { passive: true });

    bodyEl.addEventListener('dblclick', () => {
      const img = bodyEl.querySelector('img');
      if (img) {
        scale = scale === 1 ? 2 : 1;
        img.style.transform = `scale(${scale})`;
        img.style.transition = 'transform .3s';
        setTimeout(() => { img.style.transition = ''; }, 300);
      }
    });
  }

  function _dist(t1, t2) {
    return Math.hypot(t1.clientX - t2.clientX, t1.clientY - t2.clientY);
  }

  // ── 최근 열람 기록 ──────────────────────────────────────────────
  function _recordRecent(file) {
    try {
      const key   = 'recent_files';
      let recent  = JSON.parse(localStorage.getItem(key) || '[]');
      recent      = recent.filter(r => r.id !== file.id);
      recent.unshift({ id: file.id, name: file.name, mime_type: file.mime_type, file_type: file.file_type, size: file.size, updated_at: file.updated_at });
      recent      = recent.slice(0, 20);
      localStorage.setItem(key, JSON.stringify(recent));
    } catch { /* ignore */ }
  }


  function _getFileExt(file) {
    const source = file?.original_name || file?.name || '';
    const m = String(source).match(/\.([^.]+)$/);
    return m ? m[1].toLowerCase() : '';
  }

  function _isTextFile(file) {
    const mime = String(file?.mime_type || '').toLowerCase();
    const ext = _getFileExt(file);
    return mime.startsWith('text/') || ['txt', 'csv', 'md', 'log', 'json', 'xml'].includes(ext);
  }

  function _shouldOpenExternally(file) {
    const mime = String(file?.mime_type || '').toLowerCase();
    const ext = _getFileExt(file);
    const externalExt = ['pdf', 'xls', 'xlsx', 'ppt', 'pptx', 'doc', 'docx', 'm4a'];
    const officeMime = [
      'application/pdf',
      'application/vnd.ms-excel',
      'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      'application/vnd.ms-powerpoint',
      'application/vnd.openxmlformats-officedocument.presentationml.presentation',
      'application/msword',
      'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    return externalExt.includes(ext)
      || officeMime.includes(mime)
      || mime.startsWith('audio/');
  }

  function _openExternally(file) {
    const url = API.files.downloadUrl(file.id);
    const opened = window.open(url, '_blank', 'noopener');
    if (!opened) {
      window.location.href = url;
    }
    Utils.toast('외부 앱으로 파일을 엽니다.', 'info');
  }

  return { init, open, close, download, openExternal: _openExternally };
})();
