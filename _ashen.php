<?php
// Nucleo comum do Ashen Horde: banco SQLite (WAL), limitador de taxa e helpers.
// Dados ficam FORA da pasta publica (public_html). Este arquivo nao responde nada se aberto direto.
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_ashen.php') { http_response_code(404); exit; }

ini_set('display_errors', '0'); ini_set('log_errors', '1');   // nunca mostrar caminhos/erros ao cliente
$ASH_POS = strpos(__DIR__, '/public_html');
define('ASH_DIR', $ASH_POS !== false ? substr(__DIR__, 0, $ASH_POS) : dirname(__DIR__));
define('ASH_DB', ASH_DIR . '/ashen.sqlite');
define('ASH_OLD_JSON', ASH_DIR . '/ashen-accounts.json');

function ash_out($code, $arr) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}
set_exception_handler(function ($e) {   // nunca vaza detalhes internos
    ash_out(503, ['error' => 'Server busy. Try again in a moment.']);
});

function ash_body($max) {   // corpo JSON com limite de tamanho (nao le gigabytes na memoria)
    ash_origin_check();
    $raw = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($raw) > $max) ash_out(413, ['error' => 'Request too large']);
    $in = json_decode($raw, true);
    return is_array($in) ? $in : null;
}

function ash_ip() {   // IPv6: agrupa por /64 (um usuario recebe milhoes de enderecos; sem isso o limite por IP seria burlavel)
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0'; $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16) $ip = 'v6:' . bin2hex(substr($bin, 0, 8));
    return hash('sha256', $ip);
}
function ash_s($v) { return is_string($v) || is_int($v) || is_float($v) ? (string)$v : ''; }   // arrays/objetos viram '' em vez de avisos
function ash_origin_check() {   // bloqueia POST vindo de outro site (CSRF / uso do navegador da vitima para queimar limites)
    $o = $_SERVER['HTTP_ORIGIN'] ?? ''; if ($o === '') return;
    $oh = strtolower((string)parse_url($o, PHP_URL_HOST)); $h = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($oh === '' || $oh !== $h) ash_out(403, ['error' => 'Forbidden']);
}

function ash_db() {
    static $db = null;
    if ($db) return $db;
    $db = new PDO('sqlite:' . ASH_DB);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec('PRAGMA journal_mode=WAL');
    $db->exec('PRAGMA synchronous=NORMAL');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 1) ash_init($db);
    return $db;
}

function ash_init($db) {
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() >= 1) { $db->exec('COMMIT'); return; }   // outro processo ja fez
        $db->exec('CREATE TABLE IF NOT EXISTS users(
            k TEXT PRIMARY KEY, name TEXT NOT NULL, hash TEXT NOT NULL, email TEXT NOT NULL DEFAULT "",
            data TEXT, prev TEXT, ts INTEGER NOT NULL DEFAULT 0, created TEXT, rq INTEGER NOT NULL DEFAULT 0,
            reset_h TEXT, reset_exp INTEGER NOT NULL DEFAULT 0, reset_tries INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE IF NOT EXISTS tokens(h TEXT PRIMARY KEY, k TEXT NOT NULL, at INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS tokens_k ON tokens(k)');
        $db->exec('CREATE TABLE IF NOT EXISTS rl(b TEXT NOT NULL, t INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS rl_b ON rl(b, t)');
        $db->exec('CREATE TABLE IF NOT EXISTS known(k TEXT NOT NULL, ip TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(k, ip))');
        $db->exec('CREATE TABLE IF NOT EXISTS runs(rid TEXT PRIMARY KEY, ts INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0)');
        // migracao unica do JSON antigo (o arquivo original fica como backup)
        if (is_file(ASH_OLD_JSON)) {
            $raw = (string)file_get_contents(ASH_OLD_JSON);
            if (trim($raw) !== '') {
                $old = json_decode($raw, true);
                if (!is_array($old) || !isset($old['users']) || !is_array($old['users'])) throw new RuntimeException('old accounts file unreadable');   // NUNCA criar banco vazio por cima de dados que existem
                $iu = $db->prepare('INSERT OR IGNORE INTO users(k,name,hash,email,data,prev,ts,created,rq,reset_h,reset_exp,reset_tries) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
                $it = $db->prepare('INSERT OR IGNORE INTO tokens(h,k,at) VALUES(?,?,?)');
                foreach ($old['users'] as $k => $u) {
                    $r = $u['reset'] ?? null;
                    $iu->execute([(string)$k, (string)($u['name'] ?? $k), (string)($u['hash'] ?? ''), (string)($u['email'] ?? ''),
                        isset($u['data']) ? json_encode($u['data'], JSON_UNESCAPED_UNICODE) : null,
                        !empty($u['prev']) ? json_encode($u['prev'], JSON_UNESCAPED_UNICODE) : null,
                        (int)($u['ts'] ?? 0), (string)($u['created'] ?? ''), (int)($u['rq'] ?? 0),
                        is_array($r) ? ($r['h'] ?? null) : null, is_array($r) ? (int)($r['exp'] ?? 0) : 0, is_array($r) ? (int)($r['tries'] ?? 0) : 0]);
                    foreach (($u['tokens'] ?? []) as $t) if (!empty($t['h'])) $it->execute([(string)$t['h'], (string)$k, (int)($t['at'] ?? 0)]);
                }
            }
        }
        $db->exec('PRAGMA user_version=1');
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $x) {}
        throw $e;
    }
    if (is_file(ASH_OLD_JSON)) @rename(ASH_OLD_JSON, ASH_OLD_JSON . '.migrated');
}

// ---- limitador de taxa em janela deslizante (bucket, limite, janela em s, custo) ----
function ash_rl($bucket, $limit, $win, $cost = 1) {   // true = permitido (e consome); false = estourou
    $db = ash_db(); $now = time();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('DELETE FROM rl WHERE b=? AND t<=?')->execute([$bucket, $now - $win]);
        $st = $db->prepare('SELECT COUNT(*) FROM rl WHERE b=?'); $st->execute([$bucket]);
        if ((int)$st->fetchColumn() + $cost > $limit) { $db->exec('COMMIT'); return false; }
        $ins = $db->prepare('INSERT INTO rl(b,t) VALUES(?,?)');
        for ($i = 0; $i < $cost; $i++) $ins->execute([$bucket, $now]);
        if (random_int(1, 200) === 1) $db->exec('DELETE FROM rl WHERE t<' . ($now - 3700) . '; DELETE FROM runs WHERE ts<' . ($now - 43200));
        $db->exec('COMMIT');
        return true;
    } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $x) {} throw $e; }
}
function ash_rl_count($bucket, $win) {
    $st = ash_db()->prepare('SELECT COUNT(*) FROM rl WHERE b=? AND t>=?'); $st->execute([$bucket, time() - $win]);
    return (int)$st->fetchColumn();
}
function ash_rl_add($bucket, $n = 1) {
    $ins = ash_db()->prepare('INSERT INTO rl(b,t) VALUES(?,?)');
    for ($i = 0; $i < $n; $i++) $ins->execute([$bucket, time()]);
}
function ash_rl_clear($bucket) { ash_db()->prepare('DELETE FROM rl WHERE b=?')->execute([$bucket]); }

// ---- guildas: esquema e ajudantes compartilhados por guild.php e api.php ----
function ash_guild_schema($db) {
    static $done = false; if ($done) return; $done = true;
    $db->exec('CREATE TABLE IF NOT EXISTS guilds(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, nk TEXT NOT NULL UNIQUE, owner TEXT NOT NULL UNIQUE,
      mode TEXT NOT NULL DEFAULT "request", preset INTEGER NOT NULL DEFAULT 0, logo BLOB, logo_st TEXT NOT NULL DEFAULT "none", created INTEGER NOT NULL, tag TEXT NOT NULL DEFAULT "")');
    $cols = array_column($db->query('PRAGMA table_info(guilds)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('tag', $cols, true)) $db->exec('ALTER TABLE guilds ADD COLUMN tag TEXT NOT NULL DEFAULT ""');
    $db->exec('CREATE TABLE IF NOT EXISTS gmembers(k TEXT PRIMARY KEY, gid INTEGER NOT NULL, joined INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS gm_g ON gmembers(gid)');
    $db->exec('CREATE TABLE IF NOT EXISTS greq(k TEXT NOT NULL, gid INTEGER NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(k, gid))');
    $db->exec('CREATE TABLE IF NOT EXISTS gscore(wk TEXT NOT NULL, k TEXT NOT NULL, gid INTEGER NOT NULL, pts INTEGER NOT NULL, PRIMARY KEY(wk, k))');
    $db->exec('CREATE INDEX IF NOT EXISTS gs_wg ON gscore(wk, gid)');
    $db->exec('CREATE TABLE IF NOT EXISTS gactive(k TEXT PRIMARY KEY, at INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS gweeks(wk TEXT PRIMARY KEY, winner INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS gaward(wk TEXT NOT NULL, k TEXT NOT NULL, skin TEXT NOT NULL, PRIMARY KEY(wk, k))');
}
function ash_week($t = null) {   // semana de segunda a domingo, horario de Sao Paulo
    $d = new DateTime('@' . ($t ?? time())); $d->setTimezone(new DateTimeZone('America/Sao_Paulo')); return $d->format('o-\\WW');
}
function ash_token_user($db, $t) {   // chave da conta ou null (nao encerra a requisicao)
    if (!is_string($t) || strlen($t) !== 48 || !ctype_xdigit($t)) return null;
    $st = $db->prepare('SELECT k FROM tokens WHERE h=? AND at>?'); $st->execute([hash('sha256', $t), time() - 7776000]);
    $k = $st->fetchColumn(); return $k === false ? null : (string)$k;
}
const G_RM = [1, 1.5, 2, 3, 4];
function ash_run_points($wave, $kills, $win, $realm, $dg) {
    $base = ($win ? 1000 : 0) + min($wave, 60) * 10 + intdiv(min($kills, 6000), 10);
    return (int)round($base * G_RM[$realm % 5] * (1 + 0.1 * $dg));
}
function ash_guild_level($db, $gid) {   // nivel pelos membros ATIVOS (enviaram uma run nos ultimos 7 dias)
    $st = $db->prepare('SELECT COUNT(*) FROM gmembers m JOIN gactive a ON a.k=m.k WHERE m.gid=? AND a.at>?'); $st->execute([$gid, time() - 604800]);
    $n = (int)$st->fetchColumn(); return [$n >= 20 ? 5 : ($n >= 15 ? 4 : ($n >= 10 ? 3 : ($n >= 5 ? 2 : 1))), $n];
}
const G_SOULS = [0, 0, 0.02, 0.04, 0.05];   // por nivel-1: bonus de souls por run
