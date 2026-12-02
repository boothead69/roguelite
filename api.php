<?php
// Ranking do Ashen Horde. Dados guardados FORA da pasta pública (public_html).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$pos = strpos(__DIR__, '/public_html');
$dataDir = $pos !== false ? substr(__DIR__, 0, $pos) : dirname(__DIR__);
$KEEP = 200;

function out($code, $arr) { http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }
// ordem: vitorias primeiro e, entre elas, o MENOR tempo; sem vitoria: onda, depois abates, depois menor tempo
function rk($r) { return $r["win"] ? [1, -$r["time"], 0, 0] : [0, $r['wave'], $r['kills'], -$r['time']]; }
function sortRank(&$d) { usort($d, function ($a, $b) { return rk($b) <=> rk($a); }); }
function better($n, $o) { return rk($n) > rk($o); }
function pub($r) { return ['name' => $r['name'], 'wave' => (int)$r['wave'], 'kills' => (int)$r['kills'], 'time' => (int)$r['time'], 'lvl' => (int)$r['lvl'], 'hero' => $r['hero'], 'win' => (bool)$r['win']]; }

$hidFile = $dataDir . '/ashen-hidden.json';
function hiddenList() { global $hidFile; $h = is_file($hidFile) ? (json_decode((string)file_get_contents($hidFile), true) ?: []) : []; return is_array($h) ? $h : []; }
function visible($d) { $h = array_flip(hiddenList()); return array_values(array_filter($d, function ($r) use ($h) { return !isset($h[mb_strtolower($r['name'])]); })); }
$realm = (int)($_GET['realm'] ?? 0); $sm = !empty($_GET['sm']); $dg = (int)($_GET['dg'] ?? 0); $en = !empty($_GET['en']);   // en = ranking Endless (continuou depois do chefe final)   // sm = ranking de quem usou Summon Boss
if ($_SERVER['REQUEST_METHOD'] === 'POST') { $in = json_decode((string)file_get_contents('php://input'), true) ?: []; // admin (opcional): crie ashen-admin.key FORA da public_html com uma chave sua. POST {"admin":"hide"|"unhide"|"list","name":"...","key":"..."}
    if (isset($in['admin'])) {
        $kf = $dataDir . '/ashen-admin.key'; $key = is_file($kf) ? trim((string)file_get_contents($kf)) : '';
        if ($key === '' || !hash_equals($key, (string)($in['key'] ?? ''))) out(403, ['error' => 'Forbidden']);
        $nm = mb_strtolower(trim((string)($in['name'] ?? ''))); $h = hiddenList();
        if ($in['admin'] === 'hide' && $nm !== '' && !in_array($nm, $h, true)) $h[] = $nm;
        elseif ($in['admin'] === 'unhide') $h = array_values(array_diff($h, [$nm]));
        elseif ($in['admin'] !== 'list' && $in['admin'] !== 'hide') out(400, ['error' => 'Bad command']);
        file_put_contents($hidFile, json_encode(array_values($h)), LOCK_EX); out(200, ['hidden' => $h]);
    }
    $realm = (int)($in['realm'] ?? -1); $sm = !empty($in['sm']); $dg = (int)($in['dg'] ?? 0); $en = !empty($in['en']); }
if ($realm < 0 || $realm > 9) out(400, ['error' => 'Invalid realm']);
if ($dg < 0 || $dg > 5 || ($realm < 5 && $dg > 0)) out(400, ['error' => 'Invalid danger']);   // dg 1-5 so vale nos reinos Danger (5-9); sem dg = placar antigo
$file = $dataDir . '/ashen-ranking-' . $realm . ($dg > 0 ? '-d' . $dg : '') . ($sm ? '-s' : '') . ($en ? '-e' : '') . '.json';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $d = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $d = visible($d); sortRank($d);
    $n = max(1, min(50, (int)($_GET['top'] ?? 10)));
    out(200, ['top' => array_map('pub', array_slice($d, 0, $n))]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Method not allowed']);

$name  = trim(preg_replace('/[^\p{L}\p{N} _.\-#]/u', '', (string)($in['name'] ?? '')));
$name  = mb_substr(preg_replace('/\s+/u', ' ', $name), 0, 18);
$wave  = (int)($in['wave'] ?? 0);
$kills = (int)($in['kills'] ?? 0);
$time  = (int)($in['time'] ?? 0);
$lvl   = (int)($in['lvl'] ?? 1);
$win   = !empty($in['win']);
$hero  = mb_substr(preg_replace('/[^\p{L} ]/u', '', (string)($in['hero'] ?? '')), 0, 14);
// checagens de plausibilidade (uma onda a cada 30 s; abates e tempo dentro do possível)
if (mb_strlen($name) < 2 || $wave < 1 || $wave > ($en ? 200 : 60) || ($en && $wave < 26) || $time < 5 || $time > 7200 || $kills < 0 || $kills > $time * 40 || $lvl < 1 || $lvl > 300
    || (!$sm && $wave > floor($time / 30) + 2) || (!$sm && $win && $time < 700) || ($win && $wave < 25) || !empty($in['tuned'])) out(400, ['error' => 'Invalid score']);   // vitoria exige onda 25 (>= 720 s) sem Summon

$ip  = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '0');
$now = time();
$rlFile = $dataDir . '/ashen-ratelimit.json';
$rl = is_file($rlFile) ? (json_decode((string)file_get_contents($rlFile), true) ?: []) : [];
foreach ($rl as $k => $t) if ($now - $t > 3600) unset($rl[$k]);
if (isset($rl[$ip]) && $now - $rl[$ip] < 10) out(429, ['error' => 'Wait a few seconds and try again']);
$rl[$ip] = $now;
@file_put_contents($rlFile, json_encode($rl), LOCK_EX);

$row = ['name' => $name, 'wave' => $wave, 'kills' => $kills, 'time' => $time, 'lvl' => $lvl, 'hero' => $hero, 'win' => $win, 'at' => date('c')];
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
$rank = null;
foreach ($d as $i => $r) if (mb_strtolower($r['name']) === $key) { $rank = $i + 1; break; }
$dv = visible($d); $rank = null;
foreach ($dv as $i => $r) if (mb_strtolower($r['name']) === $key) { $rank = $i + 1; break; }
out(200, ['ok' => true, 'rank' => $rank, 'top' => array_map('pub', array_slice($dv, 0, 10))]);
