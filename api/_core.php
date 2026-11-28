<?php
// Trak - noyau commun de l'API : reponses JSON, authentification.
// Le stockage lui-meme est dans store.php (fichiers, sans base de donnees).
declare(strict_types=1);

mb_internal_encoding('UTF-8');

const TRAK_TOKEN_TTL    = 60 * 60 * 24 * 365; // 1 an
// 15 caracteres pour un mot de passe seul (NIST SP 800-63B-4, 2025). Ne s'applique qu'aux
// nouveaux mots de passe (inscription, changement) : un compte cree avec l'ancienne regle
// (8 caracteres) se connecte toujours.
const TRAK_MIN_PASSWORD = 15;

// Nombre maximum de comptes sur ce serveur. Une fois vos comptes crees, mettez
// cette valeur au nombre exact de comptes existants : les inscriptions sont
// alors fermees, et personne ne peut plus en creer.
const TRAK_MAX_ACCOUNTS = 15;

// Mettre a true seulement pour synchroniser trak.html ouvert depuis le disque (file://,
// avec SERVER_URL). L'origine "null" est aussi celle d'une iframe sandbox posee par
// n'importe quel site : l'autoriser rouvre l'API aux pages tierces.
const TRAK_ALLOW_FILE_ORIGIN = false;

// --- CORS -------------------------------------------------------------------
// Seule la page Trak servie par ce meme site peut appeler l'API depuis un navigateur.
// Toute autre origine est refusee avant d'executer quoi que ce soit : un site tiers ne
// peut ni tester des mots de passe depuis le navigateur de ses visiteurs, ni creer des
// comptes, ni lire une reponse de l'API.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $secure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || ($_SERVER['REQUEST_SCHEME'] ?? '') === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $self = ($secure ? 'https://' : 'http://') . strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $allowed = strtolower($origin) === $self || ($origin === 'null' && TRAK_ALLOW_FILE_ORIGIN);
    if (!$allowed) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'code' => 'origin', 'error' => 'Origine non autorisée.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Max-Age: 86400');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// --- Reponses ---------------------------------------------------------------
function jsonOut(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400, string $code = 'error'): void {
    jsonOut(['ok' => false, 'code' => $code, 'error' => $message], $status);
}

function body(): array {
    static $cache = null;
    if (is_array($cache)) return $cache;
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return $cache = [];
    $data = json_decode($raw, true);
    return $cache = (is_array($data) ? $data : []);
}

function nowMs(): int {
    return (int) round(microtime(true) * 1000);
}

// Les horodatages sont en millisecondes : ils depassent la capacite d'un entier
// 32 bits et seraient tronques, faussant l'arbitrage des conflits.
if (PHP_INT_SIZE < 8) {
    fail('PHP 32 bits non supporté : la synchronisation exige des entiers 64 bits.', 500, 'php32');
}

// Refuse l'API en http : un mot de passe y circulerait en clair. La redirection
// https du .htaccess racine ne s'applique pas ici (api/.htaccess a son propre
// RewriteEngine), et rediriger un POST lui ferait perdre son corps.
// 127.0.0.1 reste permis pour tester en local.
$https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || ($_SERVER['REQUEST_SCHEME'] ?? '') === 'https'
    || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
if (!$https && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    fail('Connexion non chiffrée refusée : utilisez https.', 403, 'https_required');
}

require __DIR__ . '/store.php';

// --- Authentification -------------------------------------------------------
function bearerToken(): string {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) { $header = (string) $v; break; }
        }
    }
    if (preg_match('/Bearer\s+([A-Za-z0-9._-]+)/i', $header, $m)) return $m[1];

    // Repli : beaucoup d'hebergements Apache ne transmettent pas l'en-tete
    // Authorization a PHP. L'application envoie donc aussi le jeton dans le corps.
    $fromBody = body()['token'] ?? '';
    return is_string($fromBody) ? $fromBody : '';
}

// Mots de passe refuses meme s'ils sont assez longs : les plus courants dans les fuites
// de donnees, les suites de touches, un seul caractere repete, ou l'adresse e-mail.
// (NIST SP 800-63B-4 : comparer le mot de passe entier a une liste de mots de passe compromis.)
const TRAK_COMMON_PASSWORDS = [
    '123456789012345', '1234567890123456', '12345678901234567890', '098765432109876',
    'azertyuiopqsdfghjklm', 'azertyuiopqsdfg', 'qwertyuiopasdfghjkl', 'qwertyuiopasdfg',
    'qwertyuiop123456', 'azertyuiop123456', '1q2w3e4r5t6y7u8i', '1qaz2wsx3edc4rfv',
    'passwordpassword', 'password12345678', 'password1234567', 'motdepassemotdepasse',
    'motdepasse12345', 'motdepasse123456', 'iloveyouiloveyou', 'jetaimejetaime123',
    'abcdefghijklmnop', 'abcdefghijklmno', 'abcdefghijklmnopqrstuvwxyz', 'trustno1trustno1',
];

function passwordProblem(string $password, string $email): ?string {
    if (mb_strlen($password) < TRAK_MIN_PASSWORD) {
        return 'Le mot de passe doit faire au moins ' . TRAK_MIN_PASSWORD . ' caractères.';
    }
    $p = mb_strtolower($password);
    $local = mb_strtolower((string) strstr($email, '@', true));
    if (in_array($p, TRAK_COMMON_PASSWORDS, true)
        || count(array_unique(mb_str_split($p))) <= 2
        || $p === mb_strtolower($email)
        || ($local !== '' && mb_strlen($local) >= 4 && strpos($p, $local) !== false && mb_strlen($p) - mb_strlen($local) < 6)) {
        return 'Ce mot de passe est trop facile à deviner. Choisissez une phrase propre à vous.';
    }
    return null;
}

function newToken(): string {
    return bin2hex(random_bytes(32));
}

/** @return array{id:string,email:string,token:string} */
function requireUser(): array {
    $token = bearerToken();
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        fail('Non connecté.', 401, 'unauthorized');
    }

    $session = sessionGet($token);
    if (!$session) fail('Session expirée, reconnectez-vous.', 401, 'unauthorized');

    if (time() - (int) ($session['created_at'] ?? 0) > TRAK_TOKEN_TTL) {
        sessionDelete($token);
        fail('Session expirée, reconnectez-vous.', 401, 'unauthorized');
    }

    sessionTouch($token);

    return [
        'id'    => (string) ($session['id'] ?? ''),
        'email' => (string) ($session['email'] ?? ''),
        'token' => $token,
    ];
}

function clientIp(): string {
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function deviceLabel(): string {
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    foreach ([
        'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android',
        'Macintosh' => 'Mac', 'Windows' => 'Windows', 'Linux' => 'Linux',
    ] as $needle => $label) {
        if (stripos($ua, $needle) !== false) return $label;
    }
    return 'Appareil';
}
