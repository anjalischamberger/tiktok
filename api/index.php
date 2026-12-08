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
    $d = getStream($u, $steps, $debug);
}

function getStream(string $u, array &$steps, bool $debug): array
{
    // === STEP 1: Room ID ===
    $roomId = null;
    $url1   = GAS . '?action=room&uniqueId=' . urlencode($u);
    $r1     = curlGet($url1);
    $steps[] = '1/room: ' . substr($r1 ?? '(null)', 0, 300);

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
    $steps[] = "room_id: $roomId";

    // === STEP 2: Stream info ===
    $url2 = GAS . '?action=stream&room_id=' . urlencode($roomId);
    $res  = curlGet($url2);
    $steps[] = '2/stream: ' . substr($res ?? '(null)', 0, 300);

    $data = json_decode($res, true);
    $room = is_array($data) ? ($data['data'] ?? null) : null;

    if (!is_array($room)) {
        return ['status' => 'error', 'error' => 'Gagal fetch stream', 'steps' => $steps];
    }

    if (($room['status'] ?? 0) !== 2) {
        return ['status' => 'offline', 'room_id' => $roomId, 'steps' => $steps];
    }

    // === STEP 3: Extract URLs ===
    $m3u8 = '';
    $flv  = '';
    $su   = $room['stream_url'] ?? null;

    if (is_string($su)) {
        $su = json_decode($su, true);
    }

    if (is_array($su)) {
        if ($debug) {
            $steps[] = 'stream_url keys: ' . implode(', ', array_keys($su));
        }

        if (!empty($su['hls_pull_url']) && is_string($su['hls_pull_url'])) {
            $m3u8 = $su['hls_pull_url'];
        }
        if ($m3u8 === '' && !empty($su['hls_pull_url_map']) && is_array($su['hls_pull_url_map'])) {
            $m3u8 = reset($su['hls_pull_url_map']);
        }

        if (!empty($su['flv_pull_url']) && is_array($su['flv_pull_url'])) {
            $flvMap = $su['flv_pull_url'];
            $priority = ['FULL_HD1', 'HD1', 'ORIGION', 'ORIGION4', 'SD1', 'SD2'];
            foreach ($priority as $q) {
                if (!empty($flvMap[$q]) && is_string($flvMap[$q])) {
                    $flv = $flvMap[$q];
                    break;
                }
            }
            if ($flv === '') {
                $first = reset($flvMap);
                if (is_string($first)) $flv = $first;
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

    if ($m3u8 === '' && $flv === '') {
        $steps[] = 'stream_url raw: ' . json_encode($su);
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
        'steps'      => $steps,
    ];
}

function curlGet(string $url): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) '
            . 'AppleWebKit/537.36 Chrome/158.0.0.0 Safari/537.36',
            'Accept: application/json, text/plain, */*',
        ],
    ]);

    $res  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($err !== '') {
        return json_encode(['_curl_error' => $err, '_http_code' => $code]);
    }

    return ($res !== false && $code >= 200 && $code < 400) ? $res : null;
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TikTok Live</title>
<script src="https://cdn.jsdelivr.net/npm/hls.js@latest"></script>
<script src="https://cdn.jsdelivr.net/npm/flv.js@latest/dist/flv.min.js"></script>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{background:#111;color:#fff;font-family:sans-serif;
display:flex;flex-direction:column;align-items:center;
min-height:100vh;padding:16px}
h1{font-size:18px;margin:12px 0}
.row{display:flex;gap:8px;width:100%;max-width:380px;margin-bottom:12px}
input{flex:1;padding:10px;border-radius:8px;border:1px solid #333;
background:#222;color:#fff;font-size:16px}
button{padding:10px 16px;border:none;border-radius:8px;
background:#fe2c55;color:#fff;font-size:16px;cursor:pointer}
video{width:100%;max-width:380px;border-radius:12px;background:#0}
#st{margin-top:10px;font-size:14px;color:#aaa;text-align:center}
.live{color:#fe2c55;font-weight:bold}
.off{color:#666}
.lk{margin-top:12px;font-size:12px;max-width:380px;width:100%;
word-break:break-all;color:#4fc3f7}
.dbg{margin-top:16px;font-size:11px;color:#888;
max-width:380px;width:100%;white-space:pre-wrap;
word-break:break-all;background:#1a1a1a;padding:10px;
border-radius:8px;max-height:300px;overflow-y:auto}
</style>
</head>
<body>
<h1>📺 TikTok Live</h1>
<form class="row" method="get" action="<?= htmlspecialchars($self, ENT_QUOTES, 'UTF-8') ?>">
<input name="u" placeholder="username" value="<?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?>">
<button>▶</button>
</form>
<?php if ($debug): ?><input type="hidden" name="debug" value="1"><?php endif; ?>
<video id="v" controls autoplay playsinline></video>
<div id="st"></div>
<div class="lk" id="lk"></div>
<div class="dbg" id="dbg"></div>

<script>
<?php if ($d !== null): ?>
var d = <?= json_encode($d, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
var st  = document.getElementById('st');
var lk  = document.getElementById('lk');
var dbg = document.getElementById('dbg');
if (d.steps) dbg.textContent = d.steps.join('\n\n');

if (d.status === 'live') {
  st.innerHTML = '<span class="live">● LIVE</span> '
    + (d.viewers || 0) + ' viewers<br>' + (d.title || '');
  var v = document.getElementById('v');

  if (d.m3u8_url && Hls.isSupported()) {
    var hls = new Hls();
    hls.loadSource(d.m3u8_url);
    hls.attachMedia(v);
    hls.on(Hls.Events.MANIFEST_PARSED, function() { v.play(); });
    hls.on(Hls.Events.ERROR, function(e, data) {
      if (data.fatal)
        st.innerHTML += '<br><span style="color:red">HLS: '
          + data.type + ' / ' + data.details + '</span>';
    });
  } else if (d.m3u8_url && v.canPlayType('application/vnd.apple.mpegurl')) {
    v.src = d.m3u8_url; v.play();
  } else if (d.flv_url && flvjs.isSupported()) {
    var player = flvjs.createPlayer({ type: 'flv', url: d.flv_url });
    player.attachMediaElement(v);
    player.load();
    player.play();
    player.on(flvjs.Events.ERROR, function(type, detail) {
      st.innerHTML += '<br><span style="color:red">FLV: '
        + type + ' / ' + detail + '</span>';
    });
  }

  lk.innerHTML =
    '<b>M3U8:</b> ' + (d.m3u8_url || '-') + '<br><br>'
    + '<b>FLV:</b> ' + (d.flv_url || '-');

} else if (d.status === 'offline') {
  st.innerHTML = '<span class="off">⚫ Offline</span>';
} else {
  st.textContent = '⚠️ ' + (d.error || 'Error');
}
<?php endif; ?>
</script>
</body>
</html>   
