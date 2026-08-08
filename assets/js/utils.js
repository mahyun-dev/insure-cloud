/**
 * utils.js — 공통 유틸리티
 */

const Utils = (() => {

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
    fileIcon, fileTypeColor, escapeHtml, skeletonCards,
    setupDragDrop, addSwipe, setupInfiniteScroll, debounce,
    copyToClipboard, colorPickerHtml, FOLDER_COLORS,
    shareViaKakao, shareViaSystem, maskRRN, maskPhone, isMaskingEnabled,
    RANKS, rankColor, rankBadgeHtml, canManageTeam, canManageMembers,
  };
})();
