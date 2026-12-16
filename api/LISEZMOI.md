# API Trak, comptes et synchronisation

Backend minimal en PHP : un compte, plusieurs appareils, les mêmes données partout.
**Aucune base de données**, les données vivent dans des fichiers JSON, sous `api/data/`.

## Fichiers

| Fichier | Rôle |
| --- | --- |
| `store.php` | Le stockage : fichiers, verrou, arbitrage des conflits. |
| `_core.php` | Réponses JSON, vérification du jeton. Pas appelé directement. |
| `auth.php` | Inscription, connexion, déconnexion, mot de passe, liste des appareils, suppression du compte. |
| `sync.php` | Envoi et réception des habitudes et des jours cochés, en un aller-retour. |
| `coach.php` | Pour le compte du coach : liste des nageurs, lecture d'un carnet. |
| `config.php` | Facultatif, hors de git : adresses des comptes coach (`TRAK_COACHS`). |
| `.htaccess` | Rétablit l'en-tête `Authorization` que certains Apache suppriment. |
| `test.php` | Vérifie que l'hébergement est compatible. **À supprimer après vérification.** |
| `data/` | Créé automatiquement. Contient les comptes et les données. |

## Mise en ligne

1. Déposer `trak.html` et le dossier `api/` sur l'hébergement, `api/` **à côté** de `trak.html`.
2. Ouvrir `…/api/test.php` : tout doit être « OK ».
3. Supprimer `test.php`.
4. Ouvrir `trak.html`, cliquer **Se connecter** puis **En créer un**.

Prérequis : PHP 64 bits (7.4 ou plus) et un dossier `api/` accessible en écriture.
Rien d'autre, pas de base, pas d'identifiants à saisir.

Le formulaire ne demande qu'une adresse e-mail et un mot de passe : l'application
trouve `api/` toute seule dès lors qu'elle est servie en HTTP. Pour ouvrir
`trak.html` depuis le disque (`file://`) tout en synchronisant, remplir la constante
`SERVER_URL` en haut du script de la page, et passer `TRAK_ALLOW_FILE_ORIGIN` à `true`
dans `api/_core.php`.

## Le stockage

```
data/
├── .htaccess          refus d'accès web
├── .lock              verrou
├── users.php          adresse e-mail -> identifiant, empreinte du mot de passe
├── sessions.php       empreinte sha256 du jeton -> appareil (jamais le jeton lui-même)
├── attempts.php       tentatives de connexion ratées (anti-force brute)
└── user-<id>.php      les habitudes, les jours cochés (et mètres nagés) et les chronos d'un compte
```

Trois précautions, parce que ces fichiers sont dans l'arborescence web :

- Chaque fichier commence par `<?php exit; ?>` : même servi directement, il ne
  produit rien. C'est la protection qui compte, celle qui ne dépend d'aucun réglage.
- `data/.htaccess` refuse l'accès (Apache). Sur Nginx, ajouter soi-même une règle
  refusant `/api/data/`.
- Les écritures passent par un fichier temporaire puis un `rename`, qui est atomique :
  pas de fichier à moitié écrit si le serveur coupe au mauvais moment.

Un verrou unique (`flock` sur `data/.lock`) sérialise tous les accès. Deux appareils
qui synchronisent à la même seconde attendent l'un l'autre au lieu de s'écraser.

### Pourquoi des fichiers plutôt qu'une base

L'hébergement n'a pas SQLite, et MySQL demande un accès au panneau d'administration
dont l'utilisateur ne dispose pas. À cette échelle, un compte, deux ou trois
appareils, quelques milliers de petites lignes, un fichier JSON par compte relu en
entier à chaque synchro reste largement en dessous du millième de seconde.

Ce qui ferait changer d'avis : plusieurs dizaines de comptes actifs simultanément
(le verrou global deviendrait un goulot), ou des années de données par compte (le
fichier serait relu en entier à chaque fois). L'API et le client n'auraient pas à
bouger : seul `store.php` serait à réécrire.

## Comment la synchronisation fonctionne

Chaque valeur, une habitude, une case cochée d'un jour, porte l'horodatage de
l'appareil qui l'a écrite (`u`, en millisecondes). Le serveur garde la valeur dont
l'horodatage est le plus récent, habitude par habitude et jour par jour : deux
appareils ne s'écrasent donc jamais entièrement, seule la case réellement en conflit
est arbitrée.

Le serveur note aussi, avec sa propre horloge, la date de chaque écriture (`ua`).
C'est ce repère (`now`, renvoyé à chaque synchro et à repasser en `since`) qui sert à
savoir ce qui est nouveau pour un appareil donné, l'horloge du serveur étant la
seule identique pour tout le monde.

Les suppressions laissent une trace (`del: 1`) au lieu de disparaître, sinon un
appareil pas encore au courant réinstallerait l'habitude supprimée à la synchro
suivante.

L'application reste utilisable hors ligne : les modifications s'empilent dans le
navigateur et partent à la reconnexion, au retour sur l'onglet, ou dans la minute.

## Protocole

Tous les appels sont en `POST`, corps et réponse en JSON. Le jeton se transmet dans
l'en-tête `Authorization: Bearer <jeton>` **et** dans le champ `token` du corps —
beaucoup d'hébergements Apache suppriment cet en-tête avant PHP, et c'était le cas
ici. Le `.htaccess` corrige la cause, le champ dans le corps couvre le reste.

```
POST auth.php   {"action":"register","email":"…","password":"…"}   -> {"ok":true,"token":"…"}
POST auth.php   {"action":"login","email":"…","password":"…"}      -> {"ok":true,"token":"…"}
POST auth.php   {"action":"logout"|"me"|"devices"|"revoke_others"}
POST auth.php   {"action":"password","current":"…","password":"…"}
POST auth.php   {"action":"delete","password":"…"}                 -> {"ok":true}
POST sync.php   {"since":0,"habits":[…],"entries":[…]}             -> {"ok":true,"now":…,"habits":[…],"entries":[…]}
```

En cas d'échec : `{"ok":false,"code":"…","error":"message lisible"}` avec un statut
HTTP cohérent. Le code `unauthorized` déconnecte l'appareil côté application.

## Sécurité

- Mots de passe hachés avec `password_hash` (bcrypt), jamais stockés en clair.
- Jetons de session de 256 bits, valables un an, révocables depuis le panneau Compte. Le serveur n'en garde que l'empreinte (sha256, clé `h:<empreinte>`) : une fuite de `sessions.php` ne donne aucune session utilisable. Les sessions créées avant ce changement (jeton en clair) sont converties toutes ensemble à la première lecture, sans déconnecter personne.
- Connexion limitée à 20 tentatives ratées par quart d'heure et par IP (pas par adresse e-mail : un tiers ne peut pas verrouiller un compte à distance). Inscriptions : 3 par heure et par IP, comptées à part dans `registers.php`.
- Le message d'erreur de connexion ne distingue pas « compte inconnu » de « mauvais mot de passe ».
- Changer son mot de passe déconnecte les autres appareils.
- Nouveaux mots de passe (inscription, changement) : 15 caractères au moins, comme le recommande le NIST (SP 800-63B-4, 2025). Refusés aussi : les mots de passe les plus courants des fuites de données, un seul caractère répété, l'adresse e-mail. Aucune règle de composition imposée (majuscule, chiffre…). Un compte créé avec l'ancienne règle de 8 caractères se connecte toujours.
- CORS : l'API ne répond qu'à la page Trak servie par le même site. Toute autre origine reçoit `403` (`code: origin`) avant toute action, ce qui empêche un site tiers de tester des mots de passe ou de créer des comptes depuis le navigateur de ses visiteurs. Pour synchroniser `trak.html` ouvert depuis le disque (`file://` + `SERVER_URL`), passer `TRAK_ALLOW_FILE_ORIGIN` à `true` dans `_core.php` (à éviter en production : l'origine `null` est aussi celle d'une iframe sandbox de n'importe quel site).
- En-têtes de sécurité : `.htaccess` à la racine de Trak (CSP, `Cross-Origin-Opener-Policy`). La page ne peut charger des ressources et ne peut se connecter qu'au site lui-même.

**Sans HTTPS, le mot de passe circule en clair sur le réseau.** Un certificat sur le
domaine est le vrai correctif ; en attendant, utilisez un mot de passe qui ne sert
nulle part ailleurs.

Il n'y a pas de récupération de mot de passe par e-mail : un mot de passe perdu se
répare dans `data/users.php`, pas depuis l'application.

## Natation (2026-11-07)

`sync.php` transporte trois listes : `habits` (avec `dist` = 1 si l'habitude compte les
mètres), `entries` (avec `m`, les mètres nagés ce jour-là) et `times`, les chronos :
`{ id, ev: "100-pap", pool: 25|50, t: centièmes, d: "AAAA-MM-JJ", comp: 0|1, lieu, del, u }`.
Même arbitrage que le reste : le `u` le plus récent gagne, chrono par chrono.
Un client à jour face à une ancienne API (sans `times` dans la réponse) garde ses
chronos en file d'envoi au lieu de les croire envoyés.

## Objectifs, compétitions, passages (2026-11-07, 2e série)

- `times[].sp` : temps de passage cumulés (centièmes), 30 au plus.
- `items` : collection générique `{ id, k, data, del, u }`. `k` = `obj` (objectif d'une
  épreuve dans un bassin, id `obj:<épreuve>:<bassin>`, data `{"t":6500}`) ou `comp`
  (compétition : nom, date, lieu, bassin, épreuves engagées). Le serveur ne lit pas
  `data` : il exige du JSON de 4 000 octets au plus et arbitre par `u`, comme le reste.

## Plusieurs séances le même jour (2026-11-16)

- `entries[].s` : mètres de chaque séance quand il y en a deux ou trois ce jour-là
  (`"m":3500,"s":[2000,1500]`), `[]` sinon. `m` reste le total, le seul champ que lisent
  les anciens clients. Le serveur garde 3 séances au plus (0 à 100 000 m chacune) et
  recalcule `m` à partir de `s`.
- Un ancien client n'envoie pas `s` : si son `m` est égal au total des séances connues,
  elles sont gardées ; sinon (il a changé le total) elles sont oubliées.
- La réponse de `sync.php` porte `"api":2`. Un client à jour qui ne la voit pas (ancienne
  API) garde ses séances en local et les renvoie dès que l'API les accepte.

## Ressenti de la séance (2026-12-16)

- `entries[].r` : ressenti du jour, entier de 0 (très simple) à 10 (très, très dur), ou
  `null` s'il n'est pas noté. Un par jour, seulement sur une séance cochée : décocher l'efface.
- Un ancien client n'envoie pas `r` : la valeur déjà connue est gardée. Les journées d'avant
  n'ont pas `r` et ne sont pas réécrites.

## Relais, compétition d'un chrono, temps limites (2026-11-16)

- `times[].comp` vaut 0 (entraînement), 1 (compétition) ou **2 (relais, départ lancé)**.
  Un relais reste dans l'historique mais ne compte ni pour le record ni pour l'objectif.
- `times[].cid` : identifiant de la compétition (item `comp`) où le temps a été nagé, ou `""`.
  Le serveur le nettoie (64 caractères `A-Z a-z 0-9 : _ -` au plus, sinon vide). Un ancien
  client ne l'envoie pas : le `cid` déjà connu pour ce temps est gardé.
- Compétitions (`items`, `k` = `comp`) : `data.lim` = temps limites facultatifs par épreuve
  (`{"100-pap":6600}`), `data.fermee` = 1 quand le rappel « Entrez vos temps » a été masqué.
  Rien à changer côté serveur : `data` reste opaque.
- La réponse de `sync.php` porte `"api":3`. Un client à jour face à une API plus ancienne
  (qui renvoie un relais comme une compétition et perd `cid`) garde ces deux champs en local
  (marque `tx`, jamais envoyée) et renvoie ces temps dès que l'API les accepte.
- Un ancien client lit un relais (`comp` 2) comme une compétition : chez lui, ce temps
  compte encore pour le record.

## Suppression du compte (2026-11-16)

- `auth.php` action `delete` : exige le jeton **et** le mot de passe actuel (un jeton volé
  ne suffit pas ; un mauvais mot de passe compte comme un échec de connexion, même limite
  de 20 par quart d'heure et par IP). Réponse `{"ok":true}`.
- Sous le verrou, `userDelete()` (store.php) efface d'abord `data/user-<id>.php`, puis
  l'utilisateur dans `users.php`, toutes ses sessions et les tentatives ratées notées à son
  adresse. Si le fichier de données ne peut pas être effacé, rien d'autre ne bouge.
- `syncMerge()` revérifie sous le verrou qu'une session existe encore pour ce compte : une
  synchro partie juste avant la suppression ne recrée pas le fichier (réponse `unauthorized`).
- Les autres appareils reçoivent `unauthorized` à leur synchro suivante et se déconnectent.
  Les données gardées dans les navigateurs ne sont pas touchées.
- Un ancien client ne connaît pas cette action : rien ne change pour lui.

## Compte du coach (2026-12-03)

- Choix de Pierre : le coach voit **tous** les comptes, sans accord à cocher (Trak sert au
  groupe d'entraînement). C'est dit à l'inscription et dans les mentions légales ; pour ne
  plus être visible, on supprime son compte.
- Le nom montré au coach est un élément synchronisé comme les autres : `items["coach"]`,
  `k = "coach"`, `data = {"nom": "..."}`, réglé dans les Réglages. Sans nom, le coach voit
  l'adresse e-mail.
- Le coach est un compte ordinaire dont l'adresse figure dans `TRAK_COACHS`, défini dans
  `config.php` (facultatif, hors de git : l'adresse ne part jamais sur GitHub). Il crée
  lui-même son compte et son mot de passe. `sync.php` renvoie `coach: true` pour lui.
- `coach.php`, réservé à ce compte (sinon 403 `not_coach`) :
  - `liste` : tous les comptes sauf ceux des coachs, `{id, nom, m, vu, r, rd}` (mètres nagés
    depuis lundi, dernière modification, dernier ressenti et son jour).
  - `carnet` + `id` : le carnet complet au format de `sync.php` (`exporter()`, partagé avec
    `syncMerge()`), ou 404 `not_found`.
- Côté page, le carnet s'ouvre dans le mode « essai » du guide : rien n'est enregistré
  sur l'appareil du coach ni renvoyé au serveur, et sa propre synchro reprend en sortant.
- `TRAK_MAX_ACCOUNTS` passe à 50 et la limite d'inscriptions à 10 par heure et par IP,
  pour qu'un groupe puisse s'inscrire depuis le même Wi-Fi.

## Hors ligne

`sw.js` (service worker) et `manifest.json` rendent Trak installable et utilisable
sans réseau : la page est servie réseau d'abord (4 s), sinon depuis le cache ; polices
et icônes depuis le cache. L'API n'est jamais mise en cache. **Changer `VERSION` dans
`sw.js` dès qu'une police ou une icône change.**
