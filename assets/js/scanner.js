/**
 * scanner.js — 모바일 문서 스캐너 (카메라 + Canvas 처리)
 */

const Scanner = (() => {
  let _stream     = null;
  let _facingMode = 'environment';
  let _flashOn    = false;
  let _capturedBlob = null;
  let _enhanced   = false;

  function init() {
    document.getElementById('scanner-close').addEventListener('click', close);
    document.getElementById('scanner-capture').addEventListener('click', capture);
    document.getElementById('scanner-flip').addEventListener('click', flipCamera);
    document.getElementById('scanner-flash').addEventListener('click', toggleFlash);
    document.getElementById('scanner-gallery').addEventListener('click', openGallery);
    document.getElementById('scanner-file-input').addEventListener('change', e => {
      if (e.target.files[0]) processImageFile(e.target.files[0]);
    });
    document.getElementById('scanner-retake').addEventListener('click', retake);
    document.getElementById('scanner-save-btn').addEventListener('click', save);
    document.getElementById('scan-rotate').addEventListener('click', rotate);
    document.getElementById('scan-enhance').addEventListener('click', toggleEnhance);
  }

  async function open(targetFolderId) {
    Scanner._targetFolder = targetFolderId ?? null;
    const screen = document.getElementById('scanner-screen');
    screen.classList.remove('hidden');
    document.body.style.overflow = 'hidden';

    await startCamera();
  }

  function close() {
    stopCamera();
    document.getElementById('scanner-screen').classList.add('hidden');
    document.getElementById('scanner-preview-screen').classList.add('hidden');
    document.body.style.overflow = '';
    _capturedBlob = null;
  }

  async function startCamera() {
    try {
      _stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: _facingMode, width: { ideal: 1920 }, height: { ideal: 1080 } },
        audio: false
      });
      const video = document.getElementById('scanner-video');
      video.srcObject = _stream;
      await video.play();
    } catch (err) {
      Utils.toast('카메라 접근 권한이 필요합니다.', 'error');
      close();
    }
  }

  function stopCamera() {
    if (_stream) { _stream.getTracks().forEach(t => t.stop()); _stream = null; }
    _flashOn = false;
  }

  async function flipCamera() {
    _facingMode = _facingMode === 'environment' ? 'user' : 'environment';
    stopCamera();
    await startCamera();
  }

  function toggleFlash() {
    const track = _stream?.getVideoTracks()[0];
    if (!track) return;
    try {
      _flashOn = !_flashOn;
      track.applyConstraints({ advanced: [{ torch: _flashOn }] });
      document.getElementById('scanner-flash').style.color = _flashOn ? '#FBBF24' : 'white';
    } catch { Utils.toast('플래시를 지원하지 않는 기기입니다.', 'warn'); }
  }

  function openGallery() {
    const inp = document.getElementById('scanner-file-input');
    inp.removeAttribute('capture');
    inp.click();
  }

  // ── 촬영 ────────────────────────────────────────────────────────
  function capture() {
    const video  = document.getElementById('scanner-video');
    const canvas = document.getElementById('scanner-canvas');
    canvas.width  = video.videoWidth  || 1280;
    canvas.height = video.videoHeight || 720;

    const ctx = canvas.getContext('2d');
    ctx.drawImage(video, 0, 0);

    canvas.toBlob(blob => {
      _capturedBlob = blob;
      showPreview(canvas);
    }, 'image/jpeg', 0.92);
  }

  function processImageFile(file) {
    const reader = new FileReader();
    reader.onload = e => {
      const img = new Image();
      img.onload = () => {
        const canvas = document.getElementById('scanner-canvas');
        canvas.width  = img.naturalWidth;
        canvas.height = img.naturalHeight;
        canvas.getContext('2d').drawImage(img, 0, 0);
        canvas.toBlob(blob => {
          _capturedBlob = blob;
          showPreview(canvas);
        }, 'image/jpeg', 0.92);
      };
      img.src = e.target.result;
    };
    reader.readAsDataURL(file);
  }

  // ── 미리보기 ────────────────────────────────────────────────────
  function showPreview(srcCanvas) {
    const previewCanvas = document.getElementById('scanner-preview-canvas');
    previewCanvas.width  = srcCanvas.width;
    previewCanvas.height = srcCanvas.height;
    previewCanvas.getContext('2d').drawImage(srcCanvas, 0, 0);

    previewCanvas.style.cssText = 'width:100%;max-height:calc(100vh - 200px);object-fit:contain';

    document.getElementById('scanner-preview-screen').classList.remove('hidden');
    _enhanced = false;
  }

  // ── 화질 보정 (grayscale + contrast) ────────────────────────────
  function toggleEnhance() {
    const canvas = document.getElementById('scanner-preview-canvas');
    const ctx    = canvas.getContext('2d');
    const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
    const data    = imgData.data;

    if (!_enhanced) {
      // 그레이스케일 + 대비 강화
      for (let i = 0; i < data.length; i += 4) {
        const gray = 0.299 * data[i] + 0.587 * data[i+1] + 0.114 * data[i+2];
        // 대비 강화 (임계값 적용)
        const val = gray > 128 ? Math.min(255, gray * 1.3) : Math.max(0, gray * 0.7);
        data[i] = data[i+1] = data[i+2] = val;
      }
      _enhanced = true;
      document.getElementById('scan-enhance').textContent = '✨ 원본으로';
    } else {
      // 원본으로 복원
      const srcCanvas = document.getElementById('scanner-canvas');
      ctx.drawImage(srcCanvas, 0, 0);
      _enhanced = false;
      document.getElementById('scan-enhance').textContent = '✨ 화질 보정';
      return;
    }

    ctx.putImageData(imgData, 0, 0);
  }

  // ── 회전 ────────────────────────────────────────────────────────
  let _rotation = 0;
  function rotate() {
    _rotation = (_rotation + 90) % 360;
    const src     = document.getElementById('scanner-canvas');
    const preview = document.getElementById('scanner-preview-canvas');
    const ctx     = preview.getContext('2d');

    if (_rotation % 180 === 0) {
      preview.width  = src.width;
      preview.height = src.height;
    } else {
      preview.width  = src.height;
      preview.height = src.width;
    }

    ctx.save();
    ctx.translate(preview.width / 2, preview.height / 2);
    ctx.rotate((_rotation * Math.PI) / 180);
    ctx.drawImage(src, -src.width / 2, -src.height / 2);
    ctx.restore();

    // blob 업데이트
    preview.toBlob(blob => { _capturedBlob = blob; }, 'image/jpeg', 0.92);
  }

  function retake() {
    document.getElementById('scanner-preview-screen').classList.add('hidden');
    _capturedBlob = null;
    _rotation     = 0;
    _enhanced     = false;
  }

  // ── 저장 ────────────────────────────────────────────────────────
  async function save() {
    if (!_capturedBlob) return;

    const format   = document.getElementById('scan-format').value;
    const folderId = Scanner._targetFolder;
    const ts       = new Date().toISOString().slice(0,19).replace(/[:T]/g, '').replace(/-/g, '');
    const fname    = `스캔_${ts}.${format === 'pdf' ? 'jpg' : 'jpg'}`; // PDF 변환은 서버 측 미지원시 JPG로

    const fd = new FormData();
    fd.append('file', _capturedBlob, fname);
    fd.append('file_type', '인적사항');
    if (folderId) fd.append('folder_id', folderId);

    const btn = document.getElementById('scanner-save-btn');
    btn.textContent = '저장 중...';
    btn.disabled    = true;

    try {
      await API.files.upload(fd, pct => {
        btn.textContent = `저장 중 ${pct}%`;
      });
      Utils.toast('문서가 저장되었습니다.', 'success');
      close();

      // 폴더 새로고침
      if (folderId) FileManager.openFolder(folderId);
      window.dispatchEvent(new Event('stats:refresh'));
    } catch (e) {
      Utils.toast(e.message, 'error');
    } finally {
      btn.textContent = '저장';
      btn.disabled    = false;
    }
  }

  return { init, open, close };
})();
