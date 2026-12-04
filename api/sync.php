<?php
declare(strict_types=1);
require __DIR__ . '/_core.php';

const TRAK_MAX_PUSH = 10000;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fail('Méthode non autorisée.', 405, 'method');
}

$user = requireUser();
$in   = body();

$since = isset($in['since']) ? (int) $in['since'] : 0;
if ($since < 0) $since = 0;

$pushHabits  = is_array($in['habits'] ?? null) ? $in['habits'] : [];
$pushEntries = is_array($in['entries'] ?? null) ? $in['entries'] : [];
$pushTimes   = is_array($in['times'] ?? null) ? $in['times'] : [];
$pushItems   = is_array($in['items'] ?? null) ? $in['items'] : [];

if (count($pushHabits) > TRAK_MAX_PUSH || count($pushEntries) > TRAK_MAX_PUSH || count($pushTimes) > TRAK_MAX_PUSH || count($pushItems) > TRAK_MAX_PUSH) {
    fail('Trop de modifications en une fois.', 413, 'too_large');
}

$now = nowMs();
$out = syncMerge($user['id'], $now, $since, $pushHabits, $pushEntries, $pushTimes, $pushItems);

jsonOut([
    'ok'      => true,
    'now'     => $now,
    'first'   => $since === 0,
    'api'     => 3,
    'coach'   => estCoach($user['email']),
    'habits'  => $out['habits'],
    'entries' => $out['entries'],
    'times'   => $out['times'],
    'items'   => $out['items'],
]);
