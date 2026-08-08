/**
 * filemanager.js — 폴더/파일 렌더링, 업로드, 이동, 삭제
 */

const FileManager = (() => {
  let _currentFolderId = null;
  let _currentPage     = 1;
  let _totalPages      = 1;
  let _viewMode        = localStorage.getItem('viewMode') || 'grid';
  let _typeFilter      = '';
  let _sortVal         = 'updated_at|desc';
  let _selectedIds     = new Set();
  let _swipedCard      = null;
  let _currentIsTeam   = false;  // 현재 폴더가 팀 공용인지
  let _canEditCurrent  = true;   // 현재 폴더에 쓰기 권한이 있는지
  let _uploadCtx       = null;   // 파일 선택기 컨텍스트 { team, onDone }

  // ── 뷰 초기화 ───────────────────────────────────────────────────
  function init() {
    _setupViewToggle();
    _setupFilterSort();
    _setupSelectionToolbar();
    _setupFileInput();
    _setupContextMenuDismiss();
    Utils.setupDragDrop(files => {
      if (!_canEditCurrent) {
        Utils.toast('이 공용 폴더에 업로드하려면 지사장 이상 직급이 필요합니다.', 'warn');
        return;
      }
      const hasFolderPath = files.some(f => typeof f.webkitRelativePath === 'string' && f.webkitRelativePath.includes('/'));
      if (hasFolderPath) uploadFolderFiles(files, getActionFolderId());
      else uploadFiles(files, getActionFolderId());
    });
  }

  // ── 폴더 열기 ───────────────────────────────────────────────────
  async function openFolder(folderId = null, page = 1) {
    _currentFolderId = folderId;
    _currentPage     = page;
    _selectedIds.clear();
    _updateSelectionUI();
    _showView('files');

    const container = document.getElementById('files-container');
    const grid      = document.getElementById('files-grid');
    const subSec    = document.getElementById('subfolders-section');
    const emptyEl   = document.getElementById('files-empty');

    grid.innerHTML   = Utils.skeletonCards(6);
    subSec.innerHTML = '';
    emptyEl.classList.add('hidden');

    try {
      const [sortCol, sortDir] = _sortVal.split('|');
      const params = { page, per_page: 30, sort: sortCol, dir: sortDir };
      if (_typeFilter) params.type = _typeFilter;

      let data;
      if (folderId) {
        const res = await API.folderDetail(folderId, params);
        data = res.data;
        _currentIsTeam  = !!+(data.folder?.is_team || 0);
        _canEditCurrent = data.can_edit !== undefined ? !!data.can_edit : true;
        _renderBreadcrumb(data.breadcrumb, _currentIsTeam);
        _renderTeamBanner(_currentIsTeam, _canEditCurrent);
        _renderNotes(data.notes);
        _renderSubFolders(data.subfolders);
        _renderFiles(data.files, false);
        _totalPages = data.pages || 1;
      } else {
        // 루트: 폴더 목록 + 파일
        _currentIsTeam  = false;
        _canEditCurrent = true;
        const [foldersRes, filesRes] = await Promise.all([
          API.folders.list({ parent_id: '' }),
          API.files.list({ ...params, folder_id: '' }),
        ]);
        _renderBreadcrumb([], false);
        _renderTeamBanner(false, true);
        _renderSubFolders(foldersRes.data || []);
        _renderFiles(filesRes.data?.files || [], false);
        _totalPages = filesRes.data?.pages || 1;
      }

      _renderPagination();

      const hasContent = (document.getElementById('subfolders-section').innerHTML.trim() ||
                          document.getElementById('files-grid').querySelector('.file-card'));
      if (!hasContent) emptyEl.classList.remove('hidden');

    } catch (err) {
      grid.innerHTML = `<p style="color:var(--red-500);padding:20px">${Utils.escapeHtml(err.message)}</p>`;
    }
  }

  // ── 팀 공용 배너 ────────────────────────────────────────────────
  function _renderTeamBanner(isTeam, canEdit) {
    document.getElementById('team-folder-banner')?.remove();
    if (!isTeam) return;
    const subSec = document.getElementById('subfolders-section');
    const banner = document.createElement('div');
    banner.id = 'team-folder-banner';
    banner.className = 'team-banner';
    banner.innerHTML = canEdit
      ? '👥 <strong>팀 공용 폴더</strong> — 팀 전체에게 공유됩니다. 수정 권한이 있습니다.'
      : '👥 <strong>팀 공용 폴더</strong> — 열람/다운로드만 가능합니다. (수정은 지사장 이상)';
    subSec.parentElement.insertBefore(banner, subSec);
  }

  // ── 폴더 렌더링 ─────────────────────────────────────────────────
  function _renderSubFolders(folders) {
    const sec = document.getElementById('subfolders-section');
    if (!folders?.length) { sec.innerHTML = ''; return; }

    sec.innerHTML = `
      <p class="section-label">폴더 (${folders.length})</p>
      <div class="subfolders-grid">
        ${folders.map(f => `
          <div class="subfolder-card" data-folder-id="${f.id}"
               style="border-left:3px solid ${Utils.escapeHtml(f.color || '#4F81C7')}">
            <span class="subfolder-icon">${f.is_customer_folder ? '👤' : '📁'}</span>
            <div style="min-width:0">
              <div class="subfolder-name">${Utils.escapeHtml(f.name)}</div>
              <div class="subfolder-count">${f.file_count ?? 0}개 파일</div>
            </div>
            ${f.is_starred ? '<span style="margin-left:auto;color:var(--yellow-400)">⭐</span>' : ''}
          </div>`).join('')}
      </div>`;

    sec.querySelectorAll('.subfolder-card').forEach(card => {
      card.addEventListener('click', () => openFolder(+card.dataset.folderId));
      // 길게 누르면 컨텍스트 메뉴
      _addLongPress(card, () => _showFolderContextMenu(+card.dataset.folderId, folders.find(f => f.id == card.dataset.folderId)));
    });
  }

  // ── 파일 렌더링 ─────────────────────────────────────────────────
  function _renderFiles(files, append = false) {
    const grid = document.getElementById('files-grid');

    let inner = grid.querySelector('.files-grid-inner');
    if (!inner || !append) {
      grid.innerHTML = files.length ? '' : '';
      if (!files.length && !append) return;
      inner = document.createElement('div');
      inner.className = 'files-grid-inner';
      grid.appendChild(inner);
    }

    files.forEach(file => {
      const card = _createFileCard(file);
      inner.appendChild(card);
    });
  }

  function _fileWritable(file) {
    return !+(file.is_team || 0) || Utils.canManageTeam(Auth.getUser());
  }

  function _createFileCard(file) {
    const card = document.createElement('div');
    card.className  = 'file-card';
    card.dataset.id = file.id;

    const isImage   = file.mime_type?.startsWith('image/');
    const thumbUrl  = isImage ? API.files.thumbUrl(file.id) : null;
    const icon      = Utils.fileIcon(file.mime_type, file.file_type);
    const typeBg    = Utils.fileTypeColor(file.file_type);
    const canWrite  = _fileWritable(file);

    card.innerHTML = `
      <div class="file-card-thumb">
        ${thumbUrl
          ? `<img src="${thumbUrl}" alt="${Utils.escapeHtml(file.name)}" loading="lazy" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'" /><span style="display:none;font-size:32px">${icon}</span>`
          : `<span>${icon}</span>`}
      </div>
      <div class="file-card-info">
        <div class="file-card-name">${Utils.escapeHtml(file.name)}</div>
        <div class="file-card-meta">${Utils.formatBytes(file.size)} · ${Utils.formatDate(file.updated_at)}</div>
      </div>
      ${file.is_starred ? '<span class="file-card-star">⭐</span>' : ''}
      <span class="file-card-type-badge" style="background:${typeBg}">${Utils.escapeHtml(file.file_type)}</span>
      <div class="file-card-swipe-actions">
        <button class="swipe-action swipe-share" data-action="share">🔗<span>공유</span></button>
        <button class="swipe-action swipe-star"  data-action="star">⭐<span>즐겨찾기</span></button>
        ${canWrite ? '<button class="swipe-action swipe-delete" data-action="delete">🗑<span>삭제</span></button>' : ''}
      </div>`;

    // 클릭 → 뷰어
    card.addEventListener('click', e => {
      if (_swipedCard === card) { _closeSwiped(); return; }
      if (e.target.closest('.swipe-action')) return;
      if (_selectedIds.size > 0) { _toggleSelect(card, file.id); return; }
      Viewer.open(file);
    });

    // 우클릭 (데스크톱) → 커서 위치 컨텍스트 메뉴
    card.addEventListener('contextmenu', e => {
      e.preventDefault();
      _showFileContextMenu(file, card, e.clientX, e.clientY);
    });

    // 길게 누르기 (모바일) → 컨텍스트 메뉴 (바텀시트)
    let pressTimer;
    card.addEventListener('touchstart', () => {
      pressTimer = setTimeout(() => _showFileContextMenu(file, card), 550);
    }, { passive: true });
    card.addEventListener('touchend',  () => clearTimeout(pressTimer), { passive: true });
    card.addEventListener('touchmove', () => clearTimeout(pressTimer), { passive: true });

    // 스와이프 (왼쪽)
    Utils.addSwipe(card, () => {
      if (_swipedCard && _swipedCard !== card) _closeSwiped();
      card.classList.add('swiped');
      _swipedCard = card;
    });

    // 스와이프 액션 버튼
    card.querySelectorAll('.swipe-action').forEach(btn => {
      btn.addEventListener('click', e => {
        e.stopPropagation();
        _closeSwiped();
        const action = btn.dataset.action;
        if (action === 'share')  _shareFile(file);
        if (action === 'star')   _starFile(file, card);
        if (action === 'delete') _deleteFile(file.id, file.name);
      });
    });

    return card;
  }

  // ── 파일 컨텍스트 메뉴 (탐색기 스타일) ──────────────────────────
  function _fileMenuItems(file, card) {
    const canWrite = _fileWritable(file);
    const items = [
      { icon: '📂', label: '열기', run: () => Viewer.open(file) },
      { icon: '⬇️', label: '다운로드 / 앱으로 열기', run: () => Viewer.openExternal(file) },
    ];
    if (canWrite) {
      items.push({ icon: '✏️', label: '이름 변경', run: () => _renameFile(file) });
      items.push({ icon: '🏷️', label: '분류 변경', run: () => _changeFileType(file) });
      items.push({ icon: '📦', label: '이동', run: () => _showMoveDialog([file.id]) });
    }
    items.push({ icon: file.is_starred ? '★' : '⭐', label: file.is_starred ? '즐겨찾기 해제' : '즐겨찾기 추가', run: () => _starFile(file, card) });
    items.push({ icon: '🔗', label: '공유 링크', run: () => _shareFile(file) });
    items.push({ icon: '☑️', label: '선택', run: () => _toggleSelect(card, file.id) });
    if (canWrite) {
      items.push({ icon: '🗑', label: '삭제', danger: true, run: () => _deleteFile(file.id, file.name) });
    }
    return items;
  }

  function _showFileContextMenu(file, card, x = null, y = null) {
    const items = _fileMenuItems(file, card);

    // 데스크톱: 커서 위치에 플로팅 메뉴
    if (x !== null && window.matchMedia('(pointer: fine)').matches) {
      const menu = document.getElementById('context-menu');
      menu.innerHTML = items.map((it, i) =>
        `<button class="context-menu-item${it.danger ? ' danger' : ''}" data-idx="${i}">
           <span class="cm-icon">${it.icon}</span>${Utils.escapeHtml(it.label)}
         </button>`).join('');
      menu.classList.remove('hidden');

      // 화면 밖으로 나가지 않게 보정
      const rect = menu.getBoundingClientRect();
      const px = Math.min(x, window.innerWidth  - rect.width  - 8);
      const py = Math.min(y, window.innerHeight - rect.height - 8);
      menu.style.left = Math.max(8, px) + 'px';
      menu.style.top  = Math.max(8, py) + 'px';

      menu.querySelectorAll('.context-menu-item').forEach(btn => {
        btn.addEventListener('click', () => {
          _hideContextMenu();
          items[+btn.dataset.idx].run();
        });
      });
      return;
    }

    // 모바일: 바텀시트 모달
    Utils.Modal.open(
      Utils.escapeHtml(file.name),
      `<div class="sheet-menu">
         ${items.map((it, i) =>
           `<button class="sheet-menu-item${it.danger ? ' danger' : ''}" data-idx="${i}">
              <span class="cm-icon">${it.icon}</span>${Utils.escapeHtml(it.label)}
            </button>`).join('')}
       </div>`,
      ''
    );
    document.querySelectorAll('.sheet-menu-item').forEach(btn => {
      btn.addEventListener('click', () => {
        Utils.Modal.close();
        items[+btn.dataset.idx].run();
      });
    });
  }

  function _hideContextMenu() {
    document.getElementById('context-menu')?.classList.add('hidden');
  }

  function _setupContextMenuDismiss() {
    document.addEventListener('click', e => {
      if (!e.target.closest('#context-menu')) _hideContextMenu();
    });
    document.addEventListener('scroll', _hideContextMenu, true);
    window.addEventListener('resize', _hideContextMenu);
    document.addEventListener('keydown', e => { if (e.key === 'Escape') _hideContextMenu(); });
  }

  // ── 이름 변경 / 분류 변경 ───────────────────────────────────────
  function _renameFile(file) {
    Utils.Modal.prompt('이름 변경', '새 이름 입력', async newName => {
      try {
        await API.files.update(file.id, { name: newName });
        Utils.toast('이름이 변경되었습니다.', 'success');
        openFolder(_currentFolderId, _currentPage);
      } catch (e) { Utils.toast(e.message, 'error'); }
    }, file.name);
  }

  function _changeFileType(file) {
    const types = ['보장분석표', '인적사항', '제안서', '청약서', '이미지', 'PDF', '기타'];
    Utils.Modal.open('분류 변경',
      `<div class="sheet-menu">
         ${types.map(t => `<button class="sheet-menu-item${file.file_type === t ? ' active' : ''}" data-type="${t}">
            <span class="cm-icon">${Utils.fileIcon(null, t)}</span>${t}
          </button>`).join('')}
       </div>`,
      ''
    );
    document.querySelectorAll('[data-type]').forEach(btn => {
      btn.addEventListener('click', async () => {
        Utils.Modal.close();
        try {
          await API.files.update(file.id, { file_type: btn.dataset.type });
          Utils.toast('분류가 변경되었습니다.', 'success');
          openFolder(_currentFolderId, _currentPage);
        } catch (e) { Utils.toast(e.message, 'error'); }
      });
    });
  }

  function _closeSwiped() {
    if (_swipedCard) { _swipedCard.classList.remove('swiped'); _swipedCard = null; }
  }

  // ── 브레드크럼 ─────────────────────────────────────────────────
  function _renderBreadcrumb(breadcrumb, isTeam = false) {
    const el = document.getElementById('breadcrumb');
    let html = isTeam
      ? `<span class="breadcrumb-home" data-lib-home="1">👥 팀 자료실</span>`
      : `<span class="breadcrumb-home" data-folder-id="">🏠 홈</span>`;
    if (breadcrumb?.length) {
      breadcrumb.forEach((item, i) => {
        const isCurrent = i === breadcrumb.length - 1;
        html += `<span class="breadcrumb-sep">›</span>
                 <span class="breadcrumb-item ${isCurrent ? 'current' : ''}"
                       data-folder-id="${item.id}">${Utils.escapeHtml(item.name)}</span>`;
      });
    }
    el.innerHTML = html;
    el.querySelectorAll('[data-folder-id]').forEach(span => {
      span.addEventListener('click', () => {
        const id = span.dataset.folderId;
        openFolder(id ? +id : null);
      });
    });
    el.querySelector('[data-lib-home]')?.addEventListener('click', () => {
      document.querySelector('.nav-btn[data-view="library"]')?.click();
    });
  }

  // ── 메모 렌더링 ─────────────────────────────────────────────────
  function _renderNotes(notes) {
    const subSec = document.getElementById('subfolders-section');
    if (!notes?.length) return;

    const pinnedNotes = notes.filter(n => n.is_pinned);
    if (!pinnedNotes.length) return;

    const noteDiv = document.createElement('div');
    noteDiv.style.marginBottom = '16px';
    noteDiv.innerHTML = pinnedNotes.map(n => `
      <div class="note-card" style="background:${Utils.escapeHtml(n.color)}">
        <span class="note-pin">📌</span>
        <div>${Utils.escapeHtml(n.content)}</div>
        <div class="note-time">${Utils.formatDate(n.updated_at)}</div>
      </div>`).join('');
    subSec.prepend(noteDiv);
  }

  // ── 페이지네이션 ────────────────────────────────────────────────
  function _renderPagination() {
    const el = document.getElementById('files-pagination');
    if (_totalPages <= 1) { el.innerHTML = ''; return; }

    let btns = '';
    // 이전
    btns += `<button class="page-btn" data-page="${_currentPage - 1}" ${_currentPage <= 1 ? 'disabled' : ''}>‹</button>`;
    // 페이지 번호
    const start = Math.max(1, _currentPage - 2);
    const end   = Math.min(_totalPages, _currentPage + 2);
    if (start > 1) btns += `<button class="page-btn" data-page="1">1</button>${start > 2 ? '<span class="page-btn" style="pointer-events:none">…</span>' : ''}`;
    for (let i = start; i <= end; i++) {
      btns += `<button class="page-btn${i === _currentPage ? ' active' : ''}" data-page="${i}">${i}</button>`;
    }
    if (end < _totalPages) btns += `${end < _totalPages - 1 ? '<span class="page-btn" style="pointer-events:none">…</span>' : ''}<button class="page-btn" data-page="${_totalPages}">${_totalPages}</button>`;
    // 다음
    btns += `<button class="page-btn" data-page="${_currentPage + 1}" ${_currentPage >= _totalPages ? 'disabled' : ''}>›</button>`;

    el.innerHTML = btns;
    el.querySelectorAll('button[data-page]').forEach(btn => {
      if (!btn.disabled) {
        btn.addEventListener('click', () => openFolder(_currentFolderId, +btn.dataset.page));
      }
    });
  }

  // ── 다중 선택 ──────────────────────────────────────────────────
  function _toggleSelect(card, id) {
    if (_selectedIds.has(id)) { _selectedIds.delete(id); card.classList.remove('selected'); }
    else                       { _selectedIds.add(id);   card.classList.add('selected'); }
    _updateSelectionUI();
  }

  function _updateSelectionUI() {
    const toolbar = document.getElementById('selection-toolbar');
    const count   = _selectedIds.size;
    if (count > 0) {
      toolbar.classList.remove('hidden');
      document.getElementById('selection-count').textContent = `${count}개 선택됨`;
    } else {
      toolbar.classList.add('hidden');
    }
  }

  function _setupSelectionToolbar() {
    document.getElementById('sel-cancel').addEventListener('click', () => {
      _selectedIds.clear();
      document.querySelectorAll('.file-card.selected').forEach(c => c.classList.remove('selected'));
      _updateSelectionUI();
    });

    document.getElementById('sel-delete').addEventListener('click', () => {
      if (!_selectedIds.size) return;
      Utils.Modal.confirm(
        `선택한 ${_selectedIds.size}개 파일을 휴지통으로 이동할까요?`,
        async () => {
          try {
            await API.files.bulk({ operation: 'delete', file_ids: [..._selectedIds] });
            Utils.toast(`${_selectedIds.size}개 파일이 삭제되었습니다.`, 'success');
            _selectedIds.clear();
            openFolder(_currentFolderId, _currentPage);
          } catch (e) { Utils.toast(e.message, 'error'); }
        }, '삭제', true
      );
    });

    document.getElementById('sel-move').addEventListener('click', () => _showMoveDialog());
    document.getElementById('sel-star').addEventListener('click', async () => {
      try {
        await API.files.bulk({ operation: 'star', file_ids: [..._selectedIds] });
        Utils.toast('즐겨찾기에 추가되었습니다.', 'success');
        _selectedIds.clear();
        openFolder(_currentFolderId, _currentPage);
      } catch (e) { Utils.toast(e.message, 'error'); }
    });
  }

  // ── 파일 업로드 ─────────────────────────────────────────────────
  async function uploadFiles(files, folderId = null, opts = {}) {
    if (!files.length) return;
    const isTeam = !!opts.team || (_currentIsTeam && folderId === _currentFolderId);

    // 업로드 진행 UI
    const progressBox = document.createElement('div');
    progressBox.className = 'upload-progress';
    progressBox.innerHTML = `<div class="upload-progress-header">📤 업로드 중 (0/${files.length})</div>
      <div id="upload-items"></div>`;
    document.body.appendChild(progressBox);
    const itemsEl  = progressBox.querySelector('#upload-items');
    const headerEl = progressBox.querySelector('.upload-progress-header');

    let done = 0;
    for (const file of files) {
      const itemEl = document.createElement('div');
      itemEl.className = 'upload-progress-item';
      itemEl.innerHTML = `<div class="upload-progress-name">${Utils.escapeHtml(file.name)}</div>
        <div class="upload-progress-bar-wrap"><div class="upload-progress-bar" style="width:0%"></div></div>`;
      itemsEl.appendChild(itemEl);
      const bar = itemEl.querySelector('.upload-progress-bar');

      try {
        const fd = new FormData();
        fd.append('file', file);
        if (folderId) fd.append('folder_id', folderId);
        if (isTeam)   fd.append('is_team', '1');

        await API.files.upload(fd, pct => { bar.style.width = pct + '%'; });
        bar.style.background = '#22C55E';
        done++;
        headerEl.textContent = `📤 업로드 중 (${done}/${files.length})`;
      } catch (err) {
        bar.style.background = '#EF4444';
        Utils.toast(`${file.name}: ${err.message}`, 'error');
      }
    }

    setTimeout(() => progressBox.remove(), 2000);
    Utils.toast(`${done}개 파일 업로드 완료`, 'success');
    if (typeof opts.onDone === 'function') opts.onDone();
    else openFolder(folderId, _currentPage);

    // 대시보드 스탯 갱신
    window.dispatchEvent(new Event('stats:refresh'));
  }
  async function uploadFolderFiles(files, baseFolderId = null) {
    if (!files.length) return;

    const progressBox = document.createElement('div');
    progressBox.className = 'upload-progress';
    progressBox.innerHTML = `<div class="upload-progress-header">📁 폴더 업로드 준비 중...</div>
      <div id="upload-items"></div>`;
    document.body.appendChild(progressBox);

    const itemsEl = progressBox.querySelector('#upload-items');
    const headerEl = progressBox.querySelector('.upload-progress-header');
    const folderCache = new Map();

    const ensureFolder = async (name, parentId) => {
      const key = `${parentId ?? ''}::${name}`;
      if (folderCache.has(key)) return folderCache.get(key);

      const listRes = await API.folders.list({ parent_id: parentId ?? '' });
      const exists = (listRes?.data || []).find(f => !f.is_customer_folder && f.name === name);
      if (exists) {
        folderCache.set(key, exists.id);
        return exists.id;
      }

      const created = await API.folders.create({ name, parent_id: parentId, color: '#4F81C7' });
      const createdId = created?.data?.id;
      folderCache.set(key, createdId);
      return createdId;
    };

    let done = 0;
    const targetFiles = files.filter(f => f && f.name && f.size >= 0);
    headerEl.textContent = `📁 폴더 업로드 중 (0/${targetFiles.length})`;

    for (const file of targetFiles) {
      const relPath = (file.webkitRelativePath || file.name || '').replace(/^\/+/, '');
      const parts = relPath.split('/').filter(Boolean);
      const folderParts = parts.length > 1 ? parts.slice(0, -1) : [];

      let targetFolderId = baseFolderId;
      for (const seg of folderParts) {
        targetFolderId = await ensureFolder(seg, targetFolderId);
      }

      const itemEl = document.createElement('div');
      itemEl.className = 'upload-progress-item';
      itemEl.innerHTML = `<div class="upload-progress-name">${Utils.escapeHtml(relPath)}</div>
        <div class="upload-progress-bar-wrap"><div class="upload-progress-bar" style="width:0%"></div></div>`;
      itemsEl.appendChild(itemEl);
      const bar = itemEl.querySelector('.upload-progress-bar');

      try {
        const fd = new FormData();
        fd.append('file', file);
        if (targetFolderId) fd.append('folder_id', targetFolderId);
        await API.files.upload(fd, pct => { bar.style.width = pct + '%'; });
        bar.style.background = '#22C55E';
        done++;
        headerEl.textContent = `📁 폴더 업로드 중 (${done}/${targetFiles.length})`;
      } catch (err) {
        bar.style.background = '#EF4444';
        Utils.toast(`${file.name}: ${err.message}`, 'error');
      }
    }

    setTimeout(() => progressBox.remove(), 2000);
    Utils.toast(`${done}개 파일 업로드 완료`, 'success');
    openFolder(baseFolderId, _currentPage);
    window.dispatchEvent(new Event('stats:refresh'));
  }


  // ── 파일 삭제 ───────────────────────────────────────────────────
  function _deleteFile(id, name) {
    Utils.Modal.confirm(
      `'${name}'을(를) 휴지통으로 이동할까요?`,
      async () => {
        try {
          await API.files.delete(id);
          Utils.toast('파일이 삭제되었습니다.', 'success');
          openFolder(_currentFolderId, _currentPage);
          window.dispatchEvent(new Event('stats:refresh'));
        } catch (e) { Utils.toast(e.message, 'error'); }
      }, '삭제', true
    );
  }

  // ── 파일 즐겨찾기 ───────────────────────────────────────────────
  async function _starFile(file, card) {
    try {
      const res = await API.files.star(file.id);
      const starred = res.data?.is_starred;
      const starEl  = card.querySelector('.file-card-star');
      if (starred) {
        if (!starEl) card.insertAdjacentHTML('beforeend', '<span class="file-card-star">⭐</span>');
      } else {
        starEl?.remove();
      }
      Utils.toast(starred ? '즐겨찾기 추가' : '즐겨찾기 해제', 'success');
    } catch (e) { Utils.toast(e.message, 'error'); }
  }

  // ── 파일 공유 ───────────────────────────────────────────────────
  function _shareFile(file) {
    Utils.Modal.open(
      '파일 공유',
      `<div class="form-group">
         <label>공유 기간</label>
         <select id="share-expires" class="form-control" style="width:100%;padding:10px;border:1px solid var(--border);border-radius:var(--radius);background:var(--bg-subtle);color:var(--text)">
           <option value="1">1일</option>
           <option value="3">3일</option>
           <option value="7" selected>7일</option>
           <option value="30">30일</option>
           <option value="0">무기한</option>
         </select>
       </div>
       <div class="form-group">
         <label>비밀번호 (선택)</label>
         <input type="password" id="share-password" placeholder="공유 링크 비밀번호" />
       </div>`,
      `<button class="btn-secondary btn-full" id="share-cancel-btn">취소</button>
       <button class="btn-primary btn-full" id="share-ok-btn">링크 생성</button>`
    );

    document.getElementById('share-cancel-btn').onclick = () => Utils.Modal.close();
    document.getElementById('share-ok-btn').onclick = async () => {
      const expiresIn = +document.getElementById('share-expires').value;
      const password  = document.getElementById('share-password').value;

      try {
        const res = await API.shares.create({ file_id: file.id, expires_in: expiresIn, password: password || undefined });
        const url = res.data?.url;
        Utils.Modal.close();

        // 공유 URL 표시
        Utils.Modal.open('공유 링크 생성 완료',
          `<p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">아래 링크로 파일을 공유하세요.</p>
           <div style="background:var(--bg-subtle);padding:12px;border-radius:var(--radius);word-break:break-all;font-size:13px;font-family:monospace">${Utils.escapeHtml(url)}</div>`,
          `<button class="btn-primary btn-full" id="share-copy-btn">🔗 링크 복사</button>
           <button class="btn-secondary btn-full" id="share-kakao-btn">📤 카카오톡 공유</button>`
        );
        document.getElementById('share-copy-btn').onclick = () => Utils.copyToClipboard(url);
        document.getElementById('share-kakao-btn').onclick = () => Utils.shareViaSystem(url, file.name);

      } catch (e) { Utils.toast(e.message, 'error'); }
    };
  }

  // ── 폴더 생성 모달 ──────────────────────────────────────────────
  function showCreateFolderModal(parentId = null, opts = {}) {
    const isTeam = !!opts.team || (_currentIsTeam && parentId === _currentFolderId);
    Utils.Modal.open(
      isTeam ? '팀 공용 폴더 만들기' : '새 폴더 만들기',
      `${isTeam ? '<p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">👥 팀 전체에게 공유되는 폴더입니다.</p>' : ''}
       <div class="form-group">
         <label>폴더 이름</label>
         <input type="text" id="new-folder-name" placeholder="폴더 이름 입력" maxlength="255" />
       </div>
       <div class="form-group">
         <label>색상</label>
         ${Utils.colorPickerHtml()}
       </div>`,
      `<button class="btn-secondary btn-full" id="folder-cancel-btn">취소</button>
       <button class="btn-primary btn-full" id="folder-ok-btn">만들기</button>`
    );

    document.getElementById('folder-cancel-btn').onclick = () => Utils.Modal.close();
    document.getElementById('folder-ok-btn').onclick = async () => {
      const name  = document.getElementById('new-folder-name').value.trim();
      const color = document.getElementById('folder-color-val')?.value || '#4F81C7';
      if (!name) { Utils.toast('폴더 이름을 입력해주세요.', 'warn'); return; }

      try {
        const body = { name, color, parent_id: parentId };
        if (isTeam) body.is_team = true;
        const res = await API.folders.create(body);
        Utils.Modal.close();
        Utils.toast('폴더가 생성되었습니다.', 'success');
        if (typeof opts.onCreated === 'function') {
          opts.onCreated(res?.data || null);
        } else {
          openFolder(parentId);
        }
      } catch (e) { Utils.toast(e.message, 'error'); }
    };
  }

  // ── 새 텍스트 문서 (탐색기 스타일) ──────────────────────────────
  function showNewTextFileModal(folderId = null, opts = {}) {
    if (_currentIsTeam && !_canEditCurrent && folderId === _currentFolderId) {
      Utils.toast('이 공용 폴더에 문서를 만들려면 지사장 이상 직급이 필요합니다.', 'warn');
      return;
    }
    Utils.Modal.open(
      '새 텍스트 문서',
      `<div class="form-group">
         <label>문서 이름</label>
         <input type="text" id="new-text-name" placeholder="예) 상담 메모" maxlength="255" value="새 텍스트 문서" />
       </div>`,
      `<button class="btn-secondary btn-full" id="text-cancel-btn">취소</button>
       <button class="btn-primary btn-full" id="text-ok-btn">만들기</button>`
    );

    document.getElementById('text-cancel-btn').onclick = () => Utils.Modal.close();
    document.getElementById('text-ok-btn').onclick = async () => {
      const name = document.getElementById('new-text-name').value.trim() || '새 텍스트 문서';
      try {
        const body = { name, content: '', folder_id: folderId };
        if (opts.team || (_currentIsTeam && folderId === _currentFolderId)) body.is_team = true;
        const res = await API.files.createText(body);
        Utils.Modal.close();
        Utils.toast('텍스트 문서가 생성되었습니다.', 'success');
        openFolder(_currentFolderId, _currentPage);
        if (res?.data) Viewer.open(res.data); // 바로 편집 모드로
      } catch (e) { Utils.toast(e.message, 'error'); }
    };
  }

  // ── 신규 고객 폴더 모달 ─────────────────────────────────────────
  function showNewCustomerModal() {
    Utils.Modal.open(
      '신규 고객 폴더 생성',
      `<p style="font-size:13px;color:var(--text-muted);margin-bottom:16px">
         고객 폴더 생성 시 인적사항, 보장분석, 제안서, 청약서, 기타자료 폴더가 자동으로 만들어집니다.
       </p>
       <div class="form-group">
         <label>고객 분류</label>
         <select id="cust-category" style="width:100%;padding:10px;border:1px solid var(--border);border-radius:var(--radius);background:var(--bg-subtle);color:var(--text)">
           <option value="">분류 없음(루트)</option>
           <option value="지인">지인</option>
           <option value="소개">소개</option>
           <option value="기존고객">기존고객</option>
           <option value="온라인문의">온라인문의</option>
           <option value="기타">기타</option>
         </select>
       </div>
       <div class="form-group">
         <label>상위 폴더 (선택)</label>
         <select id="cust-parent" style="width:100%;padding:10px;border:1px solid var(--border);border-radius:var(--radius);background:var(--bg-subtle);color:var(--text)">
           <option value="">루트 (최상위)</option>
         </select>
       </div>
       <div class="form-group">
         <label>고객 이름 <span style="color:var(--red-500)">*</span></label>
         <input type="text" id="cust-name" placeholder="예) 홍길동" maxlength="100" />
       </div>
       <div class="form-group">
         <label>생년월일 (선택)</label>
         <input type="text" id="cust-birth" placeholder="예) 900101" maxlength="10" inputmode="numeric" />
       </div>
       <div class="form-group">
         <label>연락처 (선택)</label>
         <input type="tel" id="cust-phone" placeholder="예) 010-1234-5678" maxlength="20" />
       </div>
       <div class="form-group">
         <label>폴더 색상</label>
         ${Utils.colorPickerHtml('#4F81C7')}
       </div>`,
      `<button class="btn-secondary btn-full" id="cust-cancel-btn">취소</button>
       <button class="btn-primary btn-full" id="cust-ok-btn">👤 폴더 생성</button>`
    );

    (async () => {
      try {
        const res = await API.folders.list({ customer_category: '1' });
        const rootFolders = res?.data || [];
        const sel = document.getElementById('cust-parent');
        if (!sel) return;
        sel.insertAdjacentHTML(
          'beforeend',
          rootFolders.map(f => `<option value=\"${f.id}\">${Utils.escapeHtml(f.name)}</option>`).join('')
        );
      } catch {
        // ignore option-loading failures and keep root-only choice
      }
    })();

    document.getElementById('cust-cancel-btn').onclick = () => Utils.Modal.close();
    document.getElementById('cust-ok-btn').onclick = async () => {
      const name  = document.getElementById('cust-name').value.trim();
      const birth = document.getElementById('cust-birth').value.trim().replace(/[-.\s]/g, '');
      const phone = document.getElementById('cust-phone').value.trim();
      const color = document.getElementById('folder-color-val')?.value || '#4F81C7';
      const category = document.getElementById('cust-category')?.value || '';
      const parentId = document.getElementById('cust-parent')?.value || '';

      if (!name) { Utils.toast('고객 이름을 입력해주세요.', 'warn'); return; }

      try {
        const payload = { customer_name: name, birth, phone, color };
        if (category) payload.category_name = category;
        if (parentId !== '') payload.parent_id = +parentId;

        const res = await API.folders.createCustomer(payload);
        Utils.Modal.close();
        Utils.toast(`'${name}' 고객 폴더가 생성되었습니다.`, 'success');

        const activeView = document.querySelector('.view.active')?.id;
        if (activeView === 'view-files') {
          openFolder(res.data?.id);
        } else {
          _currentFolderId = null;
          _currentPage = 1;
          window.dispatchEvent(new Event('customers:refresh'));
          window.dispatchEvent(new Event('stats:refresh'));
        }
      } catch (e) { Utils.toast(e.message, 'error'); }
    };
  }

  // ── 이동 다이얼로그 ─────────────────────────────────────────────
  async function _showMoveDialog(fileIds = null) {
    const ids = fileIds || [..._selectedIds];
    if (!ids.length) return;
    try {
      const [personalRes, teamRes] = await Promise.all([
        API.folders.list({ parent_id: '' }),
        Utils.canManageTeam(Auth.getUser()) ? API.folders.teamList().catch(() => null) : Promise.resolve(null),
      ]);
      const folders     = personalRes.data || [];
      const teamFolders = teamRes?.data?.folders || [];

      Utils.Modal.open(
        '파일 이동',
        `<div style="max-height:320px;overflow-y:auto">
           <div class="subfolder-card" data-move-folder="" style="margin-bottom:4px">
             <span>🏠</span><div><div class="subfolder-name">루트 (홈)</div></div>
           </div>
           ${folders.map(f => `
             <div class="subfolder-card" data-move-folder="${f.id}" style="margin-bottom:4px">
               <span>📁</span>
               <div><div class="subfolder-name">${Utils.escapeHtml(f.name)}</div></div>
             </div>`).join('')}
           ${teamFolders.length ? `<p class="section-label">팀 공용 자료실</p>` : ''}
           ${teamFolders.map(f => `
             <div class="subfolder-card" data-move-folder="${f.id}" style="margin-bottom:4px">
               <span>👥</span>
               <div><div class="subfolder-name">${Utils.escapeHtml(f.name)}</div></div>
             </div>`).join('')}
         </div>`,
        `<button class="btn-secondary btn-full" id="move-cancel">취소</button>`
      );

      document.getElementById('move-cancel').onclick = () => Utils.Modal.close();
      document.querySelectorAll('[data-move-folder]').forEach(el => {
        el.addEventListener('click', async () => {
          const targetId = el.dataset.moveFolder ? +el.dataset.moveFolder : null;
          try {
            await API.files.bulk({ operation: 'move', file_ids: ids, target_folder_id: targetId });
            Utils.Modal.close();
            Utils.toast('파일이 이동되었습니다.', 'success');
            _selectedIds.clear();
            openFolder(_currentFolderId, _currentPage);
          } catch (e) { Utils.toast(e.message, 'error'); }
        });
      });
    } catch (e) { Utils.toast(e.message, 'error'); }
  }

  // ── 폴더 컨텍스트 메뉴 ─────────────────────────────────────────
  function _showFolderContextMenu(folderId, folder) {
    if (!folder) return;
    Utils.Modal.open(
      Utils.escapeHtml(folder.name),
      `<div style="display:flex;flex-direction:column;gap:6px">
         <button class="settings-btn" id="ctx-open">📂 열기</button>
         <button class="settings-btn" id="ctx-rename">✏️ 이름 변경</button>
         <button class="settings-btn" id="ctx-star">${folder.is_starred ? '★ 즐겨찾기 해제' : '⭐ 즐겨찾기 추가'}</button>
         <button class="settings-btn btn-danger-text" id="ctx-delete">🗑 삭제</button>
       </div>`, ''
    );

    document.getElementById('ctx-open').onclick   = () => { Utils.Modal.close(); openFolder(folderId); };
    document.getElementById('ctx-rename').onclick = () => {
      Utils.Modal.close();
      Utils.Modal.prompt('폴더 이름 변경', '새 이름 입력', async newName => {
        try {
          await API.folders.update(folderId, { name: newName });
          Utils.toast('이름이 변경되었습니다.', 'success');
          openFolder(_currentFolderId, _currentPage);
        } catch (e) { Utils.toast(e.message, 'error'); }
      }, folder.name);
    };
    document.getElementById('ctx-star').onclick = async () => {
      Utils.Modal.close();
      try {
        await API.folders.star(folderId);
        openFolder(_currentFolderId, _currentPage);
      } catch (e) { Utils.toast(e.message, 'error'); }
    };
    document.getElementById('ctx-delete').onclick = () => {
      Utils.Modal.close();
      Utils.Modal.confirm(
        `'${folder.name}' 폴더를 휴지통으로 이동할까요? 폴더 안의 파일도 함께 이동됩니다.`,
        async () => {
          try {
            await API.folders.delete(folderId);
            Utils.toast('폴더가 삭제되었습니다.', 'success');
            openFolder(_currentFolderId, _currentPage);
          } catch (e) { Utils.toast(e.message, 'error'); }
        }, '삭제', true
      );
    };
  }

  // ── 뷰 전환 버튼 ────────────────────────────────────────────────
  function _setupViewToggle() {
    const container = document.getElementById('files-container');
    container.classList.add(`${_viewMode}-view`);

    document.getElementById('btn-view-grid').addEventListener('click', () => {
      _viewMode = 'grid';
      localStorage.setItem('viewMode', 'grid');
      container.className = 'files-container grid-view';
    });
    document.getElementById('btn-view-list').addEventListener('click', () => {
      _viewMode = 'list';
      localStorage.setItem('viewMode', 'list');
      container.className = 'files-container list-view';
    });
  }

  function _setupFilterSort() {
    document.getElementById('file-type-filter').addEventListener('change', e => {
      _typeFilter = e.target.value;
      openFolder(_currentFolderId, 1);
    });
    document.getElementById('file-sort').addEventListener('change', e => {
      _sortVal = e.target.value;
      openFolder(_currentFolderId, 1);
    });
  }

  function _setupFileInput() {
    const input = document.getElementById('file-input');
    const folderInput = document.getElementById('folder-input');

    input.addEventListener('change', () => {
      if (input.files.length) {
        const ctx = _uploadCtx;
        _uploadCtx = null;
        if (ctx?.team) {
          uploadFiles(Array.from(input.files), null, ctx);
        } else {
          uploadFiles(Array.from(input.files), getActionFolderId());
        }
        input.value = '';
      }
    });

    folderInput?.addEventListener('change', () => {
      if (folderInput.files.length) {
        uploadFolderFiles(Array.from(folderInput.files), getActionFolderId());
        folderInput.value = '';
      }
    });

    document.getElementById('btn-upload-empty')?.addEventListener('click', showUploadChooser);
  }

  function openFileUploadPicker(ctx = null) {
    _uploadCtx = ctx;
    document.getElementById('file-input')?.click();
  }

  function openFolderUploadPicker() {
    document.getElementById('folder-input')?.click();
  }

  function showUploadChooser() {
    Utils.Modal.open(
      '업로드 선택',
      `<div style="display:flex;flex-direction:column;gap:8px">
         <button class="settings-btn" id="upload-file-btn">📄 파일 업로드</button>
         <button class="settings-btn" id="upload-folder-btn">📁 폴더 업로드</button>
       </div>`,
      ''
    );

    document.getElementById('upload-file-btn').onclick = () => {
      Utils.Modal.close();
      openFileUploadPicker();
    };
    document.getElementById('upload-folder-btn').onclick = () => {
      Utils.Modal.close();
      openFolderUploadPicker();
    };
  }

  // ── 긴 누르기 ───────────────────────────────────────────────────
  function _addLongPress(el, callback, delay = 600) {
    let timer;
    el.addEventListener('touchstart',  () => { timer = setTimeout(callback, delay); }, { passive: true });
    el.addEventListener('touchend',    () => clearTimeout(timer), { passive: true });
    el.addEventListener('touchmove',   () => clearTimeout(timer), { passive: true });
    el.addEventListener('contextmenu', e => { e.preventDefault(); callback(); });
  }

  function _showView(name) {
    document.querySelectorAll('.view').forEach(v => {
      v.classList.remove('active');
      v.classList.add('hidden');
    });
    const view = document.getElementById('view-' + name);
    if (view) {
      view.classList.remove('hidden');
      view.classList.add('active');
    }
    document.querySelectorAll('.nav-btn').forEach(b => b.classList.toggle('active', b.dataset.view === name));
    document.getElementById('page-title').innerHTML =
      `<svg width="24" height="24" viewBox="0 0 56 56" fill="none"><rect width="56" height="56" rx="10" fill="#1E40AF"/><path d="M14 36L21 20L28 32L35 22L42 36" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg><span>InsureCloud</span>`;
  }

  function getCurrentFolderId() { return _currentFolderId; }
  function getActionFolderId() {
    return document.querySelector('.view.active')?.id === 'view-files' ? _currentFolderId : null;
  }

  return {
    init, openFolder, uploadFiles, uploadFolderFiles,
    showCreateFolderModal, showNewCustomerModal, showNewTextFileModal,
    showUploadChooser, openFileUploadPicker, openFolderUploadPicker,
    getCurrentFolderId, getActionFolderId,
  };
})();
