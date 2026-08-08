/**
 * pwa.js — PWA 서비스워커 등록, 설치 배너, 오프라인 감지
 */

(function () {
  // Service Worker 등록
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('/sw.js', { scope: '/' })
        .then(reg => {
          reg.update();

          // waiting 중인 SW가 있으면 즉시 활성화
          if (reg.waiting) {
            reg.waiting.postMessage({ type: 'SKIP_WAITING' });
          }

          // 업데이트 감지
          reg.addEventListener('updatefound', () => {
            const newWorker = reg.installing;
            newWorker.addEventListener('statechange', () => {
              if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                showUpdateBanner();
              }
            });
          });
        })
        .catch(() => { /* SW 실패는 무시 */ });
    });

    // 새 SW가 컨트롤러로 바뀌면 자동 새로고침
    let refreshing = false;
    navigator.serviceWorker.addEventListener('controllerchange', () => {
      if (refreshing) return;
      refreshing = true;
      window.location.reload();
    });
  }

  // 업데이트 배너
  function showUpdateBanner() {
    const banner = document.createElement('div');
    banner.style.cssText = `
      position:fixed; bottom:calc(var(--nav-height) + var(--safe-bottom) + 16px); left:50%;
      transform:translateX(-50%); background:var(--blue-800); color:white;
      padding:12px 20px; border-radius:var(--radius-full); z-index:900;
      display:flex; align-items:center; gap:12px; box-shadow:var(--shadow-lg);
      font-size:13px; font-weight:600; width:min(340px,90vw);
    `;
    banner.innerHTML = `
      <span>새 버전이 있습니다.</span>
      <button id="pwa-update-now" style="background:rgba(255,255,255,.2);border:none;color:white;padding:6px 14px;border-radius:20px;cursor:pointer;font-weight:700;font-size:13px">업데이트</button>
    `;
    document.body.appendChild(banner);
    banner.querySelector('#pwa-update-now')?.addEventListener('click', async () => {
      const reg = await navigator.serviceWorker.getRegistration('/');
      if (reg?.waiting) {
        reg.waiting.postMessage({ type: 'SKIP_WAITING' });
      } else {
        window.location.reload();
      }
    });
    setTimeout(() => banner.remove(), 10000);
  }

  // 홈 화면 추가 배너 (iOS / Android)
  let deferredPrompt = null;

  window.addEventListener('beforeinstallprompt', e => {
    e.preventDefault();
    deferredPrompt = e;

    // 이미 설치됐거나 배너를 닫은 경우 스킵
    if (localStorage.getItem('pwa_dismissed')) return;

    setTimeout(showInstallBanner, 3000);
  });

  function showInstallBanner() {
    if (!deferredPrompt) return;

    const banner = document.createElement('div');
    banner.id = 'pwa-install-banner';
    banner.style.cssText = `
      position:fixed; bottom:calc(var(--nav-height) + var(--safe-bottom) + 16px); left:16px; right:16px;
      background:var(--bg-card); border:1px solid var(--border); border-radius:var(--radius-lg);
      padding:16px; z-index:900; box-shadow:var(--shadow-lg);
      display:flex; align-items:center; gap:12px;
    `;
    banner.innerHTML = `
      <div style="font-size:40px;flex-shrink:0">📲</div>
      <div style="flex:1">
        <div style="font-weight:700;font-size:14px;margin-bottom:2px">홈 화면에 추가</div>
        <div style="font-size:12px;color:var(--text-muted)">앱처럼 빠르게 접근하세요</div>
      </div>
      <button id="pwa-install-btn" style="background:var(--primary);color:white;padding:8px 16px;border-radius:var(--radius-full);font-size:13px;font-weight:700;white-space:nowrap">추가</button>
      <button id="pwa-dismiss-btn" style="color:var(--text-muted);font-size:20px;line-height:1;padding:4px">✕</button>
    `;
    document.body.appendChild(banner);

    document.getElementById('pwa-install-btn').addEventListener('click', async () => {
      deferredPrompt.prompt();
      const result = await deferredPrompt.userChoice;
      if (result.outcome === 'accepted') {
        Utils.toast('홈 화면에 추가되었습니다!', 'success');
      }
      deferredPrompt = null;
      banner.remove();
    });

    document.getElementById('pwa-dismiss-btn').addEventListener('click', () => {
      localStorage.setItem('pwa_dismissed', '1');
      banner.remove();
    });
  }

  // iOS Safari 안내
  function isIosSafari() {
    const ua = navigator.userAgent;
    return /iphone|ipad|ipod/i.test(ua) && /safari/i.test(ua) && !/crios|fxios/i.test(ua);
  }

  if (isIosSafari() && !navigator.standalone && !localStorage.getItem('ios_pwa_dismissed')) {
    setTimeout(() => {
      const banner = document.createElement('div');
      banner.style.cssText = `
        position:fixed; bottom:calc(var(--nav-height) + var(--safe-bottom) + 16px); left:16px; right:16px;
        background:var(--bg-card); border:1px solid var(--border); border-radius:var(--radius-lg);
        padding:16px; z-index:900; box-shadow:var(--shadow-lg);
      `;
      banner.innerHTML = `
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
          <div style="font-weight:700;font-size:14px">📲 홈 화면에 추가하기</div>
          <button id="ios-dismiss" style="color:var(--text-muted);font-size:20px">✕</button>
        </div>
        <div style="font-size:13px;color:var(--text-secondary);line-height:1.6">
          Safari 하단의 <strong>공유</strong> 버튼(□↑)을 눌러 <strong>'홈 화면에 추가'</strong>를 선택하세요.
        </div>`;
      document.body.appendChild(banner);
      document.getElementById('ios-dismiss').onclick = () => {
        localStorage.setItem('ios_pwa_dismissed', '1');
        banner.remove();
      };
      setTimeout(() => banner.remove(), 12000);
    }, 5000);
  }

  // 오프라인 감지
  function updateOnlineStatus() {
    const online = navigator.onLine;
    const el = document.getElementById('offline-banner');
    if (!online) {
      if (!el) {
        const b = document.createElement('div');
        b.id = 'offline-banner';
        b.style.cssText = `
          position:fixed; top:var(--header-height); left:0; right:0; z-index:200;
          background:#D97706; color:white; text-align:center;
          padding:8px; font-size:13px; font-weight:600;
        `;
        b.textContent = '⚠ 오프라인 상태입니다. 일부 기능이 제한됩니다.';
        document.body.appendChild(b);
      }
    } else {
      el?.remove();
    }
  }

  window.addEventListener('online', updateOnlineStatus);
  window.addEventListener('offline', updateOnlineStatus);
  updateOnlineStatus();

})();
