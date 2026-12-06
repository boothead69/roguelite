<?php
// Ranking do Ashen Horde. Dados FORA da pasta publica. Limitador e fichas de partida usam o SQLite de _ashen.php.
require __DIR__ . '/_ashen.php';
$dataDir = ASH_DIR;
$KEEP = 200;

function out($code, $arr) { ash_out($code, $arr); }
// ordem: vitorias primeiro e, entre elas, o MENOR tempo; sem vitoria: onda, depois abates, depois menor tempo
function rk($r) { return $r["win"] ? [1, -$r["time"], 0, 0] : [0, $r['wave'], $r['kills'], -$r['time']]; }
function sortRank(&$d) { usort($d, function ($a, $b) { return rk($b) <=> rk($a); }); }
function better($n, $o) { return rk($n) > rk($o); }
function pub($r) { return ['gtag' => $r['gtag'] ?? '', 'gp' => (int)($r['gp'] ?? 0), 'gi' => !empty($r['gi']) ? (int)($r['gid'] ?? 0) : 0, 'gl' => (int)($r['gl'] ?? 1), 'name' => $r['name'], 'wave' => (int)$r['wave'], 'kills' => (int)$r['kills'], 'time' => (int)$r['time'], 'lvl' => (int)$r['lvl'], 'hero' => $r['hero'], 'win' => (bool)$r['win']]; }

$hidFile = $dataDir . '/ashen-hidden.json';
function hiddenList() { global $hidFile; $h = is_file($hidFile) ? (json_decode((string)file_get_contents($hidFile), true) ?: []) : []; return is_array($h) ? $h : []; }
function visible($d) { $h = array_flip(hiddenList()); return array_values(array_filter($d, function ($r) use ($h) { return !isset($h[mb_strtolower($r['name'])]); })); }
$realm = (int)($_GET['realm'] ?? 0); $sm = !empty($_GET['sm']); $dg = (int)($_GET['dg'] ?? 0); $en = !empty($_GET['en']);   // en = ranking Endless; sm = ranking de quem usou Summon Boss
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') {
    $in = ash_body(20000) ?: [];
    // ficha de partida: o cliente pede uma ao comecar a run; o servidor mede o tempo real decorrido
    if (!empty($in['start'])) {
        if (!ash_rl('s:' . ash_ip(), 30, 600)) out(429, ['error' => 'Too many runs started. Wait a moment.']);
        $rid = bin2hex(random_bytes(16));
        ash_db()->prepare('INSERT INTO runs(rid,ts,used) VALUES(?,?,0)')->execute([$rid, time()]);
        out(200, ['ok' => true, 'rid' => $rid]);
    }
    // admin (opcional): crie ashen-admin.key FORA da public_html. POST {"admin":"hide"|"unhide"|"list","name":"...","key":"..."}
    if (isset($in['admin'])) {
        if (!ash_rl('adm:' . ash_ip(), 10, 600)) out(429, ['error' => 'Too many attempts. Wait a few minutes.']);
        $kf = $dataDir . '/ashen-admin.key'; $key = is_file($kf) ? trim((string)file_get_contents($kf)) : '';
        if ($key === '' || !hash_equals($key, ash_s($in['key'] ?? ''))) out(403, ['error' => 'Forbidden']);
        $nm = mb_strtolower(trim(ash_s($in['name'] ?? ''))); $h = hiddenList();
        if ($in['admin'] === 'hide' && $nm !== '' && mb_strlen($nm) <= 40 && !in_array($nm, $h, true) && count($h) < 500) $h[] = $nm;
        elseif ($in['admin'] === 'unhide') $h = array_values(array_diff($h, [$nm]));
        elseif ($in['admin'] !== 'list' && $in['admin'] !== 'hide') out(400, ['error' => 'Bad command']);
        file_put_contents($hidFile, json_encode(array_values($h)), LOCK_EX); out(200, ['hidden' => $h]);
    }
    $realm = (int)($in['realm'] ?? -1); $sm = !empty($in['sm']); $dg = (int)($in['dg'] ?? 0); $en = !empty($in['en']);
}
if ($realm < 0 || $realm > 9) out(400, ['error' => 'Invalid realm']);
if ($dg < 0 || $dg > 5 || ($realm < 5 && $dg > 0)) out(400, ['error' => 'Invalid danger']);   // dg 1-5 so vale nos reinos Danger (5-9)
$file = $dataDir . '/ashen-ranking-' . $realm . ($dg > 0 ? '-d' . $dg : '') . ($sm ? '-s' : '') . ($en ? '-e' : '') . '.json';

if ($method === 'GET') {
    $d = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $d = visible($d); sortRank($d);
    $n = max(1, min(50, (int)($_GET['top'] ?? 10)));
    out(200, ['top' => array_map('pub', array_slice($d, 0, $n))]);
}
if ($method !== 'POST') out(405, ['error' => 'Method not allowed']);

$name  = trim(preg_replace('/[^\p{L}\p{N} _.\-#]/u', '', ash_s($in['name'] ?? '')));
$name  = mb_substr(preg_replace('/\s+/u', ' ', $name), 0, 18);
$wave  = (int)($in['wave'] ?? 0);
$kills = (int)($in['kills'] ?? 0);
$time  = (int)($in['time'] ?? 0);
$lvl   = (int)($in['lvl'] ?? 1);
$win   = !empty($in['win']);
$hero  = mb_substr(preg_replace('/[^\p{L} ]/u', '', ash_s($in['hero'] ?? '')), 0, 14);
// checagens de plausibilidade (uma onda a cada 30 s; abates e tempo dentro do possivel)
if (mb_strlen($name) < 2 || $wave < 1 || $wave > ($en ? 200 : 60) || ($en && $wave < 26) || $time < 5 || $time > 7200 || $kills < 0 || $kills > $time * 40 || $lvl < 1 || $lvl > 300
    || (!$sm && $wave > floor($time / 30) + 2) || (!$sm && $win && $time < 700) || ($win && $wave < 25) || !empty($in['tuned'])) out(400, ['error' => 'Invalid score']);   // vitoria exige onda 25 (>= 720 s) sem Summon

// ficha de partida: o tempo declarado nao pode passar do tempo real que o servidor viu desde o inicio da run
$rid = ash_s($in['rid'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $rid)) out(400, ['error' => 'Run could not be verified. Reload the game and play a new run.']);
$db = ash_db();
if (!ash_rl('p:' . ash_ip(), 1, 10)) out(429, ['error' => 'Wait a few seconds and try again']);
$st = $db->prepare('SELECT ts, used FROM runs WHERE rid=?'); $st->execute([$rid]); $run = $st->fetch(PDO::FETCH_ASSOC);
if (!$run || (int)$run['used'] >= 3) out(400, ['error' => 'Run could not be verified. Reload the game and play a new run.']);   // ate 3 usos: vitoria + Endless + reenvio
if ($time > (time() - (int)$run['ts']) + 20) out(400, ['error' => 'Invalid score']);
$up = $db->prepare('UPDATE runs SET used=used+1 WHERE rid=? AND used<3'); $up->execute([$rid]);
if ($up->rowCount() !== 1) out(400, ['error' => 'Run could not be verified. Reload the game and play a new run.']);

$row = ['name' => $name, 'wave' => $wave, 'kills' => $kills, 'time' => $time, 'lvl' => $lvl, 'hero' => $hero, 'win' => $win, 'at' => date('c')];
// guilda (opcional): com a conta logada, a run vira pontos semanais da guilda e o ranking mostra a tag
try {
    ash_guild_schema($db); $gk = ash_token_user($db, $in['token'] ?? null);
    if ($gk !== null) {
        $gq = $db->prepare('SELECT g.id, g.tag, g.preset, g.logo_st FROM gmembers m JOIN guilds g ON g.id=m.gid WHERE m.k=?'); $gq->execute([$gk]); $gg = $gq->fetch(PDO::FETCH_ASSOC);
        if ($gg) {
            [$glv] = ash_guild_level($db, (int)$gg['id']);
            $row += ['gtag' => $gg['tag'], 'gid' => (int)$gg['id'], 'gp' => (int)$gg['preset'], 'gi' => $gg['logo_st'] === 'ok', 'gl' => $glv];
            $db->prepare('INSERT INTO gactive(k,at) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET at=excluded.at')->execute([$gk, time()]);
            if (!$sm) {
                $pts = ash_run_points($wave, $kills, $win, $realm, $dg);
                $db->prepare('INSERT INTO gscore(wk,k,gid,pts) VALUES(?,?,?,?) ON CONFLICT(wk,k) DO UPDATE SET pts=MAX(pts, excluded.pts), gid=excluded.gid')->execute([ash_week(), $gk, (int)$gg['id'], $pts]);
                if (random_int(1, 100) === 1) $db->prepare('DELETE FROM gscore WHERE wk<?')->execute([ash_week(time() - 8 * 604800)]);
            }
        }
    }
} catch (Throwable $e) { /* guilda nunca bloqueia o envio do ranking */ }
$fp = fopen($file, 'c+');
if (!$fp) out(500, ['error' => 'Could not save']);
flock($fp, LOCK_EX);
$d = json_decode((string)stream_get_contents($fp), true) ?: [];
$key = mb_strtolower($name); $found = false;
foreach ($d as &$r) { if (mb_strtolower($r['name']) === $key) { $found = true; if (better($row, $r)) $r = $row; break; } }
unset($r);
if (!$found) $d[] = $row;
sortRank($d);
$d = array_slice($d, 0, $KEEP);
ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($d, JSON_UNESCAPED_UNICODE)); fflush($fp); flock($fp, LOCK_UN); fclose($fp);
$dv = visible($d); $rank = null;
foreach ($dv as $i => $r) if (mb_strtolower($r['name']) === $key) { $rank = $i + 1; break; }
out(200, ['ok' => true, 'rank' => $rank, 'top' => array_map('pub', array_slice($dv, 0, 10))]);
