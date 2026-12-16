(function () {
  var cfg = window.MG_SCAN, btn = document.getElementById('scan-btn'), box = document.getElementById('scan-box'),
      video = document.getElementById('scan-video'), msg = document.getElementById('scan-msg'),
      err = document.getElementById('scan-err'), stop = document.getElementById('scan-stop');
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return;   // no camera API / insecure context
  btn.hidden = false;

  var stream = null, running = false, detector = null, canvas = document.createElement('canvas'),
      ctx = canvas.getContext('2d', { willReadFrequently: true });

  // Only ever accept an invite link on this site. The scanned text is parsed, checked, and then the
  // destination is rebuilt from our own origin + the validated path; nothing from the QR is trusted as-is.
  function inviteTarget(text) {
    var u;
    try { u = new URL(String(text).trim()); } catch (e) { return null; }
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return null;
    if (u.username || u.password) return null;
    var origins = [location.origin].concat(cfg.origins || []);
    if (origins.indexOf(u.origin) < 0) return null;
    var base = cfg.base.replace(/\/+$/, '');
    var re = new RegExp('^' + base.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '/i/[\\w-]+$');
    if (!re.test(u.pathname)) return null;
    return location.origin + u.pathname;
  }

  function fail(t) { err.textContent = t; err.hidden = false; }
  function end() {
    running = false;
    if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
    stream = null; video.srcObject = null; box.hidden = true; btn.hidden = false;
  }

  function found(text) {
    var target = inviteTarget(text);
    if (!target) { msg.textContent = 'That QR code is not an invite for this server. Keep scanning or cancel.'; return false; }
    end();
    location.assign(target);
    return true;
  }

  function loadLib(cb) {
    if (window.jsQR) return cb();
    var s = document.createElement('script');
    s.src = cfg.lib; s.onload = cb; s.onerror = function () { end(); fail('Could not load the QR scanner.'); };
    document.head.appendChild(s);
  }

  function tick() {
    if (!running) return;
    if (video.readyState >= 2 && video.videoWidth) {
      var w = video.videoWidth, h = video.videoHeight;
      if (detector) {
        detector.detect(video).then(function (codes) {
          for (var i = 0; i < codes.length; i++) if (found(codes[i].rawValue)) return;
          setTimeout(tick, 150);
        }, function () { setTimeout(tick, 300); });
        return;
      }
      var scale = Math.min(1, 640 / w);
      canvas.width = Math.round(w * scale); canvas.height = Math.round(h * scale);
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
      var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
      var r = window.jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' });
      if (r && found(r.data)) return;
    }
    setTimeout(tick, 150);
  }

  function begin() {
    loadLib(function () {
      running = true; tick();
    });
  }

  btn.addEventListener('click', function () {
    err.hidden = true;
    msg.textContent = 'Point your camera at the invite QR code.';
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }).then(function (s) {
      stream = s; video.srcObject = s; box.hidden = false; btn.hidden = true;
      return video.play();
    }).then(function () {
      if (window.BarcodeDetector) {
        try { detector = new BarcodeDetector({ formats: ['qr_code'] }); } catch (e) { detector = null; }
      }
      if (detector) { running = true; tick(); } else begin();
    }).catch(function () {
      end(); fail('Camera unavailable. Allow camera access (the page must be served over HTTPS), or open the invite link directly.');
    });
  });
  stop.addEventListener('click', end);
})();
