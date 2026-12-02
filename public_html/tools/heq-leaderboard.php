<?php
/**
 * Health Economics Challenge — leaderboard API.
 * Lives next to heq-quiz.html (public_html/tools/). Needs no database:
 * scores are kept in tools/heq-data/leaderboard.json, which this script
 * creates and protects with a "deny all" .htaccess.
 *
 *   GET  heq-leaderboard.php?action=top[&id=PLAYER_ID]   -> top players (JSON)
 *   POST heq-leaderboard.php  {id, name, score, correct, seconds, tries}
 *        -> records the player's FIRST finished run (later runs are practice and do not change the board)
 *
 * Trainer tools (only work once ADMIN_KEY below is set):
 *   GET  heq-leaderboard.php?action=export&key=ADMIN_KEY  -> CSV download of all players
 *   GET  heq-leaderboard.php?action=reset&key=ADMIN_KEY   -> clears the leaderboard (start a new batch)
 */
declare(strict_types=1);

const ADMIN_KEY   = '';      // set a long random secret to enable export/reset; leave '' to disable
const TOP_N       = 100;     // rows returned to the quiz
const MAX_PLAYERS = 5000;    // hard cap on stored players
const QUESTIONS   = 50;
const MAX_SCORE   = QUESTIONS * 100;
const MAX_SECONDS = 40 * 60 + 30;  // 40-minute limit plus a little network slack
const IP_LIMIT    = 40;      // max submissions per IP per hour (a classroom can share one IP)

$dataDir  = __DIR__ . '/heq-data';
$dataFile = $dataDir . '/leaderboard.json';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(int $code, array $data): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function str_len(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s); }

/** Open the store under an exclusive lock, let $fn change it, write it back if asked. */
function with_store(string $dir, string $file, callable $fn) {
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) out(500, ['ok' => false, 'error' => 'Storage folder could not be created.']);
    }
    if (!file_exists($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    if (!file_exists($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');

    $fh = @fopen($file, 'c+');
    if (!$fh) out(500, ['ok' => false, 'error' => 'Storage file could not be opened.']);
    flock($fh, LOCK_EX);
    $raw  = stream_get_contents($fh);
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) $data = [];
    $data += ['players' => [], 'ips' => []];

    [$result, $write] = $fn($data);

    if ($write) {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($data, JSON_UNESCAPED_UNICODE));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

/** Higher score first; on a tie the faster run, then the earlier finisher. */
function ranked(array $players): array {
    $rows = array_values($players);
    usort($rows, fn($a, $b) => [$b['score'], $a['seconds'], $a['at']] <=> [$a['score'], $b['seconds'], $b['at']]);
    return $rows;
}

function public_row(array $p, int $rank, ?string $me): array {
    return ['rank' => $rank, 'name' => $p['name'], 'score' => $p['score'], 'correct' => $p['correct'],
            'seconds' => $p['seconds'], 'tries' => $p['tries'],
            'date' => gmdate('Y-m-d', (int)$p['at']), 'me' => $me !== null && hash_equals($p['id'], $me)];
}

function valid_id($id): bool { return is_string($id) && preg_match('/^[a-f0-9]{16,40}$/', $id) === 1; }

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? ($method === 'POST' ? 'submit' : 'top');

/* ---------- admin ---------- */
if ($action === 'export' || $action === 'reset') {
    $key = (string)($_GET['key'] ?? '');
    if (ADMIN_KEY === '' || !hash_equals(ADMIN_KEY, $key)) out(403, ['ok' => false, 'error' => 'Forbidden']);

    if ($action === 'reset') {
        with_store($dataDir, $dataFile, function (&$d) { $d = ['players' => [], 'ips' => []]; return [null, true]; });
        out(200, ['ok' => true, 'message' => 'Leaderboard cleared.']);
    }
    $rows = with_store($dataDir, $dataFile, fn(&$d) => [ranked($d['players']), false]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="health-economics-leaderboard-' . gmdate('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Rank', 'Name', 'Score (of ' . MAX_SCORE . ')', 'Correct (of ' . QUESTIONS . ')', 'Time (seconds)', 'Wrong tries', 'Finished (UTC)']);
    foreach ($rows as $i => $p) {
        // prefix risky leading characters so spreadsheet apps don't treat names as formulas
        $name = preg_match('/^[=+\-@]/', $p['name']) ? "'" . $p['name'] : $p['name'];
        fputcsv($o, [$i + 1, $name, $p['score'], $p['correct'], $p['seconds'], $p['tries'], gmdate('Y-m-d H:i', (int)$p['at'])]);
    }
    exit;
}

/* ---------- top ---------- */
if ($action === 'top') {
    $me = isset($_GET['id']) && valid_id($_GET['id']) ? $_GET['id'] : null;
    $res = with_store($dataDir, $dataFile, function (&$d) use ($me) {
        $rows = ranked($d['players']);
        $entries = [];
        foreach (array_slice($rows, 0, TOP_N) as $i => $p) $entries[] = public_row($p, $i + 1, $me);
        $mine = null;
        if ($me !== null) foreach ($rows as $i => $p) if (hash_equals($p['id'], $me)) { $mine = public_row($p, $i + 1, $me); break; }
        return [['ok' => true, 'entries' => $entries, 'me' => $mine, 'players' => count($rows)], false];
    });
    out(200, $res);
}

/* ---------- submit ---------- */
if ($action === 'submit' && $method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 4096);
    $in  = json_decode($raw ?: '', true);
    if (!is_array($in)) out(400, ['ok' => false, 'error' => 'Bad request']);

    $id = $in['id'] ?? null;
    if (!valid_id($id)) out(400, ['ok' => false, 'error' => 'Bad player id']);

    $name = preg_replace('/\s+/u', ' ', trim((string)($in['name'] ?? '')));
    if ($name === null || str_len($name) < 2 || str_len($name) > 24 || !preg_match("/^[\p{L}\p{M}\p{N} .'\-]+$/u", $name)) {
        out(400, ['ok' => false, 'error' => 'Name must be 2–24 letters, numbers, spaces, dots, hyphens or apostrophes.']);
    }

    $score   = (int)($in['score'] ?? -1);
    $correct = (int)($in['correct'] ?? -1);
    $seconds = (int)($in['seconds'] ?? -1);
    $tries   = (int)($in['tries'] ?? -1);
    if ($score < 0 || $score > MAX_SCORE || $correct < 0 || $correct > QUESTIONS
        || $seconds < 1 || $seconds > MAX_SECONDS || $tries < 0 || $tries > QUESTIONS * 3
        || $score > $correct * 100) {
        out(400, ['ok' => false, 'error' => 'Result out of range']);
    }

    $ipKey = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|heq');
    $now   = time();

    $res = with_store($dataDir, $dataFile, function (&$d) use ($id, $name, $score, $correct, $seconds, $tries, $ipKey, $now) {
        // rate limit per IP (hashed, never stored raw)
        foreach ($d['ips'] as $k => $times) {
            $d['ips'][$k] = array_values(array_filter($times, fn($t) => $t > $now - 3600));
            if (!$d['ips'][$k]) unset($d['ips'][$k]);
        }
        if (count($d['ips'][$ipKey] ?? []) >= IP_LIMIT) return [['ok' => false, 'error' => 'Too many submissions — try again later.', '_code' => 429], true];
        $d['ips'][$ipKey][] = $now;

        $first = !isset($d['players'][$id]);
        if ($first) {
            if (count($d['players']) >= MAX_PLAYERS) return [['ok' => false, 'error' => 'Leaderboard is full.', '_code' => 507], true];
            $d['players'][$id] = ['id' => $id, 'name' => $name, 'score' => $score, 'correct' => $correct,
                                  'seconds' => $seconds, 'tries' => $tries, 'at' => $now];
        }
        $rows = ranked($d['players']);
        $rank = 1;
        foreach ($rows as $i => $r) if ($r['id'] === $id) { $rank = $i + 1; break; }
        return [['ok' => true, 'counted' => $first, 'rank' => $rank, 'score' => $d['players'][$id]['score'], 'players' => count($rows)], true];
    });
    $code = $res['_code'] ?? 200;
    unset($res['_code']);
    out($code, $res);
}

out(405, ['ok' => false, 'error' => 'Method not allowed']);
