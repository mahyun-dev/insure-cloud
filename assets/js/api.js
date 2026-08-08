/**
 * api.js — API 클라이언트 (fetch wrapper)
 * 자동 토큰 갱신, 에러 처리 포함
 */

const API = (() => {
  const BASE = '/api';
  let _accessToken  = null;
  let _refreshToken = null;
  let _refreshing   = null; // 중복 갱신 방지용 promise

  // ── 초기화 ─────────────────────────────────────────────────────
  function init() {
    _accessToken  = sessionStorage.getItem('at');
    _refreshToken = localStorage.getItem('rt');
  }

  function setTokens(at, rt) {
    _accessToken = at;
    if (at) sessionStorage.setItem('at', at); else sessionStorage.removeItem('at');
    if (rt !== undefined) {
      _refreshToken = rt;
      if (rt) localStorage.setItem('rt', rt); else localStorage.removeItem('rt');
    }
  }

  function clearTokens() {
    _accessToken = _refreshToken = null;
    sessionStorage.removeItem('at');
    localStorage.removeItem('rt');
  }

  function getRefreshToken() { return _refreshToken; }
  function getAccessToken()  { return _accessToken; }

  // ── 핵심 fetch 래퍼 ────────────────────────────────────────────
  async function request(method, path, body = null, opts = {}) {
    const url = path.startsWith('http') ? path : `${BASE}${path}`;
    const headers = { 'Content-Type': 'application/json', ...opts.headers };

    if (_accessToken) headers['Authorization'] = `Bearer ${_accessToken}`;

    const config = { method, headers };
    if (body && !(body instanceof FormData)) {
      config.body = JSON.stringify(body);
    } else if (body instanceof FormData) {
      delete headers['Content-Type']; // 브라우저가 자동 설정
      config.body = body;
    }

    let res = await fetch(url, config);

    // 토큰 만료 → 자동 갱신
    if (res.status === 401 && _refreshToken && !opts._retried) {
      const refreshed = await _doRefresh();
      if (refreshed) {
        headers['Authorization'] = `Bearer ${_accessToken}`;
        config.headers = headers;
        res = await fetch(url, config);
      } else {
        clearTokens();
        window.dispatchEvent(new Event('auth:logout'));
        throw new ApiError('세션이 만료되었습니다. 다시 로그인해주세요.', 401);
      }
    }

    if (res.status === 204) return null;

    let data;
    try { data = await res.json(); } catch { data = null; }

    if (!res.ok) {
      const msg = data?.message || `서버 오류 (${res.status})`;
      throw new ApiError(msg, res.status, data);
    }

    return data;
  }

  async function _doRefresh() {
    if (_refreshing) return _refreshing;

    _refreshing = (async () => {
      try {
        const res = await fetch(`${BASE}/auth/refresh`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ refresh_token: _refreshToken }),
        });
        if (!res.ok) return false;
        const data = await res.json();
        if (data?.data?.access_token) {
          setTokens(data.data.access_token, data.data.refresh_token);
          return true;
        }
        return false;
      } catch { return false; }
      finally  { _refreshing = null; }
    })();

    return _refreshing;
  }

  // ── 파일 업로드 (진행률 포함) ───────────────────────────────────
  function upload(path, formData, onProgress) {
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      xhr.open('POST', `${BASE}${path}`);
      if (_accessToken) xhr.setRequestHeader('Authorization', `Bearer ${_accessToken}`);

      xhr.upload.onprogress = e => {
        if (e.lengthComputable && onProgress) {
          onProgress(Math.round((e.loaded / e.total) * 100));
        }
      };

      xhr.onload = () => {
        try {
          const data = JSON.parse(xhr.responseText);
          if (xhr.status >= 200 && xhr.status < 300) resolve(data);
          else reject(new ApiError(data.message || '업로드 실패', xhr.status, data));
        } catch { reject(new ApiError('응답 파싱 오류', xhr.status)); }
      };

      xhr.onerror   = () => reject(new ApiError('네트워크 오류'));
      xhr.ontimeout = () => reject(new ApiError('업로드 시간 초과'));
      xhr.timeout   = 300_000; // 5분

      xhr.send(formData);
    });
  }

  // ── 편의 메서드 ────────────────────────────────────────────────
  const get    = (p, q) => request('GET',    p + (q ? '?' + new URLSearchParams(q) : ''));
  const post   = (p, b) => request('POST',   p, b);
  const put    = (p, b) => request('PUT',    p, b);
  const del    = (p, b) => request('DELETE', p, b);
  const patch  = (p, b) => request('PATCH',  p, b);

  // ── Auth ──────────────────────────────────────────────────────
  const auth = {
    login:          b => post('/auth/login', b),
    logout:         b => post('/auth/logout', b),
    register:       b => post('/auth/register', b),
    me:             ()=> get('/auth/me'),
    refresh:        b => post('/auth/refresh', b),
    changePassword: b => post('/auth/change-password', b),
    sessions:       ()=> get('/auth/sessions'),
    revokeSession:  id=> del('/auth/sessions', { session_id: id }),
    revokeAll:      ()=> del('/auth/sessions'),
    setup2fa:       ()=> get('/auth/2fa/setup'),
    enable2fa:      b => post('/auth/2fa/enable', b),
    disable2fa:     b => del('/auth/2fa', b),  // DELETE는 body 허용
    setPin:         b => post('/auth/pin/set', b),
    verifyPin:      b => post('/auth/pin/verify', b),
  };

  // ── Folders ───────────────────────────────────────────────────
  const folders = {
    list:           q => get('/folders', q),
    teamList:       ()=> get('/folders', { team: '1' }),
    get:            id=> get(`/folders/${id}`),
    create:         b => post('/folders', b),
    createCustomer: b => post('/folders/customer', b),
    update:        (id, b) => put(`/folders/${id}`, b),
    delete:        (id, permanent=false) => del(`/folders/${id}${permanent ? '?permanent=1' : ''}`),
    star:           id=> post(`/folders/${id}/star`),
  };

  // ── Files ─────────────────────────────────────────────────────
  const files = {
    list:          q  => get('/files', q),
    get:           id => get(`/files/${id}`),
    upload:       (fd, onProg) => upload('/files/upload', fd, onProg),
    update:       (id, b) => put(`/files/${id}`, b),
    delete:       (id, permanent=false) => del(`/files/${id}${permanent ? '?permanent=1' : ''}`),
    downloadUrl:  (id) => _withAccessToken(`${BASE}/files/${id}/download`),
    previewUrl:   (id) => _withAccessToken(`${BASE}/files/${id}/preview`),
    thumbUrl:     (id) => `${BASE}/files/${id}/preview?thumb=1`,
    versions:     (id) => get(`/files/${id}/versions`),
    star:         (id) => post(`/files/${id}/star`),
    bulk:         (b)  => post('/files/bulk', b),
    replace:      (id, fd, onProg) => upload(`/files/${id}/replace`, fd, onProg),
    updateContent:(id, b) => put(`/files/${id}/content`, b),
    createText:   (b)  => post('/files/create-text', b),
    // 텍스트 파일 원문 읽기 (미리보기/편집 공통)
    fetchText:    async (id) => {
      const res = await fetch(files.previewUrl(id), {
        headers: { Authorization: `Bearer ${getAccessToken()}` }
      });
      return res.text();
    },
  };

  // ── Folders/Files combined (folder detail) ────────────────────
  const folderDetail = (id, q) => get(`/folders/${id}`, q);

  // ── Search ────────────────────────────────────────────────────
  const search = q => get('/search', q);

  // ── Trash ─────────────────────────────────────────────────────
  const trash = {
    list:    q  => get('/trash', q),
    restore: (id, type='file') => post(`/trash/${id}/restore?type=${type}`),
    purge:   (id, type='file') => del(`/trash/${id}?type=${type}`),
    empty:   ()=> del('/trash/empty'),
  };

  // ── Notes ─────────────────────────────────────────────────────
  const notes = {
    list:   q  => get('/notes', q),
    create: b  => post('/notes', b),
    update: (id, b) => put(`/notes/${id}`, b),
    delete: id => del(`/notes/${id}`),
  };

  // ── Shares ────────────────────────────────────────────────────
  const shares = {
    list:     ()  => get('/shares'),
    create:   b   => post('/shares', b),
    revoke:   id  => del(`/shares/${id}`),
    info:     tok => get(`/shares/${tok}?action=info`),
    download: tok => `${BASE}/shares/${tok}?action=download`,
  };

  // ── Stats ─────────────────────────────────────────────────────
  const stats = () => get('/stats');

  // ── Users (팀원 관리) ─────────────────────────────────────────
  const users = {
    list:   ()      => get('/users'),
    update: (id, b) => put(`/users/${id}`, b),
  };

  function _withAccessToken(url) {
    if (!_accessToken) return url;
    const sep = url.includes('?') ? '&' : '?';
    return `${url}${sep}access_token=${encodeURIComponent(_accessToken)}`;
  }

  return {
    init, setTokens, clearTokens, getRefreshToken, getAccessToken,
    get, post, put, del, patch, upload, request,
    auth, folders, files, folderDetail, search, trash, notes, shares, stats, users,
  };
})();

class ApiError extends Error {
  constructor(message, status = 0, data = null) {
    super(message);
    this.name   = 'ApiError';
    this.status = status;
    this.data   = data;
  }
}
