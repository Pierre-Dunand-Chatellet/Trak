<?php
declare(strict_types=1);

const STORE_GUARD = '<' . '?php exit;' . ' ?' . ">\n";

function dataDir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;

    $dir = __DIR__ . '/data';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        fail('Impossible de créer le dossier api/data (permissions).', 500, 'storage');
    }
    if (!is_writable($dir)) {
        fail("Le dossier api/data n'est pas accessible en écriture.", 500, 'storage');
    }

    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
    if (!file_exists($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');

    return $dir;
}

function lockAcquire(): void {
    static $handle = null;
    static $depth  = 0;

    if ($depth === 0) {
        $handle = @fopen(dataDir() . '/.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            fail('Stockage momentanément indisponible.', 503, 'locked');
        }
        $GLOBALS['trak_lock_handle'] = $handle;
    }
    $depth++;
    $GLOBALS['trak_lock_depth'] = $depth;
}

function lockRelease(): void {
    $depth = (int) ($GLOBALS['trak_lock_depth'] ?? 0);
    if ($depth <= 0) return;
    $depth--;
    $GLOBALS['trak_lock_depth'] = $depth;
    if ($depth === 0 && isset($GLOBALS['trak_lock_handle'])) {
        flock($GLOBALS['trak_lock_handle'], LOCK_UN);
        fclose($GLOBALS['trak_lock_handle']);
        unset($GLOBALS['trak_lock_handle']);
    }
}

function withLock(callable $fn) {
    lockAcquire();
    try {
        return $fn();
    } finally {
        lockRelease();
    }
}

function storeRead(string $name): array {
    $file = dataDir() . '/' . $name . '.php';
    if (!is_file($file)) return [];
    $raw = @file_get_contents($file);
    $nl = $raw === false ? false : strpos($raw, "\n");
    $data = $nl === false ? null : json_decode(substr($raw, $nl + 1), true);
    if (is_array($data)) return $data;
    if ($name === 'users' || strncmp($name, 'user-', 5) === 0) {
        fail('Données illisibles dans api/data : rien n\'a été modifié.', 500, 'storage');
    }
    return [];
}

function storeWrite(string $name, array $data): void {
    $file = dataDir() . '/' . $name . '.php';
    $tmp  = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) fail('Écriture impossible dans api/data.', 500, 'storage');
    $body = STORE_GUARD . $json;

    if (@file_put_contents($tmp, $body) === false) {
        fail('Écriture impossible dans api/data.', 500, 'storage');
    }
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        fail('Écriture impossible dans api/data.', 500, 'storage');
    }
}

function userByEmail(string $email): ?array {
    $users = storeRead('users');
    if (!isset($users[$email]) || !is_array($users[$email])) return null;
    return $users[$email] + ['email' => $email];
}

function userCreate(string $email, string $hash): array {
    return withLock(function () use ($email, $hash) {
        $users = storeRead('users');
        if (isset($users[$email])) return [];
        $user = [
            'id'         => bin2hex(random_bytes(8)),
            'pass_hash'  => $hash,
            'created_at' => time(),
        ];
        $users[$email] = $user;
        storeWrite('users', $users);
        return $user + ['email' => $email];
    });
}

function userSetPassword(string $email, string $hash): void {
    withLock(function () use ($email, $hash) {
        $users = storeRead('users');
        if (!isset($users[$email])) return;
        $users[$email]['pass_hash'] = $hash;
        storeWrite('users', $users);
    });
}

function userDelete(string $email, string $userId): bool {
    if (!preg_match('/^[a-f0-9]{1,64}$/', $userId)) return false;
    return withLock(function () use ($email, $userId) {
        $users = storeRead('users');
        if (!isset($users[$email]) || !is_array($users[$email]) || ($users[$email]['id'] ?? '') !== $userId) return false;

        $file = dataDir() . '/user-' . $userId . '.php';
        if (is_file($file) && !@unlink($file)) {
            fail('Suppression impossible dans api/data. Réessayez.', 500, 'storage');
        }

        unset($users[$email]);
        storeWrite('users', $users);

        $sessions = sessionsRead();
        $n = 0;
        foreach ($sessions as $key => $s) {
            if (is_array($s) && ($s['id'] ?? '') === $userId) { unset($sessions[$key]); $n++; }
        }
        if ($n) storeWrite('sessions', $sessions);

        $kept = [];
        $attempts = storeRead('attempts');
        foreach ($attempts as $a) {
            if (is_array($a) && ($a['email'] ?? '') !== $email) $kept[] = $a;
        }
        if (count($kept) !== count($attempts)) storeWrite('attempts', $kept);
        return true;
    });
}

const SESSION_PREFIX = 'h:';

function sessionKey(string $token): string {
    return SESSION_PREFIX . hash('sha256', $token);
}

function sessionsRead(): array {
    $sessions = storeRead('sessions');
    foreach (array_keys($sessions) as $key) {
        if (strncmp((string) $key, SESSION_PREFIX, strlen(SESSION_PREFIX)) !== 0) return sessionsMigrate();
    }
    return $sessions;
}

function sessionsMigrate(): array {
    return withLock(function () {
        $old = storeRead('sessions');
        $new = [];
        foreach ($old as $key => $s) {
            $key = (string) $key;
            $new[strncmp($key, SESSION_PREFIX, strlen(SESSION_PREFIX)) === 0 ? $key : sessionKey($key)] = $s;
        }
        if ($new !== $old) storeWrite('sessions', $new);
        return $new;
    });
}

function sessionCreate(string $token, array $user, string $label): void {
    withLock(function () use ($token, $user, $label) {
        $sessions = sessionsRead();
        $sessions[sessionKey($token)] = [
            'id'         => $user['id'],
            'email'      => $user['email'],
            'label'      => $label,
            'created_at' => time(),
            'last_seen'  => time(),
        ];
        storeWrite('sessions', $sessions);
    });
}

function sessionGet(string $token): ?array {
    $sessions = sessionsRead();
    $key = sessionKey($token);
    return isset($sessions[$key]) && is_array($sessions[$key]) ? $sessions[$key] : null;
}

function sessionTouch(string $token): void {
    $key = sessionKey($token);
    $sessions = sessionsRead();
    if (!isset($sessions[$key])) return;
    if (time() - (int) ($sessions[$key]['last_seen'] ?? 0) < 60) return;

    withLock(function () use ($key) {
        $sessions = sessionsRead();
        if (!isset($sessions[$key])) return;
        $sessions[$key]['last_seen'] = time();
        storeWrite('sessions', $sessions);
    });
}

function sessionDelete(string $token): void {
    $key = sessionKey($token);
    withLock(function () use ($key) {
        $sessions = sessionsRead();
        if (!isset($sessions[$key])) return;
        unset($sessions[$key]);
        storeWrite('sessions', $sessions);
    });
}

function sessionsOfUser(string $userId): array {
    $out = [];
    foreach (sessionsRead() as $key => $s) {
        if (is_array($s) && ($s['id'] ?? '') === $userId) $out[$key] = $s;
    }
    return $out;
}

function sessionsDeleteOthers(string $userId, string $keep): int {
    $keepKey = sessionKey($keep);
    return withLock(function () use ($userId, $keepKey) {
        $sessions = sessionsRead();
        $n = 0;
        foreach ($sessions as $key => $s) {
            if (is_array($s) && ($s['id'] ?? '') === $userId && !hash_equals($keepKey, (string) $key)) {
                unset($sessions[$key]);
                $n++;
            }
        }
        if ($n) storeWrite('sessions', $sessions);
        return $n;
    });
}

function attemptsCount(string $ip, int $since): int {
    $n = 0;
    foreach (storeRead('attempts') as $a) {
        if (!is_array($a) || (int) ($a['at'] ?? 0) < $since) continue;
        if (($a['ip'] ?? '') === $ip) $n++;
    }
    return $n;
}

function attemptAdd(string $ip, string $email, int $since): void {
    withLock(function () use ($ip, $email, $since) {
        $kept = [];
        foreach (storeRead('attempts') as $a) {
            if (is_array($a) && (int) ($a['at'] ?? 0) >= $since) $kept[] = $a;
        }
        $kept[] = ['ip' => $ip, 'email' => $email, 'at' => time()];
        storeWrite('attempts', array_slice($kept, -500));
    });
}

function attemptsClear(string $ip, string $email): void {
    withLock(function () use ($ip, $email) {
        $kept = [];
        foreach (storeRead('attempts') as $a) {
            if (!is_array($a)) continue;
            if (($a['kind'] ?? '') !== '') { $kept[] = $a; continue; }
            if (($a['ip'] ?? '') !== $ip && ($a['email'] ?? '') !== $email) $kept[] = $a;
        }
        storeWrite('attempts', $kept);
    });
}

function userCount(): int {
    return count(storeRead('users'));
}

function registerCount(string $ip, int $since): int {
    $n = 0;
    foreach (storeRead('registers') as $a) {
        if (!is_array($a) || (int) ($a['at'] ?? 0) < $since) continue;
        if (($a['ip'] ?? '') === $ip) $n++;
    }
    return $n;
}

function registerRecord(string $ip, int $since): void {
    withLock(function () use ($ip, $since) {
        $kept = [];
        foreach (storeRead('registers') as $a) {
            if (is_array($a) && (int) ($a['at'] ?? 0) >= $since) $kept[] = $a;
        }
        $kept[] = ['ip' => $ip, 'at' => time()];
        storeWrite('registers', array_slice($kept, -200));
    });
}

function passages($sp): array {
    if (!is_array($sp)) return [];
    $out = [];
    foreach (array_slice($sp, 0, 30) as $x) $out[] = max(1, min(360000, (int) $x));
    return $out;
}

function seances($s): array {
    if (!is_array($s)) return [];
    $out = [];
    foreach (array_slice(array_values($s), 0, 3) as $x) {
        if (!is_int($x) && !is_float($x) && !(is_string($x) && is_numeric($x))) continue;
        $out[] = (int) round(max(0.0, min(100000.0, (float) $x)));
    }
    return $out;
}

function ressenti($v): ?int {
    return is_int($v) && $v >= 0 && $v <= 10 ? $v : null;
}

function idCompet($v): string {
    $s = is_string($v) ? trim($v) : '';
    return preg_match('/^[A-Za-z0-9:_-]{1,64}$/', $s) ? $s : '';
}

function contexte($v): int {
    if (is_numeric($v) && (int) $v === 2) return 2;
    return !empty($v) ? 1 : 0;
}

function totalSeances(array $s): int {
    return min(100000, array_sum($s));
}

function syncMerge(string $userId, int $now, int $since, array $habits, array $entries, array $times = [], array $items = []): array {
    return withLock(function () use ($userId, $now, $since, $habits, $entries, $times, $items) {
        if (!sessionsOfUser($userId)) fail('Session expirée, reconnectez-vous.', 401, 'unauthorized');
        $name = 'user-' . $userId;
        $data = storeRead($name);
        $H = isset($data['habits']) && is_array($data['habits']) ? $data['habits'] : [];
        $E = isset($data['entries']) && is_array($data['entries']) ? $data['entries'] : [];
        $T = isset($data['times']) && is_array($data['times']) ? $data['times'] : [];
        $I = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
        $changed = false;

        foreach ($habits as $h) {
            if (!is_array($h)) continue;
            $id = trim((string) ($h['id'] ?? ''));
            if ($id === '' || strlen($id) > 64) continue;

            $cu = max(0, (int) ($h['u'] ?? 0));
            if (isset($H[$id]) && $cu < (int) ($H[$id]['cu'] ?? 0)) continue;

            $H[$id] = [
                'name' => mb_substr((string) ($h['name'] ?? ''), 0, 120),
                'goal' => max(1, min(7, (int) ($h['goal'] ?? 5))),
                'dist' => !empty($h['dist']) ? 1 : 0,
                'pos'  => max(0, min(9999, (int) ($h['pos'] ?? 0))),
                'del'  => !empty($h['del']) ? 1 : 0,
                'cu'   => $cu,
                'ua'   => $now,
            ];
            $changed = true;
        }

        foreach ($entries as $e) {
            if (!is_array($e)) continue;
            $hid = trim((string) ($e['h'] ?? ''));
            $day = trim((string) ($e['d'] ?? ''));
            if ($hid === '' || strlen($hid) > 64) continue;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) continue;

            $k  = $hid . '|' . $day;
            $cu = max(0, (int) ($e['u'] ?? 0));
            if (isset($E[$k]) && $cu < (int) ($E[$k]['cu'] ?? 0)) continue;

            $m = max(0, min(100000, (int) ($e['m'] ?? 0)));
            if (array_key_exists('s', $e)) {
                $s = seances($e['s']);
            } else {
                $s = isset($E[$k]['s']) ? seances($E[$k]['s']) : [];
                if (totalSeances($s) !== $m) $s = [];
            }
            if (count($s) > 1 && empty($e['del'])) $m = totalSeances($s); else $s = [];

            $r = array_key_exists('r', $e) ? ressenti($e['r']) : ressenti($E[$k]['r'] ?? null);
            if (empty($e['done']) || !empty($e['del'])) $r = null;

            $E[$k] = [
                'done' => !empty($e['done']) ? 1 : 0,
                'note' => mb_substr((string) ($e['note'] ?? ''), 0, 2000),
                'm'    => $m,
                's'    => $s,
                'r'    => $r,
                'del'  => !empty($e['del']) ? 1 : 0,
                'cu'   => $cu,
                'ua'   => $now,
            ];
            $changed = true;
        }

        foreach ($times as $t) {
            if (!is_array($t)) continue;
            $id = trim((string) ($t['id'] ?? ''));
            if ($id === '' || strlen($id) > 64) continue;
            $del = !empty($t['del']) ? 1 : 0;
            $ev  = (string) ($t['ev'] ?? '');
            $day = (string) ($t['d'] ?? '');
            if (!$del && (!preg_match('/^[a-z0-9-]{1,20}$/', $ev) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day))) continue;

            $cu = max(0, (int) ($t['u'] ?? 0));
            if (isset($T[$id]) && $cu < (int) ($T[$id]['cu'] ?? 0)) continue;

            $cid = array_key_exists('cid', $t) ? idCompet($t['cid']) : idCompet($T[$id]['cid'] ?? '');

            $T[$id] = $del ? ['del' => 1, 'cu' => $cu, 'ua' => $now] : [
                'ev'   => $ev,
                'pool' => ((int) ($t['pool'] ?? 25)) === 50 ? 50 : 25,
                't'    => max(1, min(360000, (int) ($t['t'] ?? 0))),
                'd'    => $day,
                'comp' => contexte($t['comp'] ?? 0),
                'lieu' => mb_substr((string) ($t['lieu'] ?? ''), 0, 120),
                'sp'   => passages($t['sp'] ?? []),
                'cid'  => $cid,
                'del'  => 0,
                'cu'   => $cu,
                'ua'   => $now,
            ];
            $changed = true;
        }

        foreach ($items as $it) {
            if (!is_array($it)) continue;
            $id = trim((string) ($it['id'] ?? ''));
            if ($id === '' || strlen($id) > 64) continue;
            $del  = !empty($it['del']) ? 1 : 0;
            $kind = (string) ($it['k'] ?? '');
            $json = (string) ($it['data'] ?? '');
            if (!$del && (!preg_match('/^[a-z]{1,12}$/', $kind) || strlen($json) > 4000 || !is_array(json_decode($json, true)))) continue;

            $cu = max(0, (int) ($it['u'] ?? 0));
            if (isset($I[$id]) && $cu < (int) ($I[$id]['cu'] ?? 0)) continue;

            $I[$id] = $del ? ['del' => 1, 'cu' => $cu, 'ua' => $now]
                : ['k' => $kind, 'data' => $json, 'del' => 0, 'cu' => $cu, 'ua' => $now];
            $changed = true;
        }

        if ($changed) {
            storeWrite($name, ['habits' => $H, 'entries' => $E, 'times' => $T, 'items' => $I]);
        }

        return exporter($H, $E, $T, $I, $since);
    });
}

function exporter(array $H, array $E, array $T, array $I, int $since): array {
    $outH = [];
    foreach ($H as $id => $h) {
        if ((int) ($h['ua'] ?? 0) <= $since) continue;
        $outH[] = [
            'id'   => (string) $id,
            'name' => (string) ($h['name'] ?? ''),
            'goal' => (int) ($h['goal'] ?? 5),
            'dist' => (int) ($h['dist'] ?? 0),
            'pos'  => (int) ($h['pos'] ?? 0),
            'del'  => (int) ($h['del'] ?? 0),
            'u'    => (int) ($h['cu'] ?? 0),
        ];
    }
    usort($outH, fn($a, $b) => ($a['pos'] <=> $b['pos']) ?: strcmp($a['id'], $b['id']));

    $outE = [];
    foreach ($E as $k => $e) {
        if ((int) ($e['ua'] ?? 0) <= $since) continue;
        $sep = strrpos((string) $k, '|');
        if ($sep === false) continue;
        $outE[] = [
            'h'    => substr((string) $k, 0, $sep),
            'd'    => substr((string) $k, $sep + 1),
            'done' => (int) ($e['done'] ?? 0),
            'note' => (string) ($e['note'] ?? ''),
            'm'    => (int) ($e['m'] ?? 0),
            's'    => seances($e['s'] ?? []),
            'r'    => ressenti($e['r'] ?? null),
            'del'  => (int) ($e['del'] ?? 0),
            'u'    => (int) ($e['cu'] ?? 0),
        ];
    }
    usort($outE, fn($a, $b) => strcmp($a['d'], $b['d']));

    $outT = [];
    foreach ($T as $id => $t) {
        if ((int) ($t['ua'] ?? 0) <= $since) continue;
        $outT[] = [
            'id'   => (string) $id,
            'ev'   => (string) ($t['ev'] ?? ''),
            'pool' => (int) ($t['pool'] ?? 25),
            't'    => (int) ($t['t'] ?? 0),
            'd'    => (string) ($t['d'] ?? ''),
            'comp' => contexte($t['comp'] ?? 0),
            'lieu' => (string) ($t['lieu'] ?? ''),
            'sp'   => passages($t['sp'] ?? []),
            'cid'  => idCompet($t['cid'] ?? ''),
            'del'  => (int) ($t['del'] ?? 0),
            'u'    => (int) ($t['cu'] ?? 0),
        ];
    }

    $outI = [];
    foreach ($I as $id => $it) {
        if ((int) ($it['ua'] ?? 0) <= $since) continue;
        $outI[] = [
            'id'   => (string) $id,
            'k'    => (string) ($it['k'] ?? ''),
            'data' => (string) ($it['data'] ?? ''),
            'del'  => (int) ($it['del'] ?? 0),
            'u'    => (int) ($it['cu'] ?? 0),
        ];
    }

    return ['habits' => $outH, 'entries' => $outE, 'times' => $outT, 'items' => $outI];
}

function nomAffiche(array $data): string {
    $it = $data['items']['coach'] ?? null;
    if (!is_array($it) || !empty($it['del']) || ($it['k'] ?? '') !== 'coach') return '';
    $d = json_decode((string) ($it['data'] ?? ''), true);
    return is_array($d) ? trim(mb_substr((string) ($d['nom'] ?? ''), 0, 60)) : '';
}

function nageurs(): array {
    $lundi = date('Y-m-d', strtotime('monday this week'));
    $out = [];
    foreach (storeRead('users') as $email => $u) {
        $id = (string) ($u['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{1,64}$/', $id) || estCoach((string) $email)) continue;
        $data = storeRead('user-' . $id);
        $nom = nomAffiche($data);
        $H = is_array($data['habits'] ?? null) ? $data['habits'] : [];
        $m = 0;
        $vu = 0;
        $r = null;
        $rd = '';
        foreach (['habits', 'entries', 'times', 'items'] as $c) {
            foreach ((is_array($data[$c] ?? null) ? $data[$c] : []) as $x) $vu = max($vu, (int) ($x['ua'] ?? 0));
        }
        foreach ((is_array($data['entries'] ?? null) ? $data['entries'] : []) as $k => $e) {
            $sep = strrpos((string) $k, '|');
            if ($sep === false || !empty($e['del'])) continue;
            $hid = substr((string) $k, 0, $sep);
            $day = substr((string) $k, $sep + 1);
            if (empty($H[$hid]['dist']) || !empty($H[$hid]['del'])) continue;
            if ($day >= $lundi) $m += (int) ($e['m'] ?? 0);
            if ($day > $rd && ressenti($e['r'] ?? null) !== null) { $r = $e['r']; $rd = $day; }
        }
        $out[] = ['id' => $id, 'nom' => $nom !== '' ? $nom : (string) $email, 'm' => $m, 'vu' => $vu, 'r' => $r, 'rd' => $rd];
    }
    usort($out, fn($a, $b) => strcasecmp($a['nom'], $b['nom']));
    return $out;
}

function carnetNageur(string $id): ?array {
    if (!preg_match('/^[a-f0-9]{1,64}$/', $id)) return null;
    $connu = false;
    foreach (storeRead('users') as $email => $u) {
        if (($u['id'] ?? '') === $id) { $connu = !estCoach((string) $email); break; }
    }
    if (!$connu) return null;
    $data = storeRead('user-' . $id);
    $c = fn($k) => is_array($data[$k] ?? null) ? $data[$k] : [];
    return exporter($c('habits'), $c('entries'), $c('times'), $c('items'), 0);
}
