/**
 * utils.js — 공통 유틸리티
 */

const Utils = (() => {

  // 파일 분류 목록 (분류 변경 / 파일 수정 공통)
  const FILE_TYPES = ['보장분석표', '인적사항', '제안서', '청약서', '이미지', 'PDF', '기타'];

  // ── 토스트 알림 ─────────────────────────────────────────────────
  function toast(message, type = 'info', duration = 3500) {
    const container = document.getElementById('toast-container');
    const el = document.createElement('div');
    el.className = `toast toast-${type}`;

    const icons = { success: '✓', error: '✕', info: 'ℹ', warn: '⚠' };
    el.innerHTML = `<span style="font-size:16px">${icons[type] || 'ℹ'}</span><span>${escapeHtml(message)}</span>`;
    container.appendChild(el);

    setTimeout(() => {
      el.classList.add('removing');
      el.addEventListener('animationend', () => el.remove(), { once: true });
    }, duration);
  }

  // ── 모달 ────────────────────────────────────────────────────────
  const Modal = {
    overlay: null, box: null, title: null, body: null, footer: null,
    _stack: [],

    init() {
      this.overlay = document.getElementById('modal-overlay');
      this.box     = document.getElementById('modal-box');
      this.title   = document.getElementById('modal-title');
      this.body    = document.getElementById('modal-body');
      this.footer  = document.getElementById('modal-footer');

      document.getElementById('modal-close').addEventListener('click', () => this.close());
      this.overlay.addEventListener('click', e => {
        if (e.target === this.overlay) this.close();
      });
      document.addEventListener('keydown', e => {
        if (e.key === 'Escape') this.close();
      });
    },

    open(title, bodyHtml, footerHtml = '') {
      this.title.textContent  = title;
      this.body.innerHTML     = bodyHtml;
      this.footer.innerHTML   = footerHtml;
      this.overlay.classList.remove('hidden');
      this.box.classList.add('fade-in');
      // 첫 번째 input 포커스
      setTimeout(() => this.body.querySelector('input,select,textarea')?.focus(), 100);
    },

    close() {
      this.overlay.classList.add('hidden');
      this.body.innerHTML = this.footer.innerHTML = '';
    },

    confirm(message, onOk, okLabel = '확인', danger = false) {
      this.open('확인',
        `<p style="font-size:15px;line-height:1.6;color:var(--text-secondary)">${escapeHtml(message)}</p>`,
        `<button class="btn-secondary btn-full" id="modal-cancel-btn">취소</button>
         <button class="${danger ? 'btn-danger' : 'btn-primary'} btn-full" id="modal-ok-btn">${okLabel}</button>`
      );
      document.getElementById('modal-cancel-btn').onclick = () => this.close();
      document.getElementById('modal-ok-btn').onclick = () => { this.close(); onOk(); };
    },

    prompt(title, placeholder, onOk, defaultVal = '') {
      this.open(title,
        `<div class="form-group">
           <input type="text" id="modal-prompt-input" placeholder="${escapeHtml(placeholder)}"
                  value="${escapeHtml(defaultVal)}" style="width:100%" />
         </div>`,
        `<button class="btn-secondary btn-full" id="modal-cancel-btn">취소</button>
         <button class="btn-primary btn-full" id="modal-ok-btn">확인</button>`
      );
      const inp = document.getElementById('modal-prompt-input');
      inp.select();
      const submit = () => { const v = inp.value.trim(); if (v) { this.close(); onOk(v); } };
      inp.addEventListener('keydown', e => { if (e.key === 'Enter') submit(); });
      document.getElementById('modal-cancel-btn').onclick = () => this.close();
      document.getElementById('modal-ok-btn').onclick = submit;
    },
  };

  // ── 포맷터 ─────────────────────────────────────────────────────
  function formatBytes(bytes) {
    if (!bytes) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
  }

  function formatDate(dateStr) {
    if (!dateStr) return '-';
    const d = new Date(dateStr);
    const now = new Date();
    const diff = (now - d) / 1000;
    if (diff < 60)   return '방금 전';
    if (diff < 3600) return `${Math.floor(diff / 60)}분 전`;
    if (diff < 86400)return `${Math.floor(diff / 3600)}시간 전`;
    if (diff < 604800) return `${Math.floor(diff / 86400)}일 전`;
    return `${d.getFullYear()}.${String(d.getMonth()+1).padStart(2,'0')}.${String(d.getDate()).padStart(2,'0')}`;
  }

  function formatDateFull(dateStr) {
    if (!dateStr) return '-';
    const d = new Date(dateStr);
    return `${d.getFullYear()}.${String(d.getMonth()+1).padStart(2,'0')}.${String(d.getDate()).padStart(2,'0')} ${String(d.getHours()).padStart(2,'0')}:${String(d.getMinutes()).padStart(2,'0')}`;
  }

  // ── 파일 아이콘/색상 ────────────────────────────────────────────
  function fileIcon(mimeType, fileType) {
    if (mimeType?.startsWith('image/')) return '🖼️';
    if (mimeType === 'application/pdf')  return '📄';
    if (mimeType?.includes('word'))      return '📝';
    if (mimeType?.includes('excel') || mimeType?.includes('spreadsheet')) return '📊';
    if (mimeType?.includes('presentation') || mimeType?.includes('powerpoint')) return '📑';
    if (mimeType?.includes('zip'))       return '🗜️';
    if (mimeType?.includes('hwp'))       return '📋';
    const icons = { '보장분석표': '📊', '인적사항': '🪪', '제안서': '📜', '청약서': '✍️', '이미지': '🖼️', 'PDF': '📄', '기타': '📎' };
    return icons[fileType] || '📎';
  }

  function fileTypeColor(type) {
    const colors = {
      '보장분석표': '#2563EB', '인적사항': '#EA580C',
      '제안서':    '#16A34A', '청약서':   '#CA8A04',
      '이미지':   '#9333EA', 'PDF':     '#DC2626', '기타': '#6B7280'
    };
    return colors[type] || '#6B7280';
  }

  function isMaskingEnabled() {
    return localStorage.getItem('masking') === '1';
  }

  // ── 직급 ────────────────────────────────────────────────────────
  const RANKS = ['FC', '팀장', '지사장', '본부장', '관리자'];

  function rankColor(rank) {
    const colors = {
      'FC':    '#64748B',
      '팀장':  '#0891B2',
      '지사장': '#2563EB',
      '본부장': '#7C3AED',
      '관리자': '#DC2626',
    };
    return colors[rank] || '#64748B';
  }

  function rankBadgeHtml(rank) {
    if (!rank) return '';
    return `<span class="rank-badge" style="--rank-color:${rankColor(rank)}">${escapeHtml(rank)}</span>`;
  }

  // 공용 자료실 수정 권한 (지사장 이상 / 관리자)
  function canManageTeam(user) {
    if (!user) return false;
    if (typeof user.can_manage_team === 'boolean') return user.can_manage_team;
    return user.role === 'admin' || ['지사장', '본부장', '관리자'].includes(user.rank);
  }

  // 팀원 관리 권한 (관리자)
  function canManageMembers(user) {
    if (!user) return false;
    if (typeof user.can_manage_members === 'boolean') return user.can_manage_members;
    return user.role === 'admin' || user.rank === '관리자';
  }

  // 주민번호 마스킹 (클라이언트 측)
  function maskRRN(text) {
    if (!isMaskingEnabled()) return text;
    return text.replace(/(\d{6})-([\d]{1})\d{6}/g, '$1-$2******');
  }

  function maskPhone(text) {
    if (!isMaskingEnabled()) return text;
    return text.replace(/(\d{3,4})[-.\s]?(\d{3,4})[-.\s]?(\d{4})/g, '$1-$2-****');
  }

  // ── XSS 방지 ───────────────────────────────────────────────────
  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  // ── 스켈레톤 로딩 ───────────────────────────────────────────────
  function skeletonCards(count = 6, aspect = '1') {
    return Array.from({ length: count }, () =>
      `<div class="file-card" style="pointer-events:none">
        <div class="file-card-thumb skeleton" style="aspect-ratio:${aspect}"></div>
        <div class="file-card-info">
          <div class="skeleton" style="height:11px;width:80%;margin-bottom:4px;border-radius:4px"></div>
          <div class="skeleton" style="height:10px;width:50%;border-radius:4px"></div>
        </div>
      </div>`
    ).join('');
  }

  function skeletonRows(count = 3, height = 80, radius = 10) {
    return `<div class="skeleton" style="height:${height}px;border-radius:${radius}px;margin-bottom:8px"></div>`.repeat(count);
  }

  function errorHtml(message) {
    return `<p style="color:var(--red-500);padding:20px">${escapeHtml(message)}</p>`;
  }

  // ── 뷰 전환 (네비게이션 활성 상태 포함) ─────────────────────────
  function activateView(name) {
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
  }

  // ── 길게 누르기 / 우클릭 ────────────────────────────────────────
  function addLongPress(el, callback, delay = 600) {
    let timer;
    el.addEventListener('touchstart', () => { timer = setTimeout(() => callback(), delay); }, { passive: true });
    el.addEventListener('touchend',   () => clearTimeout(timer), { passive: true });
    el.addEventListener('touchmove',  () => clearTimeout(timer), { passive: true });
    el.addEventListener('contextmenu', e => { e.preventDefault(); callback(e); });
  }

  // ── 폴더 메뉴 (열기 / 이름 변경 / 즐겨찾기 / 삭제) ──────────────
  // onOpen: 폴더 열기, onChanged(action): 'rename' | 'star' | 'delete' 후 갱신
  function folderActionMenu(folder, opts = {}) {
    if (!folder) return;

    const {
      renameTitle   = '폴더 이름 변경',
      deleteConfirm = `'${folder.name}' 폴더를 휴지통으로 이동할까요?`,
      deletedToast  = '폴더가 삭제되었습니다.',
      onOpen        = () => {},
      onChanged     = () => {},
    } = opts;

    Modal.open(
      escapeHtml(folder.name),
      `<div style="display:flex;flex-direction:column;gap:6px">
         <button class="settings-btn" id="folder-menu-open">📂 열기</button>
         <button class="settings-btn" id="folder-menu-rename">✏️ 이름 변경</button>
         <button class="settings-btn" id="folder-menu-star">${folder.is_starred ? '★ 즐겨찾기 해제' : '⭐ 즐겨찾기 추가'}</button>
         <button class="settings-btn btn-danger-text" id="folder-menu-delete">🗑 삭제</button>
       </div>`,
      ''
    );

    const run = async fn => {
      try { await fn(); } catch (e) { toast(e.message, 'error'); }
    };

    document.getElementById('folder-menu-open').onclick = () => {
      Modal.close();
      onOpen(folder);
    };

    document.getElementById('folder-menu-rename').onclick = () => {
      Modal.close();
      Modal.prompt(renameTitle, '새 이름 입력', newName => run(async () => {
        await API.folders.update(folder.id, { name: newName });
        toast('이름이 변경되었습니다.', 'success');
        onChanged('rename');
      }), folder.name);
    };

    document.getElementById('folder-menu-star').onclick = () => {
      Modal.close();
      run(async () => {
        await API.folders.star(folder.id);
        onChanged('star');
      });
    };

    document.getElementById('folder-menu-delete').onclick = () => {
      Modal.close();
      Modal.confirm(deleteConfirm, () => run(async () => {
        await API.folders.delete(folder.id);
        toast(deletedToast, 'success');
        if (FileManager.getCurrentFolderId() === folder.id) FileManager.openFolder(null);
        onChanged('delete');
      }), '삭제', true);
    };
  }

  // ── 파일 공유 링크 생성 ─────────────────────────────────────────
  function shareFileDialog(file) {
    Modal.open(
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

    document.getElementById('share-cancel-btn').onclick = () => Modal.close();
    document.getElementById('share-ok-btn').onclick = async () => {
      const expiresIn = +document.getElementById('share-expires').value;
      const password  = document.getElementById('share-password').value;

      try {
        const res = await API.shares.create({ file_id: file.id, expires_in: expiresIn, password: password || undefined });
        const url = res.data?.url;
        Modal.close();

        Modal.open('공유 링크 생성 완료',
          `<p style="font-size:13px;color:var(--text-muted);margin-bottom:12px">아래 링크로 파일을 공유하세요.</p>
           <div style="background:var(--bg-subtle);padding:12px;border-radius:var(--radius);word-break:break-all;font-size:13px;font-family:monospace;margin-bottom:12px">${escapeHtml(url)}</div>
           ${res.data?.expires_at ? `<p style="font-size:12px;color:var(--text-muted)">만료: ${formatDateFull(res.data.expires_at)}</p>` : ''}`,
          `<button class="btn-primary btn-full" id="share-copy-btn">🔗 링크 복사</button>
           <button class="btn-secondary btn-full" id="share-send-btn">📤 공유하기</button>`
        );
        document.getElementById('share-copy-btn').onclick = () => copyToClipboard(url);
        document.getElementById('share-send-btn').onclick = () => shareViaSystem(url, file.name);

      } catch (e) { toast(e.message, 'error'); }
    };
  }

  // ── 업로드 진행 UI ─────────────────────────────────────────────
  // addItem(label) → { progress(pct), succeed(), fail() }
  function uploadProgressBox(headerText) {
    const box = document.createElement('div');
    box.className = 'upload-progress';
    box.innerHTML = `<div class="upload-progress-header">${escapeHtml(headerText)}</div>
      <div class="upload-progress-items"></div>`;
    document.body.appendChild(box);

    const itemsEl  = box.querySelector('.upload-progress-items');
    const headerEl = box.querySelector('.upload-progress-header');

    return {
      setHeader(text) { headerEl.textContent = text; },
      addItem(label) {
        const itemEl = document.createElement('div');
        itemEl.className = 'upload-progress-item';
        itemEl.innerHTML = `<div class="upload-progress-name">${escapeHtml(label)}</div>
          <div class="upload-progress-bar-wrap"><div class="upload-progress-bar" style="width:0%"></div></div>`;
        itemsEl.appendChild(itemEl);
        const bar = itemEl.querySelector('.upload-progress-bar');
        return {
          progress(pct) { bar.style.width = pct + '%'; },
          succeed()     { bar.style.background = '#22C55E'; },
          fail()        { bar.style.background = '#EF4444'; },
        };
      },
      close(delay = 2000) { setTimeout(() => box.remove(), delay); },
    };
  }

  // ── 드래그앤드롭 ────────────────────────────────────────────────
  function setupDragDrop(onFiles) {
    const overlay = document.getElementById('drop-overlay');
    let dragCounter = 0;

    document.addEventListener('dragenter', e => {
      if (!e.dataTransfer.types.includes('Files')) return;
      e.preventDefault();
      dragCounter++;
      if (dragCounter === 1) overlay.classList.remove('hidden');
    });

    document.addEventListener('dragleave', e => {
      dragCounter--;
      if (dragCounter <= 0) { dragCounter = 0; overlay.classList.add('hidden'); }
    });

    document.addEventListener('dragover', e => {
      if (!e.dataTransfer.types.includes('Files')) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'copy';
    });

    document.addEventListener('drop', e => {
      e.preventDefault();
      overlay.classList.add('hidden');
      dragCounter = 0;
      const files = Array.from(e.dataTransfer.files);
      if (files.length) onFiles(files);
    });
  }

  // ── 스와이프 제스처 ─────────────────────────────────────────────
  function addSwipe(el, onLeft, onRight, threshold = 60) {
    let startX = null;
    el.addEventListener('touchstart', e => { startX = e.touches[0].clientX; }, { passive: true });
    el.addEventListener('touchend', e => {
      if (startX === null) return;
      const diff = startX - e.changedTouches[0].clientX;
      if (Math.abs(diff) > threshold) {
        diff > 0 ? onLeft?.(el) : onRight?.(el);
      }
      startX = null;
    }, { passive: true });
  }

  // ── 무한 스크롤 ─────────────────────────────────────────────────
  function setupInfiniteScroll(container, callback) {
    const obs = new IntersectionObserver(entries => {
      if (entries[0].isIntersecting) callback();
    }, { rootMargin: '200px' });
    const sentinel = document.createElement('div');
    sentinel.style.height = '1px';
    container.appendChild(sentinel);
    obs.observe(sentinel);
    return () => obs.disconnect();
  }

  // ── 디바운스 ────────────────────────────────────────────────────
  function debounce(fn, wait = 300) {
    let timer;
    return (...args) => { clearTimeout(timer); timer = setTimeout(() => fn(...args), wait); };
  }

  // ── 클립보드 ────────────────────────────────────────────────────
  async function copyToClipboard(text) {
    try {
      await navigator.clipboard.writeText(text);
      toast('클립보드에 복사되었습니다.', 'success');
    } catch {
      const ta = document.createElement('textarea');
      ta.value = text; ta.style.cssText = 'position:fixed;left:-9999px';
      document.body.appendChild(ta); ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
      toast('복사되었습니다.', 'success');
    }
  }

  // ── 색상 피커 헬퍼 ─────────────────────────────────────────────
  const FOLDER_COLORS = [
    '#4F81C7','#E57373','#66BB6A','#FFA726','#AB47BC',
    '#26A69A','#EC407A','#42A5F5','#8D6E63','#78909C',
  ];

  function colorPickerHtml(selected = '#4F81C7') {
    return `<div class="color-picker-row" style="display:flex;gap:8px;flex-wrap:wrap;padding:8px 0">
      ${FOLDER_COLORS.map(c =>
        `<button type="button" class="color-dot" data-color="${c}"
                 style="width:28px;height:28px;border-radius:50%;background:${c};border:${c === selected ? '3px solid var(--text)' : '2px solid transparent'};cursor:pointer;transition:transform .15s"
                 onclick="this.closest('.color-picker-row').querySelectorAll('.color-dot').forEach(d=>d.style.border='2px solid transparent');this.style.border='3px solid var(--text)';document.getElementById('folder-color-val').value='${c}'"></button>`
      ).join('')}
      <input type="color" id="folder-color-custom" style="width:28px;height:28px;padding:0;border:none;cursor:pointer;border-radius:50%;overflow:hidden" value="${selected}" title="직접 선택"
             oninput="document.getElementById('folder-color-val').value=this.value" />
    </div>
    <input type="hidden" id="folder-color-val" value="${selected}" />`;
  }

  // ── 카카오 공유 ────────────────────────────────────────────────
  function shareViaKakao(url, title, description = '') {
    // 카카오톡 URL 스킴 (앱이 설치된 경우)
    const kakaoUrl = `kakaolink://send?url=${encodeURIComponent(url)}&text=${encodeURIComponent(title + '\n' + description)}`;
    const webUrl   = `https://sharer.kakao.com/talk/friends/picker/link?app_key=YOUR_KAKAO_KEY&link_ver=4.0&template_object=${encodeURIComponent(JSON.stringify({ object_type: 'feed', content: { title, description, link: { mobile_web_url: url, web_url: url } } }))}`;

    // 모바일에서 카카오톡 앱 시도
    if (/iPhone|iPad|Android/i.test(navigator.userAgent)) {
      const tryApp = window.open(kakaoUrl);
      setTimeout(() => { if (!tryApp || tryApp.closed) window.open(webUrl, '_blank'); }, 500);
    } else {
      window.open(webUrl, '_blank', 'width=500,height=600');
    }
  }

  function shareViaSystem(url, title) {
    if (navigator.share) {
      navigator.share({ title, url }).catch(() => {});
    } else {
      copyToClipboard(url);
    }
  }

  return {
    toast, Modal, formatBytes, formatDate, formatDateFull,
    fileIcon, fileTypeColor, escapeHtml, skeletonCards, skeletonRows, errorHtml,
    activateView, addLongPress, folderActionMenu, shareFileDialog, uploadProgressBox,
    FILE_TYPES,
    setupDragDrop, addSwipe, setupInfiniteScroll, debounce,
    copyToClipboard, colorPickerHtml, FOLDER_COLORS,
    shareViaKakao, shareViaSystem, maskRRN, maskPhone, isMaskingEnabled,
    RANKS, rankColor, rankBadgeHtml, canManageTeam, canManageMembers,
  };
})();
