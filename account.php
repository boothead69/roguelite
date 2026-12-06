<?php
// Contas e progresso na nuvem do Ashen Horde (SQLite). Dados FORA da pasta publica.
require __DIR__ . '/_ashen.php';
const MAX_ACCOUNTS = 100000;
const MAX_DATA = 40000;   // bytes do progresso
const LOGIN_TRIES = 8;    // erros de senha por (conta + dispositivo) em 10 min
const ACCOUNT_SPRAY = 60; // erros de senha numa conta, somando todos os IPs, em 10 min

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ash_out(405, ['error' => 'Method not allowed']);
$in = ash_body(100000);
if ($in === null) ash_out(400, ['error' => 'Bad request']);
$act = ash_s($in['action'] ?? '');
$ip = ash_ip();
$db = ash_db();

function validUser($u) { return is_string($u) && preg_match('/^[A-Za-z0-9_.\-]{3,16}$/', $u); }
function validData($d) {
    if (!is_array($d) || !isset($d['souls']) || !is_numeric($d['souls']) || $d['souls'] < 0 || $d['souls'] > 1e12 || !is_finite((float)$d['souls'])) return false;
    if (isset($d['nodes']) && !is_array($d['nodes'])) return false;
    $j = json_encode($d);
    return $j !== false && strlen($j) <= MAX_DATA;
}
function limited($ok, $msg = 'Too many attempts. Wait a few minutes.') { if (!$ok) ash_out(429, ['error' => $msg]); }
function getUser($db, $k) { $st = $db->prepare('SELECT * FROM users WHERE k=?'); $st->execute([$k]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
function newToken($db, $k) {
    $t = bin2hex(random_bytes(24));
    $db->prepare('INSERT INTO tokens(h,k,at) VALUES(?,?,?)')->execute([hash('sha256', $t), $k, time()]);
    $db->prepare('DELETE FROM tokens WHERE k=? AND h NOT IN (SELECT h FROM tokens WHERE k=? ORDER BY at DESC, rowid DESC LIMIT 6)')->execute([$k, $k]);
    return $t;
}
function tokenUser($db, $token) {   // chave da conta dona do token, ou 401
    if (!is_string($token) || strlen($token) !== 48 || !ctype_xdigit($token)) ash_out(401, ['error' => 'Session expired. Log in again.']);
    $st = $db->prepare('SELECT k FROM tokens WHERE h=? AND at>?'); $st->execute([hash('sha256', $token), time() - 7776000]);   // sessao vale 90 dias
    $k = $st->fetchColumn();
    if ($k === false) ash_out(401, ['error' => 'Session expired. Log in again.']);
    return (string)$k;
}
function dj($s) { return $s === null || $s === '' ? null : json_decode($s, true); }
function tx($db, $fn) {
    $db->exec('BEGIN IMMEDIATE');
    try { $r = $fn(); $db->exec('COMMIT'); return $r; }
    catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $x) {} throw $e; }
}

switch ($act) {
case 'register': {
    limited(ash_rl('a:' . $ip, 20, 600, 3));
    limited(ash_rl('reg:all', 300, 3600, 1), 'Registration is busy. Try again later.');
    $user = $in['user'] ?? ''; $pass = ash_s($in['pass'] ?? ''); $email = trim(ash_s($in['email'] ?? ''));
    if (!validUser($user)) ash_out(400, ['error' => 'Username: 3-16 letters, numbers, _ . -']);
    if (strlen($pass) < 6 || strlen($pass) > 100) ash_out(400, ['error' => 'Password must have at least 6 characters']);
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100)) ash_out(400, ['error' => 'Invalid email']);
    $data = $in['data'] ?? null; if ($data !== null && !validData($data)) $data = null;
    $key = strtolower($user); $hash = password_hash($pass, PASSWORD_DEFAULT);   // custo de CPU fora da trava do banco
    $res = tx($db, function () use ($db, $key, $user, $hash, $email, $data) {
        if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() >= MAX_ACCOUNTS) ash_out(503, ['error' => 'Registration is closed']);
        $ts = $data ? time() : 0;
        try {
            $db->prepare('INSERT INTO users(k,name,hash,email,data,prev,ts,created) VALUES(?,?,?,?,?,NULL,?,?)')
               ->execute([$key, $user, $hash, $email, $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null, $ts, date('c')]);
        } catch (PDOException $e) { ash_out(409, ['error' => 'This username is taken']); }
        return ['ok' => true, 'token' => newToken($db, $key), 'name' => $user, 'ts' => $ts, 'hasEmail' => $email !== ''];
    });
    ash_out(200, $res);
}
case 'login': {
    limited(ash_rl('a:' . $ip, 20, 600, 1));
    $user = ash_s($in['user'] ?? ''); $pass = ash_s($in['pass'] ?? '');
    $key = strtolower($user); if (strlen($key) > 40) $key = substr($key, 0, 40);
    // bloqueio por conta + dispositivo: quem erra a senha trava so a si mesmo, nao o dono da conta
    $fb = 'f:' . $key . '|' . $ip;
    if (ash_rl_count($fb, 600) >= LOGIN_TRIES) ash_out(429, ['error' => 'Too many wrong passwords from this device. Wait a few minutes.']);
    $stk = $db->prepare('SELECT 1 FROM known WHERE k=? AND ip=? AND at>?'); $stk->execute([$key, $ip, time() - 2592000]);
    $trusted = (bool)$stk->fetchColumn();
    if (!$trusted && ash_rl_count('g:' . $key, 600) >= ACCOUNT_SPRAY) ash_out(429, ['error' => 'This account is under heavy login attempts. Try again in a few minutes.']);
    $u = getUser($db, $key);
    $ok = password_verify($pass, $u ? $u['hash'] : '$2y$10$1hnfcS.QnOUgs7XEAR9uyuFTqB7B.ydKLuaGQUO/CUqHoBwnl/Qca');   // mesmo custo exista a conta ou nao
    if (!$u || !$ok) {
        ash_rl_add($fb); if ($u) ash_rl_add('g:' . $key);
        ash_out(401, ['error' => 'Wrong username or password']);
    }
    ash_rl_clear($fb);
    $res = tx($db, function () use ($db, $key, $ip, $u) {
        $db->prepare('INSERT OR REPLACE INTO known(k,ip,at) VALUES(?,?,?)')->execute([$key, $ip, time()]);
        return ['ok' => true, 'token' => newToken($db, $key), 'name' => $u['name'], 'ts' => (int)$u['ts'], 'data' => dj($u['data']), 'hasEmail' => $u['email'] !== ''];
    });
    ash_out(200, $res);
}
case 'load': {
    $k = tokenUser($db, $in['token'] ?? null); $u = getUser($db, $k);
    if (!$u) ash_out(401, ['error' => 'Session expired. Log in again.']);
    ash_out(200, ['ok' => true, 'name' => $u['name'], 'ts' => (int)$u['ts'], 'data' => dj($u['data']), 'hasPrev' => !empty($u['prev']), 'hasEmail' => $u['email'] !== '']);
}
case 'save': {
    $data = $in['data'] ?? null; $base = (int)($in['base'] ?? 0); $force = !empty($in['force']);
    if (!validData($data)) ash_out(400, ['error' => 'Invalid save data']);
    $k = tokenUser($db, $in['token'] ?? null);
    $new = json_encode($data, JSON_UNESCAPED_UNICODE);
    $res = tx($db, function () use ($db, $k, $new, $base, $force) {
        $u = getUser($db, $k);
        if (!$u) ash_out(401, ['error' => 'Session expired. Log in again.']);
        if (!$force && (int)$u['ts'] !== $base && $u['data']) ash_out(409, ['error' => 'conflict', 'ts' => (int)$u['ts'], 'data' => dj($u['data'])]);
        $prev = $u['prev'];
        if ($u['data'] && $u['data'] !== $new && json_encode(dj($u['data'])) !== json_encode(dj($new))) $prev = $u['data'];   // so guarda a versao anterior quando o progresso muda de verdade
        $ts = max(time(), (int)$u['ts'] + 1);
        $db->prepare('UPDATE users SET data=?, prev=?, ts=? WHERE k=?')->execute([$new, $prev, $ts, $k]);
        return ['ok' => true, 'ts' => $ts];
    });
    ash_out(200, $res);
}
case 'restore': {
    $k = tokenUser($db, $in['token'] ?? null);
    $res = tx($db, function () use ($db, $k) {
        $u = getUser($db, $k);
        if (!$u) ash_out(401, ['error' => 'Session expired. Log in again.']);
        if (empty($u['prev'])) ash_out(404, ['error' => 'No previous save']);
        $ts = max(time(), (int)$u['ts'] + 1);
        $db->prepare('UPDATE users SET data=?, prev=?, ts=? WHERE k=?')->execute([$u['prev'], $u['data'], $ts, $k]);
        return ['ok' => true, 'ts' => $ts, 'data' => dj($u['prev'])];
    });
    ash_out(200, $res);
}
case 'email': {
    $email = trim(ash_s($in['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) ash_out(400, ['error' => 'Invalid email']);
    $k = tokenUser($db, $in['token'] ?? null);
    $db->prepare('UPDATE users SET email=? WHERE k=?')->execute([$email, $k]);
    ash_out(200, ['ok' => true]);
}
case 'logout': {
    $t = $in['token'] ?? null;
    if (is_string($t) && strlen($t) === 48 && ctype_xdigit($t)) $db->prepare('DELETE FROM tokens WHERE h=?')->execute([hash('sha256', $t)]);
    ash_out(200, ['ok' => true]);
}
case 'reset_request': {
    limited(ash_rl('a:' . $ip, 20, 600, 4));
    $key = strtolower(ash_s($in['user'] ?? '')); if (strlen($key) > 40) $key = substr($key, 0, 40);
    $mail = null; $code = null;
    $u = getUser($db, $key);
    if ($u && !ash_rl('rr:' . $key, 4, 3600)) ash_out(200, ['ok' => true, 'msg' => 'If that account has an email, a code was sent.']);   // max 4 codigos/hora por conta: segura palpite de codigo e spam no email da vitima
    if ($u && $u['email'] !== '' && time() - (int)$u['rq'] > 60) {
        $code = (string)random_int(100000, 999999); $mail = $u['email'];
        $db->prepare('UPDATE users SET reset_h=?, reset_exp=?, reset_tries=0, rq=? WHERE k=?')->execute([hash('sha256', $code), time() + 900, time(), $key]);
    }
    if ($mail) {
        @mail($mail, 'Ashen Horde - password reset code', "Your Ashen Horde reset code is: $code\nIt expires in 15 minutes. If you did not ask for it, ignore this email.",
              "From: Ashen Horde <noreply@magodainformatica.com.br>\r\nContent-Type: text/plain; charset=utf-8");
    }
    ash_out(200, ['ok' => true, 'msg' => 'If that account has an email, a code was sent.']);   // resposta igual para nao revelar quais contas existem
}
case 'reset_confirm': {
    limited(ash_rl('a:' . $ip, 20, 600, 2));
    $key = strtolower(ash_s($in['user'] ?? '')); if (strlen($key) > 40) $key = substr($key, 0, 40);
    $code = trim(ash_s($in['code'] ?? '')); $pass = ash_s($in['pass'] ?? '');
    if (strlen($pass) < 6 || strlen($pass) > 100) ash_out(400, ['error' => 'Password must have at least 6 characters']);
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    tx($db, function () use ($db, $key, $code, $hash) {
        $u = getUser($db, $key);
        if (!$u || !$u['reset_h'] || (int)$u['reset_exp'] < time() || (int)$u['reset_tries'] >= 5) ash_out(400, ['error' => 'Invalid or expired code']);
        if (!hash_equals($u['reset_h'], hash('sha256', $code))) {
            $db->prepare('UPDATE users SET reset_tries=reset_tries+1 WHERE k=?')->execute([$key]);
            $db->exec('COMMIT'); ash_out(400, ['error' => 'Invalid or expired code']);   // grava a tentativa mesmo no erro
        }
        $db->prepare('UPDATE users SET hash=?, reset_h=NULL, reset_exp=0, reset_tries=0 WHERE k=?')->execute([$hash, $key]);
        $db->prepare('DELETE FROM tokens WHERE k=?')->execute([$key]);
        $db->prepare('DELETE FROM rl WHERE b=? OR b LIKE ?')->execute(['g:' . $key, 'f:' . $key . '|%']);
    });
    ash_out(200, ['ok' => true]);
}
default:
    ash_out(400, ['error' => 'Unknown action']);
}
