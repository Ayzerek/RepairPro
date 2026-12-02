(() => {
  'use strict';
  const form = document.querySelector('[data-ticket-lookup]');
  if (!form) return;
  const video = document.querySelector('#qr-preview');
  const start = document.querySelector('#qr-start');
  const stop = document.querySelector('#qr-stop');
  const status = document.querySelector('#qr-message');
  const file = document.querySelector('#qr-file');
  const imageButton = document.querySelector('#qr-image');
  const cameraField = document.querySelector('#qr-camera-field');
  const camera = document.querySelector('#qr-camera');
  const canvas = document.createElement('canvas');
  const context = canvas.getContext('2d', {willReadFrequently: true});
  if (!context || typeof jsQR !== 'function') {
    status.textContent = 'QR оқу қолжетімсіз. Талондағы толық кодты төменге енгізіңіз.';
    return;
  }
  start.hidden = imageButton.hidden = false;
  let stream = null;
  let timer;
  let frameCallback;
  let generation = 0;

  function stopCamera() {
    generation++;
    clearTimeout(timer);
    if (frameCallback != null) video.cancelVideoFrameCallback(frameCallback);
    frameCallback = null;
    if (stream) stream.getTracks().forEach(track => track.stop());
    stream = null;
    video.srcObject = null;
    video.hidden = stop.hidden = true;
    start.disabled = false;
    return generation;
  }

  function show(message) {
    if (status.textContent !== message) status.textContent = message;
  }

  function readPixels(source, width, height, maxSide) {
    const scale = Math.min(1, maxSide / Math.max(width, height));
    const w = Math.max(1, Math.round(width * scale));
    const h = Math.max(1, Math.round(height * scale));
    if (canvas.width !== w || canvas.height !== h) {
      canvas.width = w;
      canvas.height = h;
    }
    context.drawImage(source, 0, 0, w, h);
    return context.getImageData(0, 0, w, h);
  }

  function isDark({data, width, height}) {
    let lit = 0, count = 0;
    const step = Math.max(1, Math.floor(Math.min(width, height) / 36));
    for (let y = 0; y < height; y += step) {
      for (let x = 0; x < width; x += step) {
        const i = (y * width + x) * 4;
        if (data[i] + data[i + 1] + data[i + 2] > 54) lit++;
        count++;
      }
    }
    return lit < count * 0.015;
  }

  function openTicket(code) {
    if (!code) return false;
    // Only submit to our existing staff lookup. Never open an address from an image.
    if (!/^(?:RP1:)?[0-9a-f]{64}$/.test(code.data) &&
        !/^(?:https?:\/\/[^\s/?#]+\/[^\s?#]*\/|(?:https?:\/\/[^\s/?#]+\/)|(?:[^\s?#]+\/))?staff_service\.php\?token=[0-9a-f]{64}$/.test(code.data)) return false;
    stopCamera();
    form.elements.code.value = code.data;
    form.requestSubmit();
    return true;
  }

  async function listCameras(track, current) {
    if (!navigator.mediaDevices.enumerateDevices) return;
    try {
      const cameras = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput' && d.deviceId);
      if (current !== generation) return;
      const selected = track.getSettings?.().deviceId || camera.value;
      camera.replaceChildren(...cameras.map((d, i) => new Option(d.label || ('Камера ' + (i + 1)), d.deviceId)));
      if (cameras.some(d => d.deviceId === selected)) camera.value = selected;
      cameraField.hidden = cameras.length < 2;
    } catch { /* Devices may be usable even if the browser hides the list. */ }
  }

  function monitor(current) {
    let lastFrame = performance.now(), darkSince = null, lastSeen = -1;
    let frames = 0;
    if (typeof video.requestVideoFrameCallback === 'function') {
      const countFrame = () => {
        if (current !== generation) return;
        frames++;
        frameCallback = video.requestVideoFrameCallback(countFrame);
      };
      frameCallback = video.requestVideoFrameCallback(countFrame);
    }
    const check = () => {
      if (current !== generation) return;
      const now = performance.now();
      const marker = frameCallback != null ? frames : (video.getVideoPlaybackQuality?.().totalVideoFrames || video.currentTime);
      if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA && video.videoWidth && video.videoHeight && marker !== lastSeen) {
        lastSeen = marker;
        lastFrame = now;
        try {
          const pixels = readPixels(video, video.videoWidth, video.videoHeight, 900);
          if (isDark(pixels)) {
            darkSince ??= now;
            if (now - darkSince >= 1400) {
              video.hidden = true;
              show('Камерадағы бейне қараңғы. Камера жапқышын ашып, жарықты тексеріңіз. Басқа камераны таңдауға немесе QR суретін ашуға болады.');
            }
          } else {
            darkSince = null;
            video.hidden = false;
            const code = jsQR(pixels.data, pixels.width, pixels.height);
            if (openTicket(code)) return;
            show(code ? 'Бұл RepairPro талонының коды емес. Клиенттің QR-кодын көрсетіңіз.' : 'Өтінімнің QR-кодын камераға көрсетіңіз.');
          }
        } catch {
          stopCamera();
          show('Камера кадрын оқу мүмкін болмады. Камераны қайта ашыңыз немесе QR суретін таңдаңыз.');
          return;
        }
      } else if (now - lastFrame >= 8000) {
        stopCamera();
        show('Камерадан бейне келмеді. Басқа камераны таңдаңыз немесе «QR суретін ашу» батырмасын басыңыз.');
        return;
      }
      timer = setTimeout(check, 180);
    };
    check();
  }

  async function startCamera() {
    const current = stopCamera();
    if (!navigator.mediaDevices?.getUserMedia) {
      show('Камера үшін бетті HTTPS немесе localhost арқылы ашыңыз. QR суретін таңдау және кодты қолмен енгізу де қолжетімді.');
      return;
    }
    start.disabled = true;
    stop.hidden = false;
    show('Браузер сұраса, камераға рұқсат беріңіз.');
    try {
      const choice = !cameraField.hidden && camera.value;
      const acquired = await navigator.mediaDevices.getUserMedia({audio: false, video: choice ? {deviceId: {exact: choice}} : {facingMode: {ideal: 'environment'}}});
      if (current !== generation) {
        acquired.getTracks().forEach(track => track.stop());
        return;
      }
      stream = acquired;
      const track = stream.getVideoTracks()[0];
      if (!track) throw new Error('No camera track');
      listCameras(track, current);
      track.addEventListener('ended', () => {
        if (current !== generation) return;
        stopCamera();
        show('Камера ажыратылды. Камераны қайта ашыңыз немесе QR суретін таңдаңыз.');
      });
      video.srcObject = stream;
      show('Камерадан алғашқы кадр күтілуде…');
      monitor(current);
      await video.play();
    } catch (error) {
      if (current !== generation) return;
      stopCamera();
      const reasons = {
        NotAllowedError: 'Браузер камераға рұқсат бермеді. Сайт баптауларынан камераға рұқсат беріңіз.',
        NotFoundError: 'Қолжетімді камера табылмады.',
        OverconstrainedError: 'Таңдалған камера табылмады.',
        NotReadableError: 'Камерадан бейне алу мүмкін болмады. Оны қолданып тұрған басқа бағдарламаны жабыңыз.'
      };
      if (error.name === 'OverconstrainedError' || error.name === 'NotFoundError') {
        camera.replaceChildren();
        cameraField.hidden = true;
      }
      show((reasons[error.name] || 'Камераны ашу мүмкін болмады.') + ' QR суретін ашуға немесе кодты қолмен енгізуге болады.');
    }
  }

  start.addEventListener('click', startCamera);
  camera.addEventListener('change', () => { if (start.disabled) startCamera(); });
  stop.addEventListener('click', () => { stopCamera(); show('Камера тоқтатылды.'); });
  imageButton.addEventListener('click', () => file.click());
  file.addEventListener('change', async () => {
    const selected = file.files[0];
    file.value = '';
    if (!selected) return;
    const current = stopCamera();
    if (!['image/png','image/jpeg','image/webp'].includes(selected.type)) {
      show('QR-кодтың PNG, JPEG немесе WebP суретін таңдаңыз.');
      return;
    }
    const url = URL.createObjectURL(selected);
    show('Суреттегі QR-код оқылуда…');
    try {
      const img = new Image();
      img.src = url;
      await img.decode();
      if (current !== generation) return;
      const pixels = readPixels(img, img.naturalWidth, img.naturalHeight, 1800);
      const code = jsQR(pixels.data, pixels.width, pixels.height);
      if (!openTicket(code)) show(code ? 'Бұл RepairPro талонының коды емес. Клиент талонының суретін таңдаңыз.' : 'Суреттен QR-код табылмады. QR-коды анық көрінетін скриншотты таңдаңыз.');
    } catch {
      if (current === generation) show('Суретті оқу мүмкін болмады. PNG, JPEG немесе WebP файлын таңдаңыз.');
    } finally {
      URL.revokeObjectURL(url);
    }
  });
  window.addEventListener('pagehide', stopCamera);
})();
