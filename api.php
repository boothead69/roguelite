<?php
// Ranking do Ashen Horde. Dados guardados FORA da pasta pública (public_html).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$pos = strpos(__DIR__, '/public_html');
$dataDir = $pos !== false ? substr(__DIR__, 0, $pos) : dirname(__DIR__);
$KEEP = 200;

function out($code, $arr) { http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }
// ordem: venceu primeiro, depois onda, abates e menor tempo
function sortRank(&$d) { usort($d, function ($a, $b) { return [(int)$b['win'], $b['wave'], $b['kills'], -$b['time']] <=> [(int)$a['win'], $a['wave'], $a['kills'], -$a['time']]; }); }
function better($n, $o) { return [(int)$n['win'], $n['wave'], $n['kills'], -$n['time']] > [(int)$o['win'], $o['wave'], $o['kills'], -$o['time']]; }
function pub($r) { return ['name' => $r['name'], 'wave' => (int)$r['wave'], 'kills' => (int)$r['kills'], 'time' => (int)$r['time'], 'lvl' => (int)$r['lvl'], 'hero' => $r['hero'], 'win' => (bool)$r['win']]; }

$realm = (int)($_GET['realm'] ?? 0); $sm = !empty($_GET['sm']); $dg = (int)($_GET['dg'] ?? 0);   // sm = ranking de quem usou Summon Boss
if ($_SERVER['REQUEST_METHOD'] === 'POST') { $in = json_decode((string)file_get_contents('php://input'), true) ?: []; $realm = (int)($in['realm'] ?? -1); $sm = !empty($in['sm']); $dg = (int)($in['dg'] ?? 0); }
if ($realm < 0 || $realm > 9) out(400, ['error' => 'Invalid realm']);
if ($dg < 0 || $dg > 5 || ($realm < 5 && $dg > 0)) out(400, ['error' => 'Invalid danger']);   // dg 1-5 so vale nos reinos Danger (5-9); sem dg = placar antigo
$file = $dataDir . '/ashen-ranking-' . $realm . ($dg > 0 ? '-d' . $dg : '') . ($sm ? '-s' : '') . '.json';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $d = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    sortRank($d);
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
if (mb_strlen($name) < 2 || $wave < 1 || $wave > 60 || $time < 5 || $time > 7200 || $kills < 0 || $kills > $time * 40 || $lvl < 1 || $lvl > 300
    || (!$sm && $wave > floor($time / 30) + 2)) out(400, ['error' => 'Invalid score']);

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
out(200, ['ok' => true, 'rank' => $rank, 'top' => array_map('pub', array_slice($d, 0, 10))]);
