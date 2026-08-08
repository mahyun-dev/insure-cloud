/**
 * auth.js — 인증 상태 관리, 로그인/로그아웃 UI
 */

const Auth = (() => {
  let _user = null;
  let _pinEnabled = false;
  let _pinVerified = false;

  // ── 초기화 ─────────────────────────────────────────────────────
  async function init() {
    API.init();

    const rt = API.getRefreshToken();
    const at = API.getAccessToken();

    if (!rt) { showAuthScreen(); return; }

    // access token이 없으면 refresh 시도
    if (!at) {
      const ok = await _tryRefresh();
      if (!ok) { showAuthScreen(); return; }
    }

    // 사용자 정보 로드
    try {
      const res = await API.auth.me();
      _user = res.data;
      _pinEnabled = !!localStorage.getItem('pin_enabled');
      if (_pinEnabled && !_pinVerified) {
        showPinLock();
      } else {
        onAuthenticated();
      }
    } catch {
      API.clearTokens();
      showAuthScreen();
    }
  }

  async function _tryRefresh() {
    const rt = API.getRefreshToken();
    if (!rt) return false;
    try {
      const res = await API.auth.refresh({ refresh_token: rt });
      if (res?.data?.access_token) {
        API.setTokens(res.data.access_token, res.data.refresh_token);
        return true;
      }
      return false;
    } catch { return false; }
  }

  // ── 로그인 ─────────────────────────────────────────────────────
  async function login(email, password, totpCode) {
    const body = { email, password };
    if (totpCode) body.totp_code = totpCode;

    const res = await API.auth.login(body);

    if (res?.requires_2fa) return { requires_2fa: true };

    if (res?.data?.access_token) {
      API.setTokens(res.data.access_token, res.data.refresh_token);
      _user = res.data.user;
      onAuthenticated();
      return { success: true };
    }
    throw new Error('로그인 응답이 올바르지 않습니다.');
  }

  // ── 로그아웃 ───────────────────────────────────────────────────
  async function logout() {
    const rt = API.getRefreshToken();
    try { await API.auth.logout({ refresh_token: rt }); } catch { /* ignore */ }
    API.clearTokens();
    _user = null;
    _pinVerified = false;
    showAuthScreen();
  }

  // ── 회원가입 ───────────────────────────────────────────────────
  async function register(name, email, password, rank) {
    const res = await API.auth.register({ name, email, password, rank });
    return res;
  }

  // ── PIN 잠금 ────────────────────────────────────────────────────
  function showPinLock() {
    document.getElementById('app-loader').classList.add('hidden');
    document.getElementById('app').classList.add('hidden');
    document.getElementById('auth-screen').classList.add('hidden');
    document.getElementById('pin-lock-screen').classList.remove('hidden');
    initPinKeypad();
  }

  function initPinKeypad() {
    let pinValue = '';
    const dotsEl = document.getElementById('pin-dots');
    const dots    = dotsEl.querySelectorAll('span');
    const errEl   = document.getElementById('pin-error');

    const updateDots = () => {
      dots.forEach((d, i) => d.classList.toggle('filled', i < pinValue.length));
    };

    document.getElementById('pin-keypad').addEventListener('click', async e => {
      const d = e.target.dataset.digit;
      if (d === undefined) return;

      if (d === 'clear')  { pinValue = ''; errEl.classList.add('hidden'); updateDots(); return; }
      if (d === 'delete') { pinValue = pinValue.slice(0, -1); updateDots(); return; }

      if (pinValue.length >= 6) return;
      pinValue += d;
      updateDots();

      if (pinValue.length >= 4) {
        try {
          await API.auth.verifyPin({ pin: pinValue });
          _pinVerified = true;
          document.getElementById('pin-lock-screen').classList.add('hidden');
          onAuthenticated();
        } catch {
          errEl.classList.remove('hidden');
          pinValue = '';
          updateDots();
          // 흔들림 효과
          dotsEl.style.animation = 'none';
          dotsEl.offsetHeight;
          dotsEl.style.animation = '';
        }
      }
    });

    document.getElementById('pin-skip').addEventListener('click', () => {
      document.getElementById('pin-lock-screen').classList.add('hidden');
      logout();
    });
  }

  // ── 인증 성공 후 ────────────────────────────────────────────────
  function onAuthenticated() {
    document.getElementById('app-loader').classList.add('hidden');
    document.getElementById('auth-screen').classList.add('hidden');
    document.getElementById('pin-lock-screen').classList.add('hidden');
    document.getElementById('app').classList.remove('hidden');
    window.dispatchEvent(new CustomEvent('auth:ready', { detail: _user }));
  }

  function showAuthScreen() {
    document.getElementById('app-loader').classList.add('hidden');
    document.getElementById('app').classList.add('hidden');
    document.getElementById('pin-lock-screen').classList.add('hidden');
    document.getElementById('auth-screen').classList.remove('hidden');
  }

  // ── 로그인/회원가입 폼 초기화 ────────────────────────────────────
  function initAuthForms() {
    // 탭 전환
    document.querySelectorAll('.auth-tab').forEach(tab => {
      tab.addEventListener('click', () => {
        document.querySelectorAll('.auth-tab').forEach(t => t.classList.remove('active'));
        tab.classList.add('active');
        const target = tab.dataset.tab;
        document.getElementById('login-form').classList.toggle('hidden', target !== 'login');
        document.getElementById('signup-form').classList.toggle('hidden', target !== 'signup');
      });
    });

    // 비밀번호 표시/숨기기
    document.querySelectorAll('.btn-eye').forEach(btn => {
      btn.addEventListener('click', () => {
        const input = document.getElementById(btn.dataset.target);
        if (input) {
          input.type = input.type === 'password' ? 'text' : 'password';
          btn.textContent = input.type === 'password' ? '👁' : '🙈';
        }
      });
    });

    // 로그인 폼
    document.getElementById('login-form').addEventListener('submit', async e => {
      e.preventDefault();
      const email    = document.getElementById('login-email').value.trim();
      const password = document.getElementById('login-password').value;
      const totp     = document.getElementById('login-totp').value.trim();
      const errEl    = document.getElementById('login-error');
      const btn      = document.getElementById('login-submit');

      errEl.classList.add('hidden');
      btn.disabled    = true;
      btn.textContent = '로그인 중...';

      try {
        const result = await login(email, password, totp || undefined);
        if (result?.requires_2fa) {
          document.getElementById('totp-group').classList.remove('hidden');
          document.getElementById('login-totp').focus();
          errEl.textContent = '2FA 코드를 입력해주세요.';
          errEl.classList.remove('hidden');
        }
      } catch (err) {
        errEl.textContent = err.message;
        errEl.classList.remove('hidden');
      } finally {
        btn.disabled    = false;
        btn.textContent = '로그인';
      }
    });

    // 회원가입 폼
    document.getElementById('signup-form').addEventListener('submit', async e => {
      e.preventDefault();
      const name     = document.getElementById('signup-name').value.trim();
      const rank     = document.getElementById('signup-rank')?.value || 'FC';
      const email    = document.getElementById('signup-email').value.trim();
      const password = document.getElementById('signup-password').value;
      const confirm  = document.getElementById('signup-confirm').value;
      const errEl    = document.getElementById('signup-error');
      const btn      = document.getElementById('signup-submit');

      errEl.classList.add('hidden');

      if (password !== confirm) {
        errEl.textContent = '비밀번호가 일치하지 않습니다.';
        errEl.classList.remove('hidden');
        return;
      }

      btn.disabled    = true;
      btn.textContent = '처리 중...';

      try {
        await register(name, email, password, rank);
        Utils.toast('회원가입이 완료되었습니다. 로그인해주세요.', 'success');
        // 로그인 탭으로 전환
        document.querySelector('[data-tab="login"]').click();
        document.getElementById('login-email').value = email;
      } catch (err) {
        errEl.textContent = err.message;
        errEl.classList.remove('hidden');
      } finally {
        btn.disabled    = false;
        btn.textContent = '회원가입';
      }
    });
  }

  function getUser() { return _user; }
  function setUser(u) { _user = u; }

  // ── 앱 비활성화 시 PIN 재요청 ────────────────────────────────────
  function setupVisibilityLock() {
    let hiddenAt = null;
    const PIN_LOCK_AFTER = 5 * 60 * 1000; // 5분

    document.addEventListener('visibilitychange', () => {
      if (!_user) return;
      if (document.hidden) {
        hiddenAt = Date.now();
      } else {
        if (_pinEnabled && hiddenAt && Date.now() - hiddenAt > PIN_LOCK_AFTER) {
          _pinVerified = false;
          showPinLock();
        }
        hiddenAt = null;
      }
    });
  }

  return { init, login, logout, register, getUser, setUser, initAuthForms, setupVisibilityLock };
})();
