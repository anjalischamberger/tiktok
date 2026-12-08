<?php
// ── CONFIG ──────────────────────────────────────────────────
const GAS = 'https://script.google.com/macros/s/AKfycbx4QeGCzc7AZv9q87vowL0EjMmC8LFi9RJcrjLBO-R-5ghLo2VBixTLaiGpwf6VsNTI/exec';
// ────────────────────────────────────────────────────────────

$self  = basename(__FILE__);
$debug = isset($_GET['debug']);
$d     = null;
$steps = [];
$u     = '';

if (isset($_GET['u'])) {
    $u = ltrim(trim($_GET['u']), '@');
    $u = preg_replace('/[^a-zA-Z0-9_.]/', '', $u);
    if ($u) {
        $d = getStream($u, $steps, $debug);
    }
}

function getStream(string $u, array &$steps, bool $debug): array
{
    // === STEP 1: Room ID ===
    $roomId = null;
    $r1     = curlGet(GAS . '?action=room&uniqueId=' . urlencode($u));

    if ($debug && $r1 !== null) $steps[] = '1/room: ' . substr($r1, 0, 300);

    if ($r1 !== null) {
        $j1 = json_decode($r1, true);
        if (is_array($j1)) {
            $roomId = $j1['room_id']
                   ?? $j1['data']['roomId']
                   ?? $j1['data']['room_id']
                   ?? $j1['data']['user']['roomId']
                   ?? $j1['data']['user']['room_id']
                   ?? $j1['liveRoom']['roomId']
                   ?? '';
        }
    }

    if (empty($roomId)) {
        return ['status' => 'error', 'error' => 'Room ID tidak ditemukan', 'steps' => $steps];
    }
    if ($debug) $steps[] = "room_id: $roomId";

    // === STEP 2: Stream info ===
    $res = curlGet(GAS . '?action=stream&room_id=' . urlencode($roomId));

    if ($debug && $res !== null) $steps[] = '2/stream: ' . substr($res, 0, 300);

    $data = json_decode($res, true);
    $room = is_array($data) ? ($data['data'] ?? null) : null;

    if (!is_array($room)) {
        return ['status' => 'error', 'error' => 'Gagal fetch stream', 'steps' => $steps];
    }

    if (($room['status'] ?? 0) !== 2) {
        return ['status' => 'offline', 'room_id' => $roomId, 'steps' => $steps];
    }

    // === STEP 3: Extract URLs ===
    $m3u8Map = [];
    $flvMap  = [];
    $m3u8 = '';
    $flv  = '';
    $su   = $room['stream_url'] ?? null;

    if (is_string($su)) $su = json_decode($su, true);

    if (is_array($su)) {
        if ($debug) $steps[] = 'stream_url keys: ' . implode(', ', array_keys($su));

        if (!empty($su['hls_pull_url']) && is_string($su['hls_pull_url'])) {
            $m3u8 = $su['hls_pull_url'];
            $m3u8Map['Default'] = $su['hls_pull_url'];
        }
        if (!empty($su['hls_pull_url_map']) && is_array($su['hls_pull_url_map'])) {
            foreach ($su['hls_pull_url_map'] as $q => $url) {
                if (is_string($url)) $m3u8Map[$q] = $url;
            }
            if ($m3u8 === '' && !empty($m3u8Map)) $m3u8 = reset($m3u8Map);
        }

        if (!empty($su['flv_pull_url']) && is_array($su['flv_pull_url'])) {
            foreach ($su['flv_pull_url'] as $q => $url) {
                if (is_string($url)) $flvMap[$q] = $url;
            }
            if (!empty($flvMap)) {
                foreach (['FULL_HD1','HD1','ORIGION','ORIGION4','SD1','SD2'] as $q) {
                    if (!empty($flvMap[$q])) { $flv = $flvMap[$q]; break; }
                }
                if ($flv === '') { $first = reset($flvMap); if (is_string($first)) $flv = $first; }
            }
        }

        if ($m3u8 === '' && $flv === '' && !empty($su['live_core_sdk_pull_url'])) {
            $core = $su['live_core_sdk_pull_url'];
            if (is_array($core)) {
                $first = reset($core);
                if (is_array($first) && isset($first['play_addr'])) {
                    $pa = $first['play_addr'];
                    if (is_array($pa)) {
                        $first2 = reset($pa);
                        if (is_array($first2)) $flv = $first2['uri'] ?? '';
                    }
                }
            }
        }
    }

    if ($debug) $steps[] = 'm3u8_map: ' . json_encode($m3u8Map) . ' | flv_map: ' . json_encode($flvMap);

    if ($m3u8 === '' && $flv === '') {
        if ($debug) $steps[] = 'stream_url raw: ' . json_encode($su);
        return ['status' => 'error', 'error' => 'Stream URL kosong', 'steps' => $steps];
    }

    return [
        'status'     => 'live',
        'username'   => $u,
        'title'      => $room['title'] ?? '',
        'viewers'    => $room['stats']['total_viewer'] ?? ($room['user_count'] ?? 0),
        'room_id'    => $roomId,
        'm3u8_url'   => $m3u8,
        'flv_url'    => $flv,
        'm3u8_map'   => $m3u8Map,
        'flv_map'    => $flvMap,
        'steps'      => $steps,
    ];
}

function curlGet(string $url): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        CURLOPT_TCP_NODELAY    => true,
        CURLOPT_NOSIGNAL       => true,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/158.0.0.0 Safari/537.36',
            'Accept: application/json, text/plain, */*',
        ],
    ]);

    $res  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($err !== '') return json_encode(['_curl_error' => $err, '_http_code' => $code]);
    return ($res !== false && $code >= 200 && $code < 400) ? $res : null;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta property="og:title" content="TikTok Live Viewer">
<meta property="og:description" content="Tonton TikTok Live tanpa aplikasi">
<title>TikTok Live</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>📺</text></svg>">
<link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons" crossorigin>
<style>
:root{
  --bg:#0f0f0f;--surface:#1f1f1f;--surface2:#272727;
  --text:#f1f1f1;--text2:#aaa;--accent:#ff004f;
  --radius:12px;
}
*{box-sizing:border-box;margin:0;padding:0}
body{background:var(--bg);color:var(--text);font-family:'Roboto',system-ui,sans-serif;min-height:100vh}

.header{display:flex;align-items:center;justify-content:space-between;
  padding:10px 20px;position:sticky;top:0;z-index:100;
  background:var(--bg);border-bottom:1px solid #272727}
.logo{display:flex;align-items:center;gap:8px;font-size:18px;font-weight:700;letter-spacing:-.5px}
.logo .material-icons{color:var(--accent);font-size:28px}
.logo span{color:var(--accent)}

.search-wrap{display:flex;max-width:560px;width:100%;margin:16px auto 0;padding:0 16px}
.search-box{flex:1;display:flex;background:var(--surface2);border:1px solid #333;
  border-radius:40px 0 0 40px;padding:0 4px 0 16px;align-items:center}
.search-box .material-icons{color:var(--text2);font-size:22px}
.search-box input{flex:1;background:none;border:none;outline:none;color:var(--text);
  font-size:16px;padding:12px 8px}
.search-box input::placeholder{color:#666}
.search-btn{width:64px;border:none;border-radius:0 40px 40px 0;
  background:var(--surface2);border:1px solid #333;border-left:none;
  cursor:pointer;display:flex;align-items:center;justify-content:center}
.search-btn .material-icons{color:var(--text2);font-size:24px}
.search-btn:hover .material-icons{color:var(--text)}

.history{display:flex;flex-wrap:wrap;gap:6px;max-width:560px;margin:10px auto 0;padding:0 16px}
.history .chip{background:var(--surface2);border:1px solid #333;color:var(--text2);
  font-size:12px;padding:4px 10px;border-radius:20px;cursor:pointer;transition:.2s}
.history .chip:hover{color:var(--text);border-color:var(--accent)}

.main{max-width:960px;margin:0 auto;padding:16px}
.video-wrap{position:relative;width:100%;aspect-ratio:16/9;
  background:#000;border-radius:var(--radius);overflow:hidden}
.video-wrap video{width:100%;height:100%;object-fit:contain}
.video-wrap .placeholder{position:absolute;inset:0;display:flex;
  flex-direction:column;align-items:center;justify-content:center;gap:12px;color:var(--text2)}
.video-wrap .placeholder .material-icons{font-size:64px;opacity:.4}
.video-wrap .placeholder p{font-size:14px}

.player-controls{position:absolute;bottom:12px;right:12px;display:flex;gap:8px;z-index:10}
.player-controls button{background:rgba(0,0,0,.7);border:none;color:#fff;
  width:36px;height:36px;border-radius:8px;cursor:pointer;display:flex;
  align-items:center;justify-content:center;transition:.2s}
.player-controls button:hover{background:var(--accent)}
.player-controls .material-icons{font-size:20px}

.quality-bar{display:flex;align-items:center;gap:8px;margin-top:10px;padding:8px 12px;
  background:var(--surface);border-radius:8px}
.quality-bar label{font-size:12px;color:var(--text2)}
.quality-bar select{background:var(--surface2);border:1px solid #333;color:var(--text);
  border-radius:6px;padding:4px 8px;font-size:13px;outline:none}
.quality-bar select:disabled{opacity:.5;cursor:default}

.info{padding:16px 0}
.info h2{font-size:18px;font-weight:500;margin-bottom:6px}
.meta{display:flex;align-items:center;gap:12px;color:var(--text2);font-size:14px;flex-wrap:wrap}
.live-dot{display:inline-flex;align-items:center;gap:4px;
  background:var(--accent);color:#fff;font-size:11px;font-weight:700;
  padding:2px 8px;border-radius:4px}
.live-dot::before{content:'';width:6px;height:6px;background:#fff;border-radius:50%}
.offline{color:var(--text2);font-size:14px}
.error-msg{color:#f44;font-size:14px;padding:8px 0}

.actions{display:flex;gap:8px;margin-top:10px;flex-wrap:wrap}
.actions button{background:var(--surface2);border:1px solid #333;color:var(--text2);
  padding:6px 14px;border-radius:8px;cursor:pointer;font-size:13px;
  display:flex;align-items:center;gap:4px;transition:.2s}
.actions button:hover{color:var(--text);border-color:var(--accent)}
.actions .material-icons{font-size:16px}

.dbg{margin-top:16px;font-size:11px;color:#888;white-space:pre-wrap;
  word-break:break-all;background:var(--surface);padding:12px;
  border-radius:8px;max-height:260px;overflow-y:auto;display:none}
.dbg.show{display:block}

.spinner{width:40px;height:40px;border:3px solid var(--surface2);
  border-top-color:var(--accent);border-radius:50%;animation:spin .8s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}

.toast{position:fixed;bottom:24px;left:50%;transform:translateX(-50%);
  background:var(--surface);color:var(--text);padding:10px 20px;border-radius:8px;
  font-size:13px;z-index:999;opacity:0;transition:opacity .3s;pointer-events:none}
.toast.show{opacity:1}

@media(max-width:600px){
  .header{padding:8px 12px}
  .search-wrap{padding:0 12px;margin-top:12px}
  .search-box input{font-size:14px;padding:10px 8px}
  .search-btn{width:52px}
  .main{padding:12px}
  .video-wrap{border-radius:8px}
  .info h2{font-size:16px}
  .player-controls button{width:32px;height:32px}
}
</style>
</head>
<body>

<header class="header">
  <div class="logo">
    <span class="material-icons">live_tv</span>
    TikTok<span>Live</span>
  </div>
</header>

<form class="search-wrap" method="get" action="<?= htmlspecialchars($self, ENT_QUOTES, 'UTF-8') ?>" id="searchForm">
  <div class="search-box">
    <span class="material-icons">search</span>
    <input name="u" id="searchInput" placeholder="Masukkan username… (tekan / untuk fokus)" value="<?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
  </div>
  <button type="submit" class="search-btn"><span class="material-icons">play_arrow</span></button>
  <?php if ($debug): ?><input type="hidden" name="debug" value="1"><?php endif; ?>
</form>

<div class="history" id="history"></div>

<main class="main">
  <div class="video-wrap" id="vw">
    <div class="placeholder" id="ph">
      <span class="material-icons">smart_display</span>
      <p>Masukkan username untuk menonton</p>
    </div>
    <video id="v" controls playsinline style="display:none"></video>
    <div class="player-controls" id="pctrl" style="display:none">
      <button id="btnFs" title="Fullscreen"><span class="material-icons">fullscreen</span></button>
      <button id="btnPiP" title="Picture-in-Picture"><span class="material-icons">picture_in_picture_alt</span></button>
    </div>
  </div>

  <div class="quality-bar" id="qbar" style="display:none">
    <label>Kualitas:</label>
    <select id="qsel"></select>
  </div>

  <div class="info" id="info"></div>
  <div class="actions" id="actions" style="display:none">
    <button id="btnCopyM3u8"><span class="material-icons">link</span> Copy M3U8</button>
    <button id="btnCopyFlv"><span class="material-icons">link</span> Copy FLV</button>
    <button id="btnShare"><span class="material-icons">share</span> Share</button>
  </div>
  <div class="dbg" id="dbg"></div>
</main>

<div class="toast" id="toast"></div>

<script>
<?php if ($d !== null): ?>
(function(){
  const d = <?= json_encode($d, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;
  const ph   = document.getElementById('ph');
  const v    = document.getElementById('v');
  const info = document.getElementById('info');
  const dbg  = document.getElementById('dbg');
  const pctrl= document.getElementById('pctrl');
  const qbar = document.getElementById('qbar');
  const qsel = document.getElementById('qsel');
  const actions = document.getElementById('actions');
  const toast  = document.getElementById('toast');

  let hls = null, flvPlayer = null;
  let pollTimer = null;
  let retryCount = 0;
  const MAX_RETRY = 3;

  function esc(s){const t=document.createElement('span');t.textContent=s;return t.innerHTML}
  function fmt(n){return n>=1e6?(n/1e6).toFixed(1)+'M':n>=1e3?(n/1e3).toFixed(1)+'K':n}
  function showToast(msg){
    toast.textContent = msg;
    toast.classList.add('show');
    setTimeout(()=>toast.classList.remove('show'), 2000);
  }

  // ── History ──
  function loadHistory(){
    const h = JSON.parse(localStorage.getItem('tt_live_history') || '[]');
    const el = document.getElementById('history');
    if (h.length) {
      el.innerHTML = h.map(u => `<span class="chip" data-u="${esc(u)}">@${esc(u)}</span>`).join('');
      el.querySelectorAll('.chip').forEach(c => {
        c.onclick = () => { document.getElementById('searchInput').value = c.dataset.u; document.getElementById('searchForm').submit(); };
      });
    }
  }
  function saveHistory(u){
    let h = JSON.parse(localStorage.getItem('tt_live_history') || '[]');
    h = h.filter(x => x !== u);
    h.unshift(u);
    h = h.slice(0, 10);
    localStorage.setItem('tt_live_history', JSON.stringify(h));
  }
  loadHistory();

  // ── Keyboard shortcut ──
  document.addEventListener('keydown', e => {
    if (e.key === '/' && document.activeElement.tagName !== 'INPUT') {
      e.preventDefault();
      document.getElementById('searchInput').focus();
    }
  });

  // ── Fullscreen ──
  document.getElementById('btnFs').onclick = () => {
    const vw = document.getElementById('vw');
    if (document.fullscreenElement) document.exitFullscreen();
    else vw.requestFullscreen();
  };

  // ── PiP ──
  document.getElementById('btnPiP').onclick = async () => {
    try {
      if (document.pictureInPictureElement) await document.exitPictureInPicture();
      else await v.requestPictureInPicture();
    } catch(e) { showToast('PiP tidak didukung'); }
  };

  // ── Copy / Share ──
  document.getElementById('btnCopyM3u8').onclick = () => {
    if (d.m3u8_url) { navigator.clipboard.writeText(d.m3u8_url); showToast('M3U8 URL disalin!'); }
  };
  document.getElementById('btnCopyFlv').onclick = () => {
    if (d.flv_url) { navigator.clipboard.writeText(d.flv_url); showToast('FLV URL disalin!'); }
  };
  document.getElementById('btnShare').onclick = () => {
    navigator.clipboard.writeText(location.href);
    showToast('Link disalin!');
  };

  // ── Debug ──
  if (d.steps?.length) { dbg.textContent = d.steps.join('\n\n'); dbg.classList.add('show'); }

  // ── Main Logic ──
  if (d.status === 'live') {
    ph.style.display = 'none';
    v.style.display = 'block';
    pctrl.style.display = 'flex';
    actions.style.display = 'flex';
    saveHistory(d.username);

    info.innerHTML = `
      <h2>${esc(d.title || d.username)}</h2>
      <div class="meta">
        <span class="live-dot">LIVE</span>
        <span><span class="material-icons" style="font-size:16px;vertical-align:middle">visibility</span> <span id="viewerCount">${fmt(d.viewers)}</span></span>
      </div>`;

    // Quality selector
    const allUrls = [];
    if (d.m3u8_map) Object.entries(d.m3u8_map).forEach(([q,u]) => allUrls.push({label:q, url:u, type:'hls'}));
    if (d.flv_map)  Object.entries(d.flv_map).forEach(([q,u]) => allUrls.push({label:q, url:u, type:'flv'}));

    if (allUrls.length >= 1) {
      qbar.style.display = 'flex';
      qsel.innerHTML = allUrls.map((x,i) => `<option value="${i}" ${i===0?'selected':''}>${esc(x.label)}</option>`).join('');
      if (allUrls.length === 1) qsel.disabled = true;
      qsel.onchange = () => {
        const item = allUrls[+qsel.value];
        stopPlayer();
        initPlayer(item.url, item.type);
      };
    }

    initPlayer(d.m3u8_url || d.flv_url, d.m3u8_url ? 'hls' : 'flv');

    // Poll viewer count every 30s
    pollTimer = setInterval(async () => {
      try {
        const r = await fetch('<?= GAS ?>?action=stream&room_id=<?= urlencode($d['room_id']) ?>');
        const j = await r.json();
        const viewers = j.data?.stats?.total_viewer ?? j.data?.user_count;
        if (viewers !== undefined) {
          const el = document.getElementById('viewerCount');
          if (el) el.textContent = fmt(viewers);
        }
      } catch(e){}
    }, 30000);

  } else if (d.status === 'offline') {
    ph.querySelector('p').textContent = 'Stream offline';
    ph.querySelector('.material-icons').textContent = 'pause_circle';
    info.innerHTML = '<span class="offline">⚫ Offline — cek otomatis setiap 15 detik…</span>';

    let offlinePolls = 0;
    pollTimer = setInterval(async () => {
      offlinePolls++;
      if (offlinePolls > 20) { clearInterval(pollTimer); return; }
      try {
        const r = await fetch('<?= GAS ?>?action=stream&room_id=<?= urlencode($d['room_id']) ?>');
        const j = await r.json();
        if (j.data?.status === 2) {
          clearInterval(pollTimer);
          location.reload();
        }
      } catch(e){}
    }, 15000);

  } else {
    ph.querySelector('p').textContent = d.error || 'Error';
    ph.querySelector('.material-icons').textContent = 'error_outline';
    info.innerHTML = `<span class="error-msg">⚠️ ${esc(d.error || 'Error')}</span>`;
  }

  // ── Player ──
  function stopPlayer(){
    if (hls) { hls.destroy(); hls = null; }
    if (flvPlayer) { flvPlayer.pause(); flvPlayer.unload(); flvPlayer.detachMediaElement(); flvPlayer.destroy(); flvPlayer = null; }
    v.src = '';
    v.load();
  }

  function initPlayer(url, type){
    stopPlayer();
    retryCount = 0;
    if (type === 'hls') {
      loadScript('https://cdn.jsdelivr.net/npm/hls.js@1.5.13/dist/hls.min.js', () => {
        if (Hls.isSupported()) {
          hls = new Hls({ maxBufferLength: 10 });
          hls.loadSource(url);
          hls.attachMedia(v);
          hls.on(Hls.Events.MANIFEST_PARSED, () => v.play().catch(()=>{}));
          hls.on(Hls.Events.ERROR, (_, data) => {
            if (data.fatal) {
              info.innerHTML += `<br><span style="color:#f44;font-size:13px">HLS: ${data.type}/${data.details}</span>`;
              autoRetry();
            }
          });
        } else if (v.canPlayType('application/vnd.apple.mpegurl')) {
          v.src = url; v.play().catch(()=>{});
        }
      });
    } else {
      loadScript('https://cdn.jsdelivr.net/npm/flv.js@1.6.2/dist/flv.min.js', () => {
        if (flvjs.isSupported()) {
          flvPlayer = flvjs.createPlayer({ type:'flv', url, hasAudio:true });
          flvPlayer.attachMediaElement(v);
          flvPlayer.load();
          flvPlayer.play().catch(()=>{});
          flvPlayer.on(flvjs.Events.ERROR, (t,dt) => {
            info.innerHTML += `<br><span style="color:#f44;font-size:13px">FLV: ${t}/${dt}</span>`;
            autoRetry();
          });
        }
      });
    }
  }

  function autoRetry(){
    if (retryCount >= MAX_RETRY) {
      info.innerHTML += `<br><span style="color:#f44;font-size:13px">Gagal reconnect setelah ${MAX_RETRY}x. Silakan refresh halaman.</span>`;
      return;
    }
    retryCount++;
    const delay = retryCount * 2000;
    showToast(`Reconnect dalam ${delay/1000}s…`);
    setTimeout(() => {
      const type = d.m3u8_url ? 'hls' : 'flv';
      const url  = d.m3u8_url || d.flv_url;
      initPlayer(url, type);
    }, delay);
  }

  function loadScript(src, cb){
    const s = document.createElement('script');
    s.src = src; s.onload = cb;
    document.head.appendChild(s);
  }

  window.addEventListener('beforeunload', () => {
    stopPlayer();
    if (pollTimer) clearInterval(pollTimer);
  });
})();
<?php endif; ?>
</script>
</body>
</html>   lay = 'none';
    v.style.display = 'block';
    info.innerHTML = `
      <h2>${esc(d.title || d.username)}</h2>
      <div class="meta">
        <span class="live-dot">LIVE</span>
        <span><span class="material-icons" style="font-size:16px;vertical-align:middle">visibility</span> ${fmt(d.viewers)}</span>
      </div>`;
    loadPlayer(d);
  } else if (d.status === 'offline') {
    ph.querySelector('p').textContent = 'Stream offline';
    ph.querySelector('.material-icons').textContent = 'pause_circle';
    info.innerHTML = '<span class="offline">⚫ Offline</span>';
  } else {
    ph.querySelector('p').textContent = d.error || 'Error';
    ph.querySelector('.material-icons').textContent = 'error_outline';
    info.innerHTML = `<span class="error-msg">⚠️ ${esc(d.error || 'Error')}</span>`;
  }

  function esc(s){const t=document.createElement('span');t.textContent=s;return t.innerHTML}
  function fmt(n){return n>=1e6?(n/1e6).toFixed(1)+'M':n>=1e3?(n/1e3).toFixed(1)+'K':n}

  function loadPlayer(d){
    if (d.m3u8_url) {
      loadScript('https://cdn.jsdelivr.net/npm/hls.js@1.5.13/dist/hls.min.js', () => {
        if (Hls.isSupported()) {
          const hls = new Hls({ maxBufferLength: 10 });
          hls.loadSource(d.m3u8_url);
          hls.attachMedia(v);
          hls.on(Hls.Events.MANIFEST_PARSED, () => v.play().catch(()=>{}));
          hls.on(Hls.Events.ERROR, (_, data) => {
            if (data.fatal) info.innerHTML += `<br><span style="color:#f44;font-size:13px">HLS: ${data.type}/${data.details}</span>`;
          });
        } else if (v.canPlayType('application/vnd.apple.mpegurl')) {
          v.src = d.m3u8_url; v.play().catch(()=>{});
        }
      });
    } else if (d.flv_url) {
      loadScript('https://cdn.jsdelivr.net/npm/flv.js@1.6.2/dist/flv.min.js', () => {
        if (flvjs.isSupported()) {
          const p = flvjs.createPlayer({ type:'flv', url:d.flv_url, hasAudio:false });
          p.attachMediaElement(v); p.load(); p.play().catch(()=>{});
          p.on(flvjs.Events.ERROR, (t,dt) => {
            info.innerHTML += `<br><span style="color:#f44;font-size:13px">FLV: ${t}/${dt}</span>`;
          });
        }
      });
    }
  }

  function loadScript(src, cb){
    const s = document.createElement('script');
    s.src = src; s.onload = cb;
    document.head.appendChild(s);
  }
})();
<?php endif; ?>
</script>
</body>
</html>   
