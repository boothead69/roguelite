<?php
// Guildas do Ashen Horde (Fase 1: criar, listar, entrar, gerir). Mesmo banco SQLite das contas.
// Logos: presets (so um id, sem arquivo) ou upload (re-codificado em PNG 128x128 pelo servidor, aprovacao manual antes de ficar publico).
require __DIR__ . '/_ashen.php';
const NEED_REALM = 2;      // mapMax >= 2  == mundo 3 liberado
const MAX_MEMBERS = 30;
const MAX_PRESET = 11;     // ids 0..11

$db = ash_db();
ash_guild_schema($db);

// ---- imagem do logo publico (GET guild.php?logo=ID): so se aprovado ----
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $id = (int)($_GET['logo'] ?? 0);
    $st = $db->prepare('SELECT logo FROM guilds WHERE id=? AND logo_st="ok"'); $st->execute([$id]);
    $b = $st->fetchColumn();
    if ($b === false || $b === null) { http_response_code(404); exit; }
    header('Content-Type: image/png'); header('Cache-Control: public, max-age=600'); header('X-Content-Type-Options: nosniff');
    echo $b; exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ash_out(405, ['error' => 'Method not allowed']);
$in = ash_body(300000);
if ($in === null) ash_out(400, ['error' => 'Bad request']);
$act = ash_s($in['action'] ?? '');
$ip = ash_ip();

function lim($ok, $msg = 'Too many requests. Wait a moment.') { if (!$ok) ash_out(429, ['error' => $msg]); }
function tokUser($db, $t) {
    if (!is_string($t) || strlen($t) !== 48 || !ctype_xdigit($t)) ash_out(401, ['error' => 'Log in to use guilds.']);
    $st = $db->prepare('SELECT k FROM tokens WHERE h=? AND at>?'); $st->execute([hash('sha256', $t), time() - 7776000]);
    $k = $st->fetchColumn(); if ($k === false) ash_out(401, ['error' => 'Session expired. Log in again.']);
    return (string)$k;
}
function userName($db, $k) { $st = $db->prepare('SELECT name FROM users WHERE k=?'); $st->execute([$k]); return (string)$st->fetchColumn(); }
function userRealm($db, $k) {
    $st = $db->prepare('SELECT data FROM users WHERE k=?'); $st->execute([$k]); $d = json_decode((string)$st->fetchColumn(), true);
    return is_array($d) ? (int)($d['mapMax'] ?? 0) : 0;
}
function myGuildId($db, $k) { $st = $db->prepare('SELECT gid FROM gmembers WHERE k=?'); $st->execute([$k]); $g = $st->fetchColumn(); return $g === false ? 0 : (int)$g; }
function normName($n) { return strtolower(preg_replace('/\s+/', ' ', trim($n))); }
function badName($n) {   // filtro simples (pt/en) com troca de leetspeak; moderacao final e do admin
    $t = strtr(strtolower($n), ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '_' => '', '-' => '', ' ' => '', '.' => '']);
    return (bool)preg_match('/(fuck|shit|bitch|cunt|nigg|fagg|rape|nazi|hitler|porra|caralho|puta|viado|buceta|merda|cuzao|foda|pinto|xota|bosta|retard|whore|slut|pedofil|pedo)/', $t);
}
function gjson($db, $g, $viewer = null) {
    $cnt = $db->prepare('SELECT COUNT(*) FROM gmembers WHERE gid=?'); $cnt->execute([$g['id']]);
    $o = ['id' => (int)$g['id'], 'name' => $g['name'], 'mode' => $g['mode'], 'members' => (int)$cnt->fetchColumn(), 'max' => MAX_MEMBERS,
          'preset' => (int)$g['preset'], 'img' => $g['logo_st'] === 'ok', 'ownerName' => userName($db, $g['owner']), 'tag' => $g['tag']];
    [$o['level'], $o['active']] = ash_guild_level($db, (int)$g['id']);
    return $o;
}
function makeLogo($data) {   // data:image/...;base64 -> PNG 128x128 limpo, ou null
    if (!function_exists('imagecreatefromstring')) return null;
    if (!is_string($data) || !preg_match('#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$#', $data, $m) || strlen($m[2]) > 220000) return null;
    $raw = base64_decode($m[2], true); if ($raw === false || strlen($raw) > 160000) return null;
    $info = @getimagesizefromstring($raw); if (!$info || $info[0] < 16 || $info[1] < 16 || $info[0] > 2048 || $info[1] > 2048) return null;
    $src = @imagecreatefromstring($raw); if (!$src) return null;
    $w = imagesx($src); $h = imagesy($src); $s = min($w, $h);
    $dst = imagecreatetruecolor(128, 128); imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, intdiv($w - $s, 2), intdiv($h - $s, 2), 128, 128, $s, $s);
    ob_start(); imagepng($dst, null, 9); $png = ob_get_clean();
    return $png !== '' && strlen($png) < 60000 ? $png : null;
}
const G_SKINS = ['met_crown', 'raio_crown', 'rel_crown'];   // 1a, 2a e 3a vitoria semanal do jogador
function guildWeekScore($db, $gid, $wk) {
    $st = $db->prepare('SELECT pts FROM gscore WHERE wk=? AND gid=? ORDER BY pts DESC LIMIT 10'); $st->execute([$wk, $gid]);
    return (int)array_sum($st->fetchAll(PDO::FETCH_COLUMN));
}
function resolveWeek($db) {   // fecha a semana passada uma vez: guilda com >=5 jogadores pontuando e maior placar leva; os jogadores ganham skin
    $wk = ash_week(time() - 604800);
    $st = $db->prepare('SELECT 1 FROM gweeks WHERE wk=?'); $st->execute([$wk]); if ($st->fetchColumn()) return;
    tx($db, function () use ($db, $wk) {
        $st = $db->prepare('SELECT 1 FROM gweeks WHERE wk=?'); $st->execute([$wk]); if ($st->fetchColumn()) return;
        $q = $db->prepare('SELECT gid, COUNT(*) n FROM gscore WHERE wk=? GROUP BY gid HAVING n>=5'); $q->execute([$wk]);
        $best = 0; $bs = -1;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $sc = guildWeekScore($db, (int)$r['gid'], $wk); if ($sc > $bs || ($sc === $bs && (int)$r['gid'] < $best)) { $bs = $sc; $best = (int)$r['gid']; } }
        $db->prepare('INSERT INTO gweeks(wk,winner) VALUES(?,?)')->execute([$wk, $best]);
        if ($best) {
            $m = $db->prepare('SELECT k FROM gscore WHERE wk=? AND gid=?'); $m->execute([$wk, $best]);
            foreach ($m->fetchAll(PDO::FETCH_COLUMN) as $k) {
                $c = $db->prepare('SELECT COUNT(*) FROM gaward WHERE k=?'); $c->execute([$k]); $n = (int)$c->fetchColumn();
                $db->prepare('INSERT OR IGNORE INTO gaward(wk,k,skin) VALUES(?,?,?)')->execute([$wk, $k, G_SKINS[min($n, count(G_SKINS) - 1)]]);
            }
        }
    });
}
function myAwards($db, $k) {
    resolveWeek($db);
    $st = $db->prepare('SELECT skin FROM gaward WHERE k=? ORDER BY wk'); $st->execute([$k]); return array_values(array_unique($st->fetchAll(PDO::FETCH_COLUMN)));
}
function admKey() { $f = ASH_DIR . '/ashen-admin.key'; return is_file($f) ? trim((string)file_get_contents($f)) : ''; }
function tx($db, $fn) { $db->exec('BEGIN IMMEDIATE'); try { $r = $fn(); $db->exec('COMMIT'); return $r; } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $x) {} throw $e; } }

switch ($act) {
case 'list': {
    lim(ash_rl('gl:' . $ip, 60, 60));
    $q = normName(ash_s($in['q'] ?? '')); if (strlen($q) > 20) $q = substr($q, 0, 20);
    $st = $db->prepare('SELECT * FROM guilds WHERE nk LIKE ? ORDER BY (SELECT COUNT(*) FROM gmembers m WHERE m.gid=guilds.id) DESC, id ASC LIMIT 40');
    $st->execute(['%' . str_replace(['%', '_'], ['', ''], $q) . '%']);
    $out = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) $out[] = gjson($db, $g);
    ash_out(200, ['ok' => true, 'guilds' => $out]);
}
case 'me': {
    $k = tokUser($db, $in['token'] ?? null); lim(ash_rl('gm:' . $k, 60, 60));
    $realm = userRealm($db, $k); $gid = myGuildId($db, $k);
    $res = ['ok' => true, 'realm' => $realm, 'canCreate' => $realm >= NEED_REALM, 'need' => NEED_REALM + 1, 'guild' => null];
    if ($gid) {
        $st = $db->prepare('SELECT * FROM guilds WHERE id=?'); $st->execute([$gid]); $g = $st->fetch(PDO::FETCH_ASSOC);
        $gj = gjson($db, $g); $gj['owner'] = $g['owner'] === $k; $gj['logoSt'] = $g['logo_st'];
        { if ($g['logo_st'] === 'pending' && $g['logo']) $gj['pendingLogo'] = 'data:image/png;base64,' . base64_encode($g['logo']); }
        $ms = $db->prepare('SELECT m.k, u.name, m.joined FROM gmembers m JOIN users u ON u.k=m.k WHERE m.gid=? ORDER BY m.joined'); $ms->execute([$gid]);
        $gj['list'] = array_map(fn($r) => ['name' => $r['name'], 'owner' => $r['k'] === $g['owner'], 'you' => $r['k'] === $k], $ms->fetchAll(PDO::FETCH_ASSOC));
        if ($g['owner'] === $k) {
            $rq = $db->prepare('SELECT r.k, u.name FROM greq r JOIN users u ON u.k=r.k WHERE r.gid=? ORDER BY r.at LIMIT 30'); $rq->execute([$gid]);
            $gj['requests'] = $rq->fetchAll(PDO::FETCH_ASSOC);
        }
        $gj['perk'] = ['souls' => G_SOULS[$gj['level'] - 1], 'title' => $gj['level'] >= 5];
        $wk = ash_week(); $gj['score'] = guildWeekScore($db, $gid, $wk);
        $res['guild'] = $gj;
    } else {
        $rq = $db->prepare('SELECT gid FROM greq WHERE k=?'); $rq->execute([$k]); $res['pending'] = array_map('intval', $rq->fetchAll(PDO::FETCH_COLUMN));
    }
    $res['week'] = ash_week(); $res['awards'] = myAwards($db, $k); $res['reward'] = G_SKINS;
    ash_out(200, $res);
}
case 'rank': {   // ranking semanal de guildas + vencedora da semana passada
    lim(ash_rl('gr:' . $ip, 60, 60)); resolveWeek($db); $wk = ash_week();
    $st = $db->prepare('SELECT gid, COUNT(*) n FROM gscore WHERE wk=? GROUP BY gid'); $st->execute([$wk]); $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $g = $db->prepare('SELECT * FROM guilds WHERE id=?'); $g->execute([(int)$r['gid']]); $g = $g->fetch(PDO::FETCH_ASSOC); if (!$g) continue;
        $j = gjson($db, $g); $j['score'] = guildWeekScore($db, (int)$g['id'], $wk); $j['scorers'] = (int)$r['n']; $rows[] = $j;
    }
    usort($rows, fn($a, $b) => $b['score'] <=> $a['score']);
    $pw = $db->prepare('SELECT winner FROM gweeks WHERE wk=?'); $pw->execute([ash_week(time() - 604800)]); $w = (int)$pw->fetchColumn(); $last = null;
    if ($w) { $g = $db->prepare('SELECT * FROM guilds WHERE id=?'); $g->execute([$w]); $g = $g->fetch(PDO::FETCH_ASSOC); if ($g) $last = gjson($db, $g); }
    $left = 604800 - ((time() - (new DateTime('monday this week 00:00', new DateTimeZone('America/Sao_Paulo')))->getTimestamp()) % 604800);
    ash_out(200, ['ok' => true, 'week' => $wk, 'top' => array_slice($rows, 0, 20), 'last' => $last, 'endsIn' => $left, 'need' => 5, 'reward' => G_SKINS]);
}
case 'create': {
    $k = tokUser($db, $in['token'] ?? null); lim(ash_rl('gc:' . $k, 5, 3600)); lim(ash_rl('gc:all', 200, 3600));
    if (userRealm($db, $k) < NEED_REALM) ash_out(403, ['error' => 'Guilds unlock at Realm 3: defeat the final boss of Sunscour City first.']);
    $name = trim(preg_replace('/\s+/', ' ', ash_s($in['name'] ?? '')));
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 \'\-_.]{1,18}[A-Za-z0-9]$/', $name)) ash_out(400, ['error' => 'Guild name: 3-20 characters, letters, numbers, spaces and \' - _ .']);
    if (badName($name)) ash_out(400, ['error' => 'That name is not allowed.']);
    $tag = strtoupper(trim(ash_s($in['tag'] ?? '')));
    if (!preg_match('/^[A-Z0-9]{2,4}$/', $tag)) ash_out(400, ['error' => 'Tag: 2-4 letters or numbers (shown as [TAG] in the ranking).']);
    if (badName($tag)) ash_out(400, ['error' => 'That tag is not allowed.']);
    $mode = ash_s($in['mode'] ?? 'request') === 'open' ? 'open' : 'request';
    $logo = $in['logo'] ?? []; $preset = 0; $png = null; $st = 'none';
    if (is_array($logo) && ($logo['type'] ?? '') === 'img') {
        $png = makeLogo($logo['data'] ?? null);
        if ($png === null) ash_out(400, ['error' => 'Could not use that image. Use a PNG, JPEG or WebP, or pick a ready-made emblem.']);
        $st = 'pending'; $preset = max(0, min(MAX_PRESET, (int)($logo['preset'] ?? 0)));
    } elseif (is_array($logo)) $preset = max(0, min(MAX_PRESET, (int)($logo['id'] ?? 0)));
    $res = tx($db, function () use ($db, $k, $name, $tag, $mode, $preset, $png, $st) {
        if (myGuildId($db, $k)) ash_out(409, ['error' => 'You are already in a guild.']);
        try { $db->prepare('INSERT INTO guilds(name,nk,owner,mode,preset,logo,logo_st,created,tag) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$name, normName($name), $k, $mode, $preset, $png, $st, time(), $tag]); }
        catch (PDOException $e) { ash_out(409, ['error' => 'That guild name (or you already own a guild) is taken.']); }
        $gid = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO gmembers(k,gid,joined) VALUES(?,?,?)')->execute([$k, $gid, time()]);
        $db->prepare('DELETE FROM greq WHERE k=?')->execute([$k]);
        return ['ok' => true, 'id' => $gid, 'pending' => $st === 'pending'];
    });
    ash_out(200, $res);
}
case 'join': {
    $k = tokUser($db, $in['token'] ?? null); lim(ash_rl('gj:' . $k, 20, 3600)); $gid = (int)($in['id'] ?? 0);
    $res = tx($db, function () use ($db, $k, $gid) {
        if (myGuildId($db, $k)) ash_out(409, ['error' => 'You are already in a guild.']);
        $st = $db->prepare('SELECT * FROM guilds WHERE id=?'); $st->execute([$gid]); $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) ash_out(404, ['error' => 'Guild not found.']);
        $c = $db->prepare('SELECT COUNT(*) FROM gmembers WHERE gid=?'); $c->execute([$gid]);
        if ((int)$c->fetchColumn() >= MAX_MEMBERS) ash_out(409, ['error' => 'This guild is full.']);
        if ($g['mode'] === 'open') {
            $db->prepare('INSERT INTO gmembers(k,gid,joined) VALUES(?,?,?)')->execute([$k, $gid, time()]);
            $db->prepare('DELETE FROM greq WHERE k=?')->execute([$k]);
            return ['ok' => true, 'joined' => true];
        }
        $n = $db->prepare('SELECT COUNT(*) FROM greq WHERE k=?'); $n->execute([$k]);
        if ((int)$n->fetchColumn() >= 5) ash_out(409, ['error' => 'You have too many pending requests. Cancel one first.']);
        $db->prepare('INSERT OR IGNORE INTO greq(k,gid,at) VALUES(?,?,?)')->execute([$k, $gid, time()]);
        return ['ok' => true, 'joined' => false];
    });
    ash_out(200, $res);
}
case 'cancel': {
    $k = tokUser($db, $in['token'] ?? null);
    $db->prepare('DELETE FROM greq WHERE k=? AND gid=?')->execute([$k, (int)($in['id'] ?? 0)]);
    ash_out(200, ['ok' => true]);
}
case 'answer': {   // dono aceita/recusa pedido
    $k = tokUser($db, $in['token'] ?? null); lim(ash_rl('ga:' . $k, 120, 3600));
    $who = strtolower(ash_s($in['user'] ?? '')); $yes = !empty($in['yes']);
    $res = tx($db, function () use ($db, $k, $who, $yes) {
        $gid = myGuildId($db, $k); $st = $db->prepare('SELECT owner FROM guilds WHERE id=?'); $st->execute([$gid]);
        if (!$gid || $st->fetchColumn() !== $k) ash_out(403, ['error' => 'Only the guild owner can do this.']);
        $r = $db->prepare('SELECT 1 FROM greq WHERE k=? AND gid=?'); $r->execute([$who, $gid]);
        if (!$r->fetchColumn()) ash_out(404, ['error' => 'Request not found.']);
        $db->prepare('DELETE FROM greq WHERE k=? AND gid=?')->execute([$who, $gid]);
        if ($yes) {
            if (myGuildId($db, $who)) ash_out(409, ['error' => 'That player already joined another guild.']);
            $c = $db->prepare('SELECT COUNT(*) FROM gmembers WHERE gid=?'); $c->execute([$gid]);
            if ((int)$c->fetchColumn() >= MAX_MEMBERS) ash_out(409, ['error' => 'Your guild is full.']);
            $db->prepare('INSERT INTO gmembers(k,gid,joined) VALUES(?,?,?)')->execute([$who, $gid, time()]);
            $db->prepare('DELETE FROM greq WHERE k=?')->execute([$who]);
        }
        return ['ok' => true];
    });
    ash_out(200, $res);
}
case 'kick': {
    $k = tokUser($db, $in['token'] ?? null); $who = strtolower(ash_s($in['user'] ?? ''));
    $res = tx($db, function () use ($db, $k, $who) {
        $gid = myGuildId($db, $k); $st = $db->prepare('SELECT owner FROM guilds WHERE id=?'); $st->execute([$gid]);
        if (!$gid || $st->fetchColumn() !== $k) ash_out(403, ['error' => 'Only the guild owner can do this.']);
        if ($who === $k) ash_out(400, ['error' => 'Use Disband to close your guild.']);
        $db->prepare('DELETE FROM gmembers WHERE k=? AND gid=?')->execute([$who, $gid]);
        return ['ok' => true];
    });
    ash_out(200, $res);
}
case 'leave': {
    $k = tokUser($db, $in['token'] ?? null);
    $res = tx($db, function () use ($db, $k) {
        $gid = myGuildId($db, $k); if (!$gid) return ['ok' => true];
        $st = $db->prepare('SELECT owner FROM guilds WHERE id=?'); $st->execute([$gid]);
        if ($st->fetchColumn() === $k) ash_out(400, ['error' => 'The owner cannot leave. Disband the guild instead.']);
        $db->prepare('DELETE FROM gmembers WHERE k=?')->execute([$k]);
        return ['ok' => true];
    });
    ash_out(200, $res);
}
case 'disband': {
    $k = tokUser($db, $in['token'] ?? null);
    $res = tx($db, function () use ($db, $k) {
        $gid = myGuildId($db, $k); $st = $db->prepare('SELECT owner FROM guilds WHERE id=?'); $st->execute([$gid]);
        if (!$gid || $st->fetchColumn() !== $k) ash_out(403, ['error' => 'Only the guild owner can do this.']);
        $db->prepare('DELETE FROM gmembers WHERE gid=?')->execute([$gid]); $db->prepare('DELETE FROM greq WHERE gid=?')->execute([$gid]);
        $db->prepare('DELETE FROM guilds WHERE id=?')->execute([$gid]);
        return ['ok' => true];
    });
    ash_out(200, $res);
}
// ---- moderacao: chave em ashen-admin.key (fora da pasta publica). Sem o arquivo, fica desligado. ----
case 'admin_pending': case 'admin_review': {
    lim(ash_rl('ad:' . $ip, 30, 600), 'Too many attempts.');
    $key = admKey(); $given = ash_s($in['key'] ?? '');
    if ($key === '' || strlen($key) < 16 || !hash_equals($key, $given)) { ash_rl('ad:' . $ip, 30, 600, 4); ash_out(403, ['error' => 'Forbidden']); }
    if ($act === 'admin_pending') {
        $rows = $db->query('SELECT id,name,logo FROM guilds WHERE logo_st="pending" ORDER BY id LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
        ash_out(200, ['ok' => true, 'items' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'img' => 'data:image/png;base64,' . base64_encode($r['logo'])], $rows)]);
    }
    $id = (int)($in['id'] ?? 0);
    if (!empty($in['approve'])) $db->prepare('UPDATE guilds SET logo_st="ok" WHERE id=? AND logo_st="pending"')->execute([$id]);
    else $db->prepare('UPDATE guilds SET logo=NULL, logo_st="none" WHERE id=? AND logo_st="pending"')->execute([$id]);
    ash_out(200, ['ok' => true]);
}
default:
    ash_out(400, ['error' => 'Unknown action']);
}
