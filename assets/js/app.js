/**
 * app.js — 앱 진입점, 뷰 라우팅, 대시보드, 설정
 */

(async () => {

  // ── 초기화 ──────────────────────────────────────────────────────
  Utils.Modal.init();
  Auth.initAuthForms();
  Viewer.init();
  Scanner.init();
  FileManager.init();
  Auth.setupVisibilityLock();

  // 다크 모드 복원
  if (localStorage.getItem('darkMode') === '1') {
    document.body.classList.add('dark-mode');
    document.getElementById('toggle-dark-mode').checked = true;
    document.getElementById('theme-icon-light').classList.add('hidden');
    document.getElementById('theme-icon-dark').classList.remove('hidden');
  }

  // ── auth:ready 이벤트 ────────────────────────────────────────────
  // Auth.init() 호출 전에 반드시 등록해야 함
  // Auth.init()이 기존 토큰으로 즉시 인증 성공 시 이벤트가 내부에서 발생하기 때문
  let currentUser = null;

  window.addEventListener('auth:ready', async e => {
    const user = e.detail;
    currentUser = user;
    initNav();
    initFabMenu();
    initSearch();
    initTrashView();
    initSettings(user);
    initTheme();
    initLibraryTabs();

    showView('dashboard');
  });

  window.addEventListener('auth:logout', () => Auth.logout());
  window.addEventListener('stats:refresh', loadStats);
  window.addEventListener('customers:refresh', loadCustomerFolders);

  // 인증 초기화 (리스너 등록 후 호출)
  await Auth.init();

  // ── 뷰 전환 ─────────────────────────────────────────────────────
  function showView(name, params = {}) {
    document.querySelectorAll('.view').forEach(v => {
      v.classList.remove('active');
      v.classList.add('hidden');
    });
    const view = document.getElementById('view-' + name);
    if (view) {
      view.classList.remove('hidden');
      view.classList.add('active');
    }

    document.querySelectorAll('.nav-btn').forEach(b =>
      b.classList.toggle('active', b.dataset.view === name)
    );

    if (name === 'dashboard') loadDashboard();
    if (name === 'trash')     loadTrash();
    if (name === 'library')   loadLibrary();

    // 파일 관리자 — 파라미터에 따라 필터 적용
    if (name === 'files') {
      const folderId = params.folder_id ? +params.folder_id : null;
      FileManager.openFolder(folderId);
    }
  }

  // ── 하단 내비게이션 ──────────────────────────────────────────────
  function initNav() {
    document.querySelectorAll('.nav-btn[data-view]').forEach(btn => {
      btn.addEventListener('click', () => {
        const view   = btn.dataset.view;
        const params = btn.dataset.params ? Object.fromEntries(new URLSearchParams(btn.dataset.params)) : {};
        showView(view, params);
      });
    });

    // 빠른 접근 버튼
    document.querySelectorAll('[data-view]').forEach(el => {
      if (el.classList.contains('nav-btn')) return;
      el.addEventListener('click', () => {
        const view   = el.dataset.view;
        const params = el.dataset.params ? Object.fromEntries(new URLSearchParams(el.dataset.params)) : {};
        showView(view, params);
      });
    });
  }

  // ── FAB 메뉴 ────────────────────────────────────────────────────
  function initFabMenu() {
    const fabMenu    = document.getElementById('fab-menu');
    const fabBtn     = document.getElementById('nav-add-btn');
    const fabBackdrop = document.getElementById('fab-backdrop');

    const toggleFab = () => fabMenu.classList.toggle('hidden');
    fabBtn.addEventListener('click', toggleFab);
    fabBackdrop.addEventListener('click', () => fabMenu.classList.add('hidden'));

    document.getElementById('fab-new-customer').addEventListener('click', () => {
      fabMenu.classList.add('hidden');
      FileManager.showNewCustomerModal();
    });
    document.getElementById('fab-new-folder').addEventListener('click', () => {
      fabMenu.classList.add('hidden');
      FileManager.showCreateFolderModal(FileManager.getActionFolderId());
    });
    document.getElementById('fab-new-text').addEventListener('click', () => {
      fabMenu.classList.add('hidden');
      FileManager.showNewTextFileModal(FileManager.getActionFolderId());
    });
    document.getElementById('fab-upload').addEventListener('click', () => {
      fabMenu.classList.add('hidden');
      FileManager.showUploadChooser();
    });
    document.getElementById('fab-scan').addEventListener('click', () => {
      fabMenu.classList.add('hidden');
      Scanner.open(FileManager.getActionFolderId());
    });

    // 헤더 버튼들
    document.getElementById('quick-new-customer').addEventListener('click', () =>
      FileManager.showNewCustomerModal()
    );
    document.getElementById('quick-upload').addEventListener('click', () =>
      FileManager.showUploadChooser()
    );
    document.getElementById('quick-scan').addEventListener('click', () =>
      Scanner.open(FileManager.getActionFolderId())
    );
    document.getElementById('btn-search').addEventListener('click', () => showView('search'));
    document.getElementById('btn-menu').addEventListener('click', () => {
      // 드로어 메뉴 대신 휴지통 뷰로
      showView('trash');
    });
  }

  // ── 대시보드 ────────────────────────────────────────────────────
  async function loadDashboard() {
    await Promise.all([loadStats(), loadCustomerFolders()]);
    loadRecentFiles();
  }

  async function loadStats() {
    try {
      const res   = await API.stats();
      const data  = res?.data;
      if (!data) return;

      const { used, quota, percent } = data.storage;
      document.getElementById('storage-values').textContent =
        `${Utils.formatBytes(used)} / ${Utils.formatBytes(quota)}`;
      document.getElementById('storage-percent').textContent = percent + '%';
      document.getElementById('storage-bar-fill').style.width  = Math.min(percent, 100) + '%';

      // 위험 색상
      const fill = document.getElementById('storage-bar-fill');
      fill.style.background = percent > 90
        ? 'linear-gradient(90deg,#FCA5A5,#EF4444)'
        : percent > 70
          ? 'linear-gradient(90deg,#FDE68A,#FBBF24)'
          : 'linear-gradient(90deg,rgba(255,255,255,.8),white)';

    } catch { /* ignore */ }
  }

  function loadRecentFiles() {
    const container = document.getElementById('recent-files');
    let recent = [];
    try { recent = JSON.parse(localStorage.getItem('recent_files') || '[]'); } catch {}

    if (!recent.length) {
      container.innerHTML = '<p style="color:var(--text-muted);font-size:13px;padding:8px">최근 열람한 파일이 없습니다.</p>';
      return;
    }

    container.innerHTML = recent.slice(0, 10).map(f => {
      const icon = Utils.fileIcon(f.mime_type, f.file_type);
      const isImage = f.mime_type?.startsWith('image/');
      return `<div class="recent-file-card" data-id="${f.id}">
        <div class="recent-file-thumb">
          ${isImage
            ? `<img src="${API.files.thumbUrl(f.id)}" alt="${Utils.escapeHtml(f.name)}" loading="lazy" onerror="this.style.display='none';this.nextElementSibling.style.display='block'" /><span style="display:none;font-size:28px">${icon}</span>`
            : `<span>${icon}</span>`}
        </div>
        <div class="recent-file-name">${Utils.escapeHtml(f.name)}</div>
        <div class="recent-file-type">${Utils.escapeHtml(f.file_type || '')}</div>
      </div>`;
    }).join('');

    container.querySelectorAll('.recent-file-card').forEach(card => {
      card.addEventListener('click', async () => {
        try {
          const res = await API.files.get(+card.dataset.id);
          if (res?.data) Viewer.open(res.data);
        } catch (e) { Utils.toast(e.message, 'error'); }
      });
    });
  }

  async function loadCustomerFolders() {
    const container = document.getElementById('customer-folders-list');
    container.innerHTML = Utils.skeletonCards(4);
    const addBtn = document.getElementById('customer-category-add');
    if (addBtn) addBtn.onclick = _showCreateCustomerCategoryModal;

    try {
      const res     = await API.folders.list({ customer_category: '1' });
      const folders = (res?.data || []).slice(0, 8);

      if (!folders.length) {
        container.innerHTML = `<div style="grid-column:1/-1;text-align:center;color:var(--text-muted);padding:20px;font-size:13px">
          고객 분류 폴더가 없습니다. <br><button class="btn-text" id="create-first-customer" style="margin-top:8px">첫 분류 폴더 만들기 →</button>
        </div>`;
        document.getElementById('create-first-customer')?.addEventListener('click', () =>
          _showCreateCustomerCategoryModal()
        );
        return;
      }

      container.innerHTML = folders.map(f => `
        <div class="folder-card" data-id="${f.id}" style="border-top:3px solid ${Utils.escapeHtml(f.color)}">
          <div class="folder-card-icon">🗂️</div>
          <div class="folder-card-name">${Utils.escapeHtml(f.name)}</div>
          <div class="folder-card-meta">${f.subfolder_count ?? 0}개 하위 폴더</div>
          ${f.is_starred ? '<span class="folder-card-star">⭐</span>' : ''}
        </div>`).join('');

      const folderMap = new Map(folders.map(f => [String(f.id), f]));
      container.querySelectorAll('.folder-card').forEach(card => {
        card.addEventListener('click', () => {
          showView('files');
          FileManager.openFolder(+card.dataset.id);
        });

        const openMenu = () => _showCustomerCategoryMenu(folderMap.get(card.dataset.id));
        card.addEventListener('contextmenu', e => { e.preventDefault(); openMenu(); });

        let timer;
        card.addEventListener('touchstart', () => { timer = setTimeout(openMenu, 600); }, { passive: true });
        card.addEventListener('touchend', () => clearTimeout(timer), { passive: true });
        card.addEventListener('touchmove', () => clearTimeout(timer), { passive: true });
      });

    } catch { container.innerHTML = ''; }
  }

  function _showCreateCustomerCategoryModal() {
    Utils.Modal.prompt('고객 분류 폴더 만들기', '예) 지인, 소개, 가족', async name => {
      try {
        await API.folders.create({
          name,
          parent_id: null,
          color: '#64748B',
          icon: 'customer_group'
        });
        Utils.toast('고객 분류 폴더가 생성되었습니다.', 'success');
        loadCustomerFolders();
      } catch (e) { Utils.toast(e.message, 'error'); }
    });
  }

  function _showCustomerCategoryMenu(folder) {
    if (!folder) return;

    Utils.Modal.open(
      Utils.escapeHtml(folder.name),
      `<div style="display:flex;flex-direction:column;gap:6px">
         <button class="settings-btn" id="cust-open">📂 열기</button>
         <button class="settings-btn" id="cust-rename">✏️ 이름 변경</button>
         <button class="settings-btn" id="cust-star">${folder.is_starred ? '★ 즐겨찾기 해제' : '⭐ 즐겨찾기 추가'}</button>
         <button class="settings-btn btn-danger-text" id="cust-delete">🗑 삭제</button>
       </div>`,
      ''
    );

    document.getElementById('cust-open').onclick = () => {
      Utils.Modal.close();
      showView('files');
      FileManager.openFolder(folder.id);
    };

    document.getElementById('cust-rename').onclick = () => {
      Utils.Modal.close();
      Utils.Modal.prompt('고객 분류 폴더 이름 변경', '새 이름 입력', async newName => {
        try {
          await API.folders.update(folder.id, { name: newName });
          Utils.toast('이름이 변경되었습니다.', 'success');
          loadCustomerFolders();
        } catch (e) { Utils.toast(e.message, 'error'); }
      }, folder.name);
    };

    document.getElementById('cust-star').onclick = async () => {
      Utils.Modal.close();
      try {
        await API.folders.star(folder.id);
        loadCustomerFolders();
      } catch (e) { Utils.toast(e.message, 'error'); }
    };

    document.getElementById('cust-delete').onclick = () => {
      Utils.Modal.close();
      Utils.Modal.confirm(
        `'${folder.name}' 분류 폴더를 휴지통으로 이동할까요?`,
        async () => {
          try {
            await API.folders.delete(folder.id);
            Utils.toast('분류 폴더가 삭제되었습니다.', 'success');
            if (FileManager.getCurrentFolderId() === folder.id) {
              FileManager.openFolder(null);
            }
            loadCustomerFolders();
            loadStats();
          } catch (e) { Utils.toast(e.message, 'error'); }
        },
        '삭제',
        true
      );
    };
  }

  // ── 검색 ────────────────────────────────────────────────────────
  function initSearch() {
    const input    = document.getElementById('search-input');
    const clearBtn = document.getElementById('search-clear');
    const results  = document.getElementById('search-results');

    const doSearch = Utils.debounce(async q => {
      if (!q.trim()) {
        results.innerHTML = '<div class="search-placeholder"><p>검색어를 입력하면 파일과 폴더를 찾아드려요</p></div>';
        return;
      }
      results.innerHTML = Utils.skeletonCards(4);
      try {
        const res  = await API.search({ q, per_page: 20 });
        const data = res?.data;
        if (!data) return;

        let html = '';

        if (data.folders?.length) {
          html += `<p class="search-section-title">폴더 (${data.folders.length})</p>`;
          html += data.folders.map(f => `
            <div class="search-result-item" data-folder-id="${f.id}">
              <div class="search-result-icon">📁</div>
              <div>
                <div class="search-result-name">${Utils.escapeHtml(f.name)}</div>
                <div class="search-result-sub">${f.customer_name ? Utils.escapeHtml(f.customer_name) : ''}</div>
              </div>
            </div>`).join('');
        }

        if (data.files?.length) {
          html += `<p class="search-section-title">파일 (${data.total})</p>`;
          html += data.files.map(f => `
            <div class="search-result-item" data-file-id="${f.id}">
              <div class="search-result-icon">${Utils.fileIcon(f.mime_type, f.file_type)}</div>
              <div>
                <div class="search-result-name">${Utils.escapeHtml(f.name)}</div>
                <div class="search-result-sub">${f.folder_name ? Utils.escapeHtml(f.folder_name) + ' · ' : ''}${Utils.formatBytes(f.size)}</div>
              </div>
            </div>`).join('');
        }

        if (!html) html = '<div class="search-placeholder"><p>검색 결과가 없습니다.</p></div>';
        results.innerHTML = html;

        results.querySelectorAll('[data-folder-id]').forEach(el => {
          el.addEventListener('click', () => {
            showView('files');
            FileManager.openFolder(+el.dataset.folderId);
          });
        });
        results.querySelectorAll('[data-file-id]').forEach(el => {
          el.addEventListener('click', async () => {
            try {
              const res = await API.files.get(+el.dataset.fileId);
              if (res?.data) Viewer.open(res.data);
            } catch (e) { Utils.toast(e.message, 'error'); }
          });
        });

      } catch (e) {
        results.innerHTML = `<p style="color:var(--red-500);padding:20px">${Utils.escapeHtml(e.message)}</p>`;
      }
    }, 350);

    input.addEventListener('input', e => {
      const q = e.target.value;
      clearBtn.classList.toggle('hidden', !q);
      doSearch(q);
    });

    clearBtn.addEventListener('click', () => {
      input.value = '';
      clearBtn.classList.add('hidden');
      results.innerHTML = '<div class="search-placeholder"><p>검색어를 입력하면 파일과 폴더를 찾아드려요</p></div>';
      input.focus();
    });
  }

  // ── 휴지통 ──────────────────────────────────────────────────────
  function initTrashView() {
    document.getElementById('btn-empty-trash').addEventListener('click', () => {
      Utils.Modal.confirm('휴지통을 비울까요? 이 작업은 되돌릴 수 없습니다.', async () => {
        try {
          await API.trash.empty();
          Utils.toast('휴지통을 비웠습니다.', 'success');
          loadTrash();
          loadStats();
        } catch (e) { Utils.toast(e.message, 'error'); }
      }, '전체 삭제', true);
    });
  }

  async function loadTrash() {
    const listEl = document.getElementById('trash-list');
    listEl.innerHTML = '<div class="skeleton" style="height:80px;border-radius:10px;margin-bottom:8px"></div>'.repeat(3);

    try {
      const res  = await API.trash.list();
      const data = res?.data;
      const files   = data?.files   || [];
      const folders = data?.folders || [];

      if (!files.length && !folders.length) {
        listEl.innerHTML = '<div class="empty-state"><div class="empty-icon">🗑️</div><p>휴지통이 비어있습니다.</p></div>';
        return;
      }

      let html = '';
      if (folders.length) {
        html += `<p class="section-label">폴더</p>`;
        html += folders.map(f => trashItemHtml(f.id, '📁', f.name, Utils.formatDate(f.deleted_at), 'folder')).join('');
      }
      if (files.length) {
        html += `<p class="section-label">파일</p>`;
        html += files.map(f => trashItemHtml(f.id, Utils.fileIcon(f.mime_type, f.file_type), f.original_name || f.name, Utils.formatDate(f.deleted_at), 'file')).join('');
      }

      listEl.innerHTML = html;

      listEl.querySelectorAll('[data-restore]').forEach(btn => {
        btn.addEventListener('click', async () => {
          try {
            await API.trash.restore(+btn.dataset.id, btn.dataset.type);
            Utils.toast('복원되었습니다.', 'success');
            loadTrash();
          } catch (e) { Utils.toast(e.message, 'error'); }
        });
      });
      listEl.querySelectorAll('[data-purge]').forEach(btn => {
        btn.addEventListener('click', () => {
          Utils.Modal.confirm('영구 삭제할까요? 복구가 불가능합니다.', async () => {
            try {
              await API.trash.purge(+btn.dataset.id, btn.dataset.type);
              Utils.toast('영구 삭제되었습니다.', 'success');
              loadTrash(); loadStats();
            } catch (e) { Utils.toast(e.message, 'error'); }
          }, '영구 삭제', true);
        });
      });

    } catch (e) { listEl.innerHTML = `<p style="color:var(--red-500);padding:20px">${Utils.escapeHtml(e.message)}</p>`; }
  }

  function trashItemHtml(id, icon, name, date, type) {
    return `<div class="search-result-item" style="border:1px solid var(--border);border-radius:var(--radius);margin-bottom:6px">
      <div class="search-result-icon">${icon}</div>
      <div style="flex:1;min-width:0">
        <div class="search-result-name">${Utils.escapeHtml(name)}</div>
        <div class="search-result-sub">삭제: ${Utils.escapeHtml(date)}</div>
      </div>
      <div style="display:flex;gap:6px;flex-shrink:0">
        <button class="btn-primary-sm" data-restore data-id="${id}" data-type="${type}">복원</button>
        <button class="btn-danger-sm" data-purge data-id="${id}" data-type="${type}">삭제</button>
      </div>
    </div>`;
  }

  // ── 자료실 (팀 공용 / 내 자료실) ─────────────────────────────────
  let _libTab = 'team';

  function initLibraryTabs() {
    document.querySelectorAll('#library-tabs .segment').forEach(btn => {
      btn.addEventListener('click', () => {
        _libTab = btn.dataset.libTab;
        document.querySelectorAll('#library-tabs .segment').forEach(b =>
          b.classList.toggle('active', b === btn)
        );
        document.getElementById('library-team').classList.toggle('hidden', _libTab !== 'team');
        document.getElementById('library-personal').classList.toggle('hidden', _libTab !== 'personal');
        loadLibrary();
      });
    });

    document.getElementById('lib-team-new-folder')?.addEventListener('click', () => {
      FileManager.showCreateFolderModal(null, {
        team: true,
        onCreated: () => loadLibrary(),
      });
    });
    document.getElementById('lib-team-upload')?.addEventListener('click', () => {
      FileManager.openFileUploadPicker({ team: true, onDone: () => loadLibrary() });
    });
    document.getElementById('lib-personal-new-folder')?.addEventListener('click', () => {
      FileManager.showCreateFolderModal(null, { onCreated: () => loadLibrary() });
    });
  }

  async function loadLibrary() {
    if (_libTab === 'team') await _loadTeamLibrary();
    else await _loadPersonalLibrary();
  }

  async function _loadTeamLibrary() {
    const container = document.getElementById('library-team-folders');
    container.innerHTML = '<div class="skeleton" style="height:60px;border-radius:12px;margin-bottom:8px"></div>'.repeat(3);

    try {
      const res     = await API.folders.teamList();
      const data    = res?.data || {};
      const folders = data.folders || [];
      const files   = data.files || [];
      const canEdit = !!data.can_edit;

      // 권한 안내 + 액션 버튼
      document.getElementById('library-team-actions').classList.toggle('hidden', !canEdit);
      document.getElementById('library-team-perm-text').textContent = canEdit
        ? '지사장 이상 권한으로 자료를 추가·수정·삭제할 수 있습니다.'
        : '자료 추가·수정·삭제는 지사장 이상만 가능합니다. (열람/다운로드는 자유)';

      let html = '';

      if (folders.length) {
        html += `<div class="subfolders-grid">
          ${folders.map(f => `
            <div class="subfolder-card team-folder-card" data-folder-id="${f.id}" style="border-left:3px solid ${Utils.escapeHtml(f.color || '#4F81C7')}">
              <span class="subfolder-icon">${f.name === '템플릿' ? '📐' : '📁'}</span>
              <div style="min-width:0;flex:1">
                <div class="subfolder-name">${Utils.escapeHtml(f.name)}</div>
                <div class="subfolder-count">${f.file_count ?? 0}개 파일${f.subfolder_count > 0 ? ` · 폴더 ${f.subfolder_count}` : ''}</div>
              </div>
              ${f.is_starred ? '<span style="color:var(--yellow-400)">⭐</span>' : ''}
            </div>`).join('')}
        </div>`;
      }

      if (files.length) {
        html += `<p class="section-label" style="margin-top:16px">파일 (${files.length})</p>`;
        html += files.map(f => `
          <div class="search-result-item lib-file-item" data-file-id="${f.id}" style="border:1px solid var(--border);border-radius:var(--radius);margin-bottom:6px;background:var(--bg-card)">
            <div class="search-result-icon">${Utils.fileIcon(f.mime_type, f.file_type)}</div>
            <div style="flex:1;min-width:0">
              <div class="search-result-name">${Utils.escapeHtml(f.name)}</div>
              <div class="search-result-sub">${Utils.formatBytes(f.size)} · ${Utils.formatDate(f.updated_at)}</div>
            </div>
          </div>`).join('');
      }

      if (!html) {
        html = `<div class="empty-state">
          <div class="empty-icon">👥</div>
          <p>아직 공용 자료가 없습니다.</p>
          ${canEdit ? '<button class="btn-primary" id="lib-team-create-first">첫 폴더 만들기</button>' : '<p style="font-size:13px;color:var(--text-muted)">지사장 이상 직급이 자료를 올릴 수 있어요.</p>'}
        </div>`;
      }

      container.innerHTML = html;

      document.getElementById('lib-team-create-first')?.addEventListener('click', () =>
        FileManager.showCreateFolderModal(null, { team: true, onCreated: () => loadLibrary() })
      );

      container.querySelectorAll('.team-folder-card').forEach(el => {
        el.addEventListener('click', () => {
          showView('files');
          FileManager.openFolder(+el.dataset.folderId);
        });

        if (!canEdit) return;
        const folder = folders.find(f => f.id === +el.dataset.folderId);
        if (!folder) return;
        const openMenu = () => _showLibraryFolderMenu(folder, true);
        el.addEventListener('contextmenu', e => { e.preventDefault(); openMenu(); });
        let timer;
        el.addEventListener('touchstart', () => { timer = setTimeout(openMenu, 600); }, { passive: true });
        el.addEventListener('touchend', () => clearTimeout(timer), { passive: true });
        el.addEventListener('touchmove', () => clearTimeout(timer), { passive: true });
      });

      container.querySelectorAll('.lib-file-item').forEach(el => {
        el.addEventListener('click', async () => {
          try {
            const res = await API.files.get(+el.dataset.fileId);
            if (res?.data) Viewer.open(res.data);
          } catch (e) { Utils.toast(e.message, 'error'); }
        });
      });

    } catch (e) {
      container.innerHTML = `<p style="color:var(--red-500);padding:20px">${Utils.escapeHtml(e.message)}</p>`;
    }
  }

  async function _loadPersonalLibrary() {
    const container = document.getElementById('library-folders');
    container.innerHTML = '<div class="skeleton" style="height:60px;border-radius:12px;margin-bottom:8px"></div>'.repeat(3);

    try {
      // 개인 자료실: 루트의 비고객 폴더
      const res     = await API.folders.list({ parent_id: '' });
      const folders = (res?.data || []).filter(f => !f.is_customer_folder && f.icon !== 'customer_group');

      if (!folders.length) {
        container.innerHTML = `<div class="empty-state">
          <div class="empty-icon">📚</div>
          <p>개인 자료 폴더가 없습니다.</p>
          <button class="btn-primary" id="lib-create-btn">폴더 만들기</button>
        </div>`;
        document.getElementById('lib-create-btn')?.addEventListener('click', () =>
          FileManager.showCreateFolderModal(null, { onCreated: () => loadLibrary() })
        );
        return;
      }

      container.innerHTML = `<div class="subfolders-grid">
        ${folders.map(f => `
          <div class="subfolder-card" data-folder-id="${f.id}" style="border-left:3px solid ${Utils.escapeHtml(f.color)}">
            <span class="subfolder-icon">📁</span>
            <div>
              <div class="subfolder-name">${Utils.escapeHtml(f.name)}</div>
              <div class="subfolder-count">${f.file_count ?? 0}개 파일</div>
            </div>
          </div>`).join('')}
      </div>`;

      container.querySelectorAll('[data-folder-id]').forEach(el => {
        el.addEventListener('click', () => {
          showView('files');
          FileManager.openFolder(+el.dataset.folderId);
        });

        const folder = folders.find(f => f.id === +el.dataset.folderId);
        if (!folder) return;

        const openMenu = () => _showLibraryFolderMenu(folder, false);
        el.addEventListener('contextmenu', e => { e.preventDefault(); openMenu(); });

        let timer;
        el.addEventListener('touchstart', () => { timer = setTimeout(openMenu, 600); }, { passive: true });
        el.addEventListener('touchend', () => clearTimeout(timer), { passive: true });
        el.addEventListener('touchmove', () => clearTimeout(timer), { passive: true });
      });

    } catch { container.innerHTML = ''; }
  }

  function _showLibraryFolderMenu(folder, isTeam) {
    Utils.Modal.open(
      Utils.escapeHtml(folder.name),
      `<div style="display:flex;flex-direction:column;gap:6px">
         <button class="settings-btn" id="lib-open">📂 열기</button>
         <button class="settings-btn" id="lib-rename">✏️ 이름 변경</button>
         <button class="settings-btn" id="lib-star">${folder.is_starred ? '★ 즐겨찾기 해제' : '⭐ 즐겨찾기 추가'}</button>
         <button class="settings-btn btn-danger-text" id="lib-delete">🗑 삭제</button>
       </div>`,
      ''
    );

    document.getElementById('lib-open').onclick = () => {
      Utils.Modal.close();
      showView('files');
      FileManager.openFolder(folder.id);
    };

    document.getElementById('lib-rename').onclick = () => {
      Utils.Modal.close();
      Utils.Modal.prompt('자료실 폴더 이름 변경', '새 이름 입력', async newName => {
        try {
          await API.folders.update(folder.id, { name: newName });
          Utils.toast('이름이 변경되었습니다.', 'success');
          loadLibrary();
        } catch (e) { Utils.toast(e.message, 'error'); }
      }, folder.name);
    };

    document.getElementById('lib-star').onclick = async () => {
      Utils.Modal.close();
      try {
        await API.folders.star(folder.id);
        loadLibrary();
      } catch (e) { Utils.toast(e.message, 'error'); }
    };

    document.getElementById('lib-delete').onclick = () => {
      Utils.Modal.close();
      Utils.Modal.confirm(
        `'${folder.name}' 폴더를 휴지통으로 이동할까요?`,
        async () => {
          try {
            await API.folders.delete(folder.id);
            Utils.toast('폴더가 삭제되었습니다.', 'success');
            if (FileManager.getCurrentFolderId() === folder.id) {
              FileManager.openFolder(null);
            }
            loadLibrary();
            loadStats();
          } catch (e) { Utils.toast(e.message, 'error'); }
        },
        '삭제',
        true
      );
    };
  }

  // ── 설정 ────────────────────────────────────────────────────────
  function initSettings(user) {
    document.getElementById('settings-name').textContent  = user.name || '-';
    document.getElementById('settings-email').textContent = user.email || '-';

    // 직급 배지
    const rankEl = document.getElementById('settings-rank');
    if (rankEl) {
      rankEl.textContent = user.rank || 'FC';
      rankEl.style.setProperty('--rank-color', Utils.rankColor(user.rank || 'FC'));
    }

    // 팀원 관리 (관리자만)
    if (Utils.canManageMembers(user)) {
      document.getElementById('member-manage-section')?.classList.remove('hidden');
      document.getElementById('btn-manage-members')?.addEventListener('click', _showMemberManageModal);
    }

    // 다크모드 토글
    document.getElementById('toggle-dark-mode').checked = localStorage.getItem('darkMode') === '1';
    document.getElementById('toggle-dark-mode').addEventListener('change', e => {
      const on = e.target.checked;
      document.body.classList.toggle('dark-mode', on);
      localStorage.setItem('darkMode', on ? '1' : '0');
    });

    // 마스킹 토글
    document.getElementById('toggle-masking').checked = localStorage.getItem('masking') === '1';
    document.getElementById('toggle-masking').addEventListener('change', e => {
      localStorage.setItem('masking', e.target.checked ? '1' : '0');
    });

    // 로그아웃
    document.getElementById('btn-logout').addEventListener('click', () => {
      Utils.Modal.confirm('로그아웃 할까요?', () => Auth.logout(), '로그아웃');
    });

    // 비밀번호 변경
    document.getElementById('btn-change-password').addEventListener('click', () => {
      Utils.Modal.open('비밀번호 변경',
        `<div class="form-group">
           <label>현재 비밀번호</label>
           <input type="password" id="pw-current" placeholder="현재 비밀번호" />
         </div>
         <div class="form-group">
           <label>새 비밀번호</label>
           <input type="password" id="pw-new" placeholder="8자 이상, 영문+숫자" />
         </div>
         <div class="form-group">
           <label>비밀번호 확인</label>
           <input type="password" id="pw-confirm" placeholder="새 비밀번호 재입력" />
         </div>
         <div id="pw-error" class="form-error hidden"></div>`,
        `<button class="btn-secondary btn-full" id="pw-cancel">취소</button>
         <button class="btn-primary btn-full" id="pw-ok">변경</button>`
      );
      document.getElementById('pw-cancel').onclick = () => Utils.Modal.close();
      document.getElementById('pw-ok').onclick = async () => {
        const cur = document.getElementById('pw-current').value;
        const nw  = document.getElementById('pw-new').value;
        const cf  = document.getElementById('pw-confirm').value;
        const err = document.getElementById('pw-error');

        if (nw !== cf) { err.textContent = '비밀번호가 일치하지 않습니다.'; err.classList.remove('hidden'); return; }

        try {
          await API.auth.changePassword({ current_password: cur, new_password: nw });
          Utils.Modal.close();
          Utils.toast('비밀번호가 변경되었습니다. 다시 로그인해주세요.', 'success');
          setTimeout(() => Auth.logout(), 2000);
        } catch (e) { err.textContent = e.message; err.classList.remove('hidden'); }
      };
    });

    // 세션 관리
    document.getElementById('btn-manage-sessions').addEventListener('click', async () => {
      try {
        const res      = await API.auth.sessions();
        const sessions = res?.data || [];
        Utils.Modal.open('세션 관리',
          `<p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">현재 로그인된 기기 목록입니다.</p>
           ${sessions.map(s => `
             <div class="search-result-item" style="border:1px solid var(--border);border-radius:var(--radius);margin-bottom:6px">
               <div style="flex:1">
                 <div style="font-size:13px;font-weight:600">${Utils.escapeHtml((s.user_agent || '').slice(0,40) || '알 수 없는 기기')}</div>
                 <div style="font-size:11px;color:var(--text-muted)">${Utils.escapeHtml(s.ip_address || '')} · ${Utils.formatDate(s.last_activity)}</div>
               </div>
               <button class="btn-danger-sm" data-session-id="${s.id}">종료</button>
             </div>`).join('')}`,
          `<button class="btn-danger btn-full" id="revoke-all-btn">모든 세션 종료</button>`
        );
        document.querySelectorAll('[data-session-id]').forEach(btn => {
          btn.addEventListener('click', async () => {
            try { await API.auth.revokeSession(btn.dataset.sessionId); Utils.toast('세션이 종료되었습니다.', 'success'); Utils.Modal.close(); } catch (e) { Utils.toast(e.message, 'error'); }
          });
        });
        document.getElementById('revoke-all-btn').onclick = async () => {
          try { await API.auth.revokeAll(); Utils.toast('모든 세션이 종료되었습니다.', 'success'); Utils.Modal.close(); Auth.logout(); } catch (e) { Utils.toast(e.message, 'error'); }
        };
      } catch (e) { Utils.toast(e.message, 'error'); }
    });

    // 2FA 설정
    document.getElementById('btn-2fa-toggle').addEventListener('click', () => _show2faSetup());

    // PIN 설정
    document.getElementById('btn-pin-setup').addEventListener('click', () => {
      Utils.Modal.open('PIN 잠금 설정',
        `<div class="form-group">
           <label>PIN (4~6자리 숫자)</label>
           <input type="password" id="pin-input" inputmode="numeric" maxlength="6" placeholder="PIN 번호 입력" />
         </div>`,
        `<button class="btn-secondary btn-full" id="pin-cancel">취소</button>
         <button class="btn-primary btn-full" id="pin-set-ok">저장</button>`
      );
      document.getElementById('pin-cancel').onclick = () => Utils.Modal.close();
      document.getElementById('pin-set-ok').onclick = async () => {
        const pin = document.getElementById('pin-input').value;
        if (!/^\d{4,6}$/.test(pin)) { Utils.toast('PIN은 4~6자리 숫자여야 합니다.', 'warn'); return; }
        try {
          await API.auth.setPin({ pin });
          localStorage.setItem('pin_enabled', '1');
          Utils.Modal.close();
          Utils.toast('PIN이 설정되었습니다.', 'success');
        } catch (e) { Utils.toast(e.message, 'error'); }
      };
    });
  }

  // ── 팀원 관리 (관리자) ──────────────────────────────────────────
  async function _showMemberManageModal() {
    try {
      const res     = await API.users.list();
      const members = res?.data || [];

      Utils.Modal.open('팀원 직급 관리',
        `<p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">
           직급을 변경하면 즉시 적용됩니다. 공용 자료실 수정 권한은 <strong>지사장 이상</strong>입니다.
         </p>
         <div class="member-list">
           ${members.map(m => `
             <div class="member-row" data-member-id="${m.id}">
               <div class="member-info">
                 <div class="member-name">
                   ${Utils.escapeHtml(m.name)}
                   ${Utils.rankBadgeHtml(m.rank)}
                   ${!+m.is_active ? '<span class="member-inactive">비활성</span>' : ''}
                 </div>
                 <div class="member-sub">${Utils.escapeHtml(m.email)} · 파일 ${m.file_count ?? 0}개</div>
               </div>
               <div class="member-actions">
                 <select class="member-rank-select" data-id="${m.id}">
                   ${Utils.RANKS.map(r => `<option value="${r}" ${m.rank === r ? 'selected' : ''}>${r}</option>`).join('')}
                 </select>
                 <button class="btn-sm-outline ${+m.is_active ? 'danger' : ''}" data-toggle-active="${m.id}" data-active="${+m.is_active}">
                   ${+m.is_active ? '비활성화' : '활성화'}
                 </button>
               </div>
             </div>`).join('')}
         </div>`,
        `<button class="btn-secondary btn-full" id="member-close-btn">닫기</button>`
      );

      document.getElementById('member-close-btn').onclick = () => Utils.Modal.close();

      document.querySelectorAll('.member-rank-select').forEach(sel => {
        sel.addEventListener('change', async () => {
          try {
            await API.users.update(+sel.dataset.id, { rank: sel.value });
            Utils.toast('직급이 변경되었습니다.', 'success');
          } catch (e) {
            Utils.toast(e.message, 'error');
            _showMemberManageModal(); // 원복 표시
          }
        });
      });

      document.querySelectorAll('[data-toggle-active]').forEach(btn => {
        btn.addEventListener('click', async () => {
          const nextActive = btn.dataset.active !== '1';
          try {
            await API.users.update(+btn.dataset.toggleActive, { is_active: nextActive });
            Utils.toast(nextActive ? '계정이 활성화되었습니다.' : '계정이 비활성화되었습니다.', 'success');
            _showMemberManageModal();
          } catch (e) { Utils.toast(e.message, 'error'); }
        });
      });

    } catch (e) { Utils.toast(e.message, 'error'); }
  }

  async function _show2faSetup() {
    try {
      const res    = await API.auth.setup2fa();
      const { secret, qr_uri } = res?.data;
      const qrImg  = `https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=${encodeURIComponent(qr_uri)}`;

      Utils.Modal.open('2단계 인증 설정',
        `<p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">
           Google Authenticator 또는 호환 앱으로 QR 코드를 스캔하세요.
         </p>
         <div style="text-align:center;margin-bottom:12px">
           <img src="${qrImg}" alt="QR Code" style="width:200px;height:200px;border-radius:8px" />
         </div>
         <p style="font-size:12px;text-align:center;color:var(--text-muted);margin-bottom:12px">
           또는 코드 직접 입력: <code style="background:var(--bg-subtle);padding:2px 6px;border-radius:4px;font-size:11px">${Utils.escapeHtml(secret)}</code>
         </p>
         <div class="form-group">
           <label>확인 코드 (앱에 표시된 6자리)</label>
           <input type="text" id="totp-code-input" inputmode="numeric" maxlength="6" placeholder="123456" />
         </div>
         <div id="totp-error" class="form-error hidden"></div>`,
        `<button class="btn-secondary btn-full" id="totp-cancel">취소</button>
         <button class="btn-primary btn-full" id="totp-enable">활성화</button>`
      );

      document.getElementById('totp-cancel').onclick = () => Utils.Modal.close();
      document.getElementById('totp-enable').onclick = async () => {
        const code = document.getElementById('totp-code-input').value.trim();
        const errEl = document.getElementById('totp-error');
        if (!/^\d{6}$/.test(code)) { errEl.textContent = '6자리 숫자를 입력해주세요.'; errEl.classList.remove('hidden'); return; }
        try {
          await API.auth.enable2fa({ code, secret });
          Utils.Modal.close();
          Utils.toast('2단계 인증이 활성화되었습니다.', 'success');
        } catch (e) { errEl.textContent = e.message; errEl.classList.remove('hidden'); }
      };
    } catch (e) { Utils.toast(e.message, 'error'); }
  }

  // ── 테마 버튼 ───────────────────────────────────────────────────
  function initTheme() {
    document.getElementById('btn-theme').addEventListener('click', () => {
      const isDark = document.body.classList.toggle('dark-mode');
      localStorage.setItem('darkMode', isDark ? '1' : '0');
      document.getElementById('toggle-dark-mode').checked = isDark;
      document.getElementById('theme-icon-light').classList.toggle('hidden', isDark);
      document.getElementById('theme-icon-dark').classList.toggle('hidden', !isDark);
    });
  }

})();
