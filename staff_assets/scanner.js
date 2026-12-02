(() => {
  'use strict';
  const form = document.querySelector('[data-ticket-lookup]');
  if (!form) return;
  const video = document.querySelector('#qr-preview');
  const start = document.querySelector('#qr-start');
  const stop = document.querySelector('#qr-stop');
  const status = document.querySelector('#qr-message');
  const canvas = document.createElement('canvas');
  const context = canvas.getContext('2d', {willReadFrequently: true});
  let stream = null;
  let timer = null;
  let generation = 0;

  function stopCamera() {
    generation++;
    clearTimeout(timer);
    if (stream) stream.getTracks().forEach(track => track.stop());
    stream = null;
    video.srcObject = null;
    video.hidden = true;
    stop.hidden = true;
    start.disabled = false;
  }

  function scan() {
    if (!stream) return;
    if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA && video.videoWidth) {
      const scale = Math.min(1, 900 / Math.max(video.videoWidth, video.videoHeight));
      canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
      canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
      context.drawImage(video, 0, 0, canvas.width, canvas.height);
      const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
      const code = jsQR(pixels.data, pixels.width, pixels.height);
      if (code) {
        // Only submit the value to our lookup form. Never navigate to a QR's URL.
        if (/^(?:RP1:)?[0-9a-f]{64}$/.test(code.data) ||
            /^(?:https?:\/\/[^\s/?#]+\/[^\s?#]*\/|(?:https?:\/\/[^\s/?#]+\/)|(?:[^\s?#]+\/))?staff_service\.php\?token=[0-9a-f]{64}$/.test(code.data)) {
          form.elements.code.value = code.data;
          stopCamera();
          form.requestSubmit();
          return;
        }
        status.textContent = 'Бұл RepairPro өтінімінің коды емес. Басқа QR-кодты көрсетіңіз.';
      }
    }
    timer = setTimeout(scan, 190);
  }

  start.addEventListener('click', async () => {
    if (!navigator.mediaDevices?.getUserMedia || !context || typeof jsQR !== 'function') {
      status.textContent = 'Камера қолжетімсіз. Бетті HTTPS немесе localhost арқылы ашыңыз немесе төменге кодты енгізіңіз.';
      return;
    }
    const current = ++generation;
    start.disabled = true;
    stop.hidden = false;
    try {
      const acquired = await navigator.mediaDevices.getUserMedia({audio: false, video: {facingMode: {ideal: 'environment'}}});
      if (current !== generation) {
        acquired.getTracks().forEach(track => track.stop());
        return;
      }
      stream = acquired;
      video.srcObject = acquired;
      video.hidden = false;
      await video.play();
      if (current !== generation) return;
      status.textContent = 'Өтінімнің QR-кодын камераға көрсетіңіз.';
      scan();
    } catch {
      if (current !== generation) return;
      stopCamera();
      status.textContent = 'Камераны аша алмадық. Камераға рұқсат беріңіз немесе кодты қолмен енгізіңіз.';
    }
  });
  stop.addEventListener('click', () => {
    stopCamera();
    status.textContent = 'Камера тоқтатылды.';
  });
  window.addEventListener('pagehide', stopCamera);
})();
