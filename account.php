<?php
// Contas e progresso na nuvem do Ashen Horde. Dados guardados FORA da pasta pública (public_html).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$pos = strpos(__DIR__, '/public_html');
$dataDir = $pos !== false ? substr(__DIR__, 0, $pos) : dirname(__DIR__);
$FILE = $dataDir . '/ashen-accounts.json';
$RLF  = $dataDir . '/ashen-acct-ratelimit.json';
const MAX_ACCOUNTS = 5000;
const MAX_DATA = 40000;   // bytes do progresso

function out($code, $arr) { http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Method not allowed']);
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) out(400, ['error' => 'Bad request']);
$act = (string)($in['action'] ?? '');

// ---- limite de tentativas por IP (login/cadastro/recuperação): 20 a cada 10 min ----
function rateLimit($dataDir, $RLF, $cost) {
    $ip = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '0'); $now = time();
    $fp = fopen($RLF, 'c+'); if (!$fp) return;
    flock($fp, LOCK_EX);
    $rl = json_decode((string)stream_get_contents($fp), true) ?: [];
    foreach ($rl as $k => $v) $rl[$k] = array_values(array_filter($v, fn($t) => $now - $t < 600));
    $rl = array_filter($rl);
    $h = $rl[$ip] ?? [];
    if (count($h) + $cost > 20) { flock($fp, LOCK_UN); fclose($fp); out(429, ['error' => 'Too many attempts. Wait a few minutes.']); }
    for ($i = 0; $i < $cost; $i++) $h[] = $now;
    $rl[$ip] = $h;
    ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($rl)); fflush($fp); flock($fp, LOCK_UN); fclose($fp);
}

function validUser($u) { return is_string($u) && preg_match('/^[A-Za-z0-9_.\-]{3,16}$/', $u); }
function validData($d) {
    if (!is_array($d) || !isset($d['souls']) || !is_numeric($d['souls']) || $d['souls'] < 0) return false;
    if (isset($d['nodes']) && !is_array($d['nodes'])) return false;
    return strlen(json_encode($d)) <= MAX_DATA;
}

// ---- acesso ao arquivo com trava ----
function openDb($FILE) {
    $fp = fopen($FILE, 'c+'); if (!$fp) out(500, ['error' => 'Storage unavailable']);
    flock($fp, LOCK_EX);
    $raw = (string)stream_get_contents($fp);
    $db = json_decode($raw, true);
    if (!is_array($db) || !isset($db['users'])) {
        if (trim($raw) !== '') { flock($fp, LOCK_UN); fclose($fp); out(500, ['error' => 'Storage temporarily unavailable']); }   // arquivo ilegivel: NUNCA sobrescrever com banco vazio
        $db = ['users' => []];
    }
    return [$fp, $db, $raw];
}
function closeDb($fp, $db, $write) {
    if ($write) {
        $enc = json_encode($db, JSON_UNESCAPED_UNICODE);
        if ($enc === false || $enc === '') { flock($fp, LOCK_UN); fclose($fp); out(500, ['error' => 'Could not save']); }
        $meta = stream_get_meta_data($fp); $path = $meta['uri'] ?? '';
        if ($path !== '' && is_file($path) && (!is_file($path . '.bak') || time() - filemtime($path . '.bak') > 600)) @copy($path, $path . '.bak');   // backup a cada 10 min
        ftruncate($fp, 0); rewind($fp); fwrite($fp, $enc); fflush($fp);
    }
    flock($fp, LOCK_UN); fclose($fp);
}
function newToken(&$u) {
    $t = bin2hex(random_bytes(24));
    $u['tokens'] = array_slice(array_merge($u['tokens'] ?? [], [['h' => hash('sha256', $t), 'at' => time()]]), -6);
    return $t;
}
function findByToken(&$db, $token) {
    if (!is_string($token) || strlen($token) !== 48) return null;
    $h = hash('sha256', $token);
    foreach ($db['users'] as $k => $u) foreach ($u['tokens'] ?? [] as $t) if (hash_equals($t['h'], $h)) return $k;
    return null;
}
function summary($d) { return ['souls' => (int)($d['souls'] ?? 0), 'total' => (int)($d['total'] ?? 0), 'mapMax' => (int)($d['mapMax'] ?? 0)]; }

switch ($act) {
case 'register': {
    rateLimit($dataDir, $RLF, 3);
    $user = $in['user'] ?? ''; $pass = (string)($in['pass'] ?? ''); $email = trim((string)($in['email'] ?? ''));
    if (!validUser($user)) out(400, ['error' => 'Username: 3-16 letters, numbers, _ . -']);
    if (strlen($pass) < 6 || strlen($pass) > 100) out(400, ['error' => 'Password must have at least 6 characters']);
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100)) out(400, ['error' => 'Invalid email']);
    $data = $in['data'] ?? null; if ($data !== null && !validData($data)) $data = null;
    [$fp, $db] = openDb($FILE);
    $key = strtolower($user);
    if (isset($db['users'][$key])) { closeDb($fp, $db, false); out(409, ['error' => 'This username is taken']); }
    if (count($db['users']) >= MAX_ACCOUNTS) { closeDb($fp, $db, false); out(503, ['error' => 'Registration is closed']); }
    $u = ['name' => $user, 'hash' => password_hash($pass, PASSWORD_DEFAULT), 'email' => $email, 'data' => $data, 'prev' => null, 'ts' => $data ? time() : 0, 'created' => date('c'), 'tokens' => [], 'fails' => 0, 'lock' => 0];
    $tok = newToken($u);
    $db['users'][$key] = $u;
    closeDb($fp, $db, true);
    out(200, ['ok' => true, 'token' => $tok, 'name' => $user, 'ts' => $u['ts'], 'hasEmail' => $email !== '']);
}
case 'login': {
    rateLimit($dataDir, $RLF, 1);
    $user = (string)($in['user'] ?? ''); $pass = (string)($in['pass'] ?? '');
    [$fp, $db] = openDb($FILE);
    $key = strtolower($user);
    if (!isset($db['users'][$key])) { closeDb($fp, $db, false); out(401, ['error' => 'Wrong username or password']); }
    $u = &$db['users'][$key];
    if (($u['lock'] ?? 0) > time()) { closeDb($fp, $db, false); out(429, ['error' => 'Account locked for a few minutes after failed attempts']); }
    if (!password_verify($pass, $u['hash'])) {
        $u['fails'] = ($u['fails'] ?? 0) + 1;
        if ($u['fails'] >= 8) { $u['lock'] = time() + 600; $u['fails'] = 0; }
        closeDb($fp, $db, true); out(401, ['error' => 'Wrong username or password']);
    }
    $u['fails'] = 0; $u['lock'] = 0;
    $tok = newToken($u);
    $res = ['ok' => true, 'token' => $tok, 'name' => $u['name'], 'ts' => (int)$u['ts'], 'data' => $u['data'], 'hasEmail' => !empty($u['email'])];
    closeDb($fp, $db, true);
    out(200, $res);
}
case 'load': {
    [$fp, $db] = openDb($FILE);
    $k = findByToken($db, $in['token'] ?? null);
    if ($k === null) { closeDb($fp, $db, false); out(401, ['error' => 'Session expired. Log in again.']); }
    $u = $db['users'][$k]; closeDb($fp, $db, false);
    out(200, ['ok' => true, 'name' => $u['name'], 'ts' => (int)$u['ts'], 'data' => $u['data'], 'hasPrev' => !empty($u['prev']), 'hasEmail' => !empty($u['email'])]);
}
case 'save': {
    $data = $in['data'] ?? null; $base = (int)($in['base'] ?? 0); $force = !empty($in['force']);
    if (!validData($data)) out(400, ['error' => 'Invalid save data']);
    [$fp, $db] = openDb($FILE);
    $k = findByToken($db, $in['token'] ?? null);
    if ($k === null) { closeDb($fp, $db, false); out(401, ['error' => 'Session expired. Log in again.']); }
    $u = &$db['users'][$k];
    if (!$force && (int)$u['ts'] !== $base && $u['data']) { $res = ['error' => 'conflict', 'ts' => (int)$u['ts'], 'data' => $u['data']]; closeDb($fp, $db, false); out(409, $res); }
    // guarda a versão anterior só quando o progresso muda de verdade (proteção contra reset acidental)
    if ($u['data'] && json_encode($u['data']) !== json_encode($data)) $u['prev'] = $u['data'];
    $u['data'] = $data; $u['ts'] = max(time(), (int)$u['ts'] + 1);
    $ts = (int)$u['ts'];
    closeDb($fp, $db, true);
    out(200, ['ok' => true, 'ts' => $ts]);
}
case 'restore': {
    [$fp, $db] = openDb($FILE);
    $k = findByToken($db, $in['token'] ?? null);
    if ($k === null) { closeDb($fp, $db, false); out(401, ['error' => 'Session expired. Log in again.']); }
    $u = &$db['users'][$k];
    if (empty($u['prev'])) { closeDb($fp, $db, false); out(404, ['error' => 'No previous save']); }
    $cur = $u['data']; $u['data'] = $u['prev']; $u['prev'] = $cur; $u['ts'] = max(time(), (int)$u['ts'] + 1);
    $res = ['ok' => true, 'ts' => (int)$u['ts'], 'data' => $u['data']];
    closeDb($fp, $db, true);
    out(200, $res);
}
case 'email': {
    $email = trim((string)($in['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) out(400, ['error' => 'Invalid email']);
    [$fp, $db] = openDb($FILE);
    $k = findByToken($db, $in['token'] ?? null);
    if ($k === null) { closeDb($fp, $db, false); out(401, ['error' => 'Session expired. Log in again.']); }
    $db['users'][$k]['email'] = $email;
    closeDb($fp, $db, true);
    out(200, ['ok' => true]);
}
case 'logout': {
    [$fp, $db] = openDb($FILE);
    $k = findByToken($db, $in['token'] ?? null);
    if ($k !== null) { $h = hash('sha256', $in['token']); $db['users'][$k]['tokens'] = array_values(array_filter($db['users'][$k]['tokens'], fn($t) => !hash_equals($t['h'], $h))); closeDb($fp, $db, true); }
    else closeDb($fp, $db, false);
    out(200, ['ok' => true]);
}
case 'reset_request': {
    rateLimit($dataDir, $RLF, 4);
    $user = (string)($in['user'] ?? '');
    [$fp, $db] = openDb($FILE);
    $key = strtolower($user); $mail = null; $code = null;
    if (isset($db['users'][$key]) && !empty($db['users'][$key]['email'])) {
        $u = &$db['users'][$key];
        if (time() - (int)($u['rq'] ?? 0) > 60) {
            $code = (string)random_int(100000, 999999);
            $u['reset'] = ['h' => hash('sha256', $code), 'exp' => time() + 900, 'tries' => 0]; $u['rq'] = time();
            $mail = $u['email'];
        }
        unset($u);
    }
    closeDb($fp, $db, $mail !== null);
    if ($mail) {
        @mail($mail, 'Ashen Horde - password reset code', "Your Ashen Horde reset code is: $code\nIt expires in 15 minutes. If you did not ask for it, ignore this email.",
              "From: Ashen Horde <noreply@magodainformatica.com.br>\r\nContent-Type: text/plain; charset=utf-8");
    }
    out(200, ['ok' => true, 'msg' => 'If that account has an email, a code was sent.']);   // resposta igual para não revelar quais contas existem
}
case 'reset_confirm': {
    rateLimit($dataDir, $RLF, 2);
    $user = (string)($in['user'] ?? ''); $code = trim((string)($in['code'] ?? '')); $pass = (string)($in['pass'] ?? '');
    if (strlen($pass) < 6 || strlen($pass) > 100) out(400, ['error' => 'Password must have at least 6 characters']);
    [$fp, $db] = openDb($FILE);
    $key = strtolower($user);
    $u = isset($db['users'][$key]) ? $db['users'][$key] : null;
    $r = $u['reset'] ?? null;
    if (!$r || $r['exp'] < time() || $r['tries'] >= 5) { closeDb($fp, $db, false); out(400, ['error' => 'Invalid or expired code']); }
    if (!hash_equals($r['h'], hash('sha256', $code))) { $db['users'][$key]['reset']['tries']++; closeDb($fp, $db, true); out(400, ['error' => 'Invalid or expired code']); }
    $db['users'][$key]['hash'] = password_hash($pass, PASSWORD_DEFAULT);
    $db['users'][$key]['reset'] = null; $db['users'][$key]['tokens'] = []; $db['users'][$key]['fails'] = 0; $db['users'][$key]['lock'] = 0;
    closeDb($fp, $db, true);
    out(200, ['ok' => true]);
}
default:
    out(400, ['error' => 'Unknown action']);
}
