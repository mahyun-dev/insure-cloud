const CACHE_NAME = 'insurecloud-v20260804';
const STATIC_ASSETS = [
  '/',
  '/index.html',
  '/manifest.json',
  '/assets/icons/icon-192.png',
  '/assets/icons/icon-512.png',
];

// 설치 시 핵심 자산만 프리캐시
self.addEventListener('install', e => {
  e.waitUntil(
    caches.open(CACHE_NAME)
      .then(cache => cache.addAll(STATIC_ASSETS))
      .then(() => self.skipWaiting())
  );
});

// 활성화 시 구버전 캐시 삭제
self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== CACHE_NAME).map(k => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

// 클라이언트에서 즉시 활성화 요청
self.addEventListener('message', e => {
  if (e.data && e.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('fetch', e => {
  const url = new URL(e.request.url);

  // API 요청은 항상 네트워크 우선
  if (url.pathname.startsWith('/api/')) {
    e.respondWith(
      fetch(e.request).catch(() =>
        new Response(JSON.stringify({ success: false, message: '오프라인 상태입니다.' }), {
          headers: { 'Content-Type': 'application/json' },
          status: 503,
        })
      )
    );
    return;
  }

  if (e.request.method !== 'GET') return;

  const isNavigate = e.request.mode === 'navigate';
  const isCoreAsset =
    url.pathname === '/index.html' ||
    url.pathname.startsWith('/assets/js/') ||
    url.pathname.startsWith('/assets/css/');

  // 핵심 화면/스크립트는 최신본 우선
  if (isNavigate || isCoreAsset) {
    e.respondWith(
      fetch(e.request)
        .then(res => {
          if (res && res.status === 200) {
            const clone = res.clone();
            caches.open(CACHE_NAME).then(c => c.put(e.request, clone));
          }
          return res;
        })
        .catch(async () => {
          const cached = await caches.match(e.request);
          if (cached) return cached;
          if (isNavigate) return caches.match('/index.html');
          return new Response('', { status: 503, statusText: 'Offline' });
        })
    );
    return;
  }

  // 기타 정적 자산은 캐시 우선
  e.respondWith(
    caches.match(e.request).then(cached => {
      if (cached) return cached;
      return fetch(e.request).then(res => {
        if (res && res.status === 200) {
          const clone = res.clone();
          caches.open(CACHE_NAME).then(c => c.put(e.request, clone));
        }
        return res;
      });
    })
  );
});

// 백그라운드 동기화 (확장 포인트)
self.addEventListener('sync', e => {
  if (e.tag === 'sync-uploads') {
    e.waitUntil(syncPendingUploads());
  }
});

async function syncPendingUploads() {
  // pending uploads는 IndexedDB에서 처리 (기본 구현)
}
