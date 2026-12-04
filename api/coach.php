<?php
declare(strict_types=1);
require __DIR__ . '/_core.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fail('Méthode non autorisée.', 405, 'method');
}

$user = requireUser();
if (!estCoach($user['email'])) fail('Réservé au compte du coach.', 403, 'not_coach');

$in     = body();
$action = isset($in['action']) && is_string($in['action']) ? $in['action'] : '';

if ($action === 'liste') {
    jsonOut(['ok' => true, 'nageurs' => nageurs(), 'now' => nowMs()]);
}

if ($action === 'carnet') {
    $carnet = carnetNageur(is_string($in['id'] ?? null) ? $in['id'] : '');
    if ($carnet === null) fail('Ce compte n\'existe plus.', 404, 'not_found');
    jsonOut(['ok' => true, 'api' => 3, 'now' => nowMs()] + $carnet);
}

fail('Action inconnue.', 400, 'bad_action');
