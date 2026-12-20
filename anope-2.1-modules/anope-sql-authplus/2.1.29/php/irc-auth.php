<?php
/*
 * irc-auth.php — webhook d'authentification pour le module Anope sql_authplus
 * Version 1.2.0
 *
 * Le champ "password" peut contenir soit le vrai mot de passe, soit une clé
 * de connexion générée par le site (voir irc-token-lib.php).
 *
 * Anope envoie un POST JSON à chaque IDENTIFY ou SASL PLAIN :
 *   {
 *     "source":   "identify" | "sasl" | "other",
 *     "module":   "ns_identify" | "ns_sasl_plain" | ...,
 *     "account":  "bob",           "password": "...",
 *     "ip":       "1.2.3.4",       "uid":      "001AAAAAB",
 *     "nick":     "bob" | null,    "ident":    "~bob" | null,
 *     "host":     "..." | null,    "realname": "..." | null,
 *     "server":   "..." | null,    "certfp":   "..." | null,
 *     "webirc":   true|false|null, "tls":      true|false|null
 *   }
 *   (null = inconnu ; en SASL, nick/ident/realname/webirc/tls ne sont connus
 *   qu'avec le module UnrealIRCd sasl-userinfo, host et server sont null)
 *
 * Réponses :
 *   404 + null           compte inconnu, mauvais mot de passe ou clé invalide
 *   200 + {...}          compte accepté ; chaque champ est lu par Anope comme
 *                        une colonne SQL (email, vhost, irc, confirmed...)
 *                        et les blocs require{} de la conf s'appliquent
 *   200 + {"deny": "x"}  mot de passe correct mais connexion refusée,
 *                        "x" est envoyé à l'utilisateur par NickServ
 *   403 / 500            erreur : Anope refuse la connexion (msg_error)
 *
 * Ne JAMAIS renvoyer d'informations sur le compte si le mot de passe est faux.
 */

declare(strict_types=1);

require __DIR__ . '/irc-token-lib.php';   // IRC_TOKEN_SECRET se règle dans ce fichier

// ---- Configuration ---------------------------------------------------------

const ANOPE_SECRET = 'change-moi-chaine-longue-et-aleatoire'; // = webhook_secret
const ALLOWED_IPS  = ['127.0.0.1', '::1'];  // IP du serveur Anope ([] = pas de filtre)

const DB_DSN  = 'mysql:host=localhost;dbname=site;charset=utf8mb4';
const DB_USER = 'irc_auth';   // SELECT sur compte ; SELECT/INSERT/DELETE sur irc_tokens_used
const DB_PASS = '';

// Sels de l'ancien calcul MD5 (colonne md5_ok de la requête SQL d'origine).
const SALT_1 = 'TON_SEL_1';
const SALT_2 = 'TON_SEL_2';

// ---- Helpers ---------------------------------------------------------------

function reply(int $status, $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Même logique que les blocs password{} de la conf SQL d'origine, plus
 *  password_hash() (bcrypt/argon2) si le site l'utilise. */
function password_ok(array $row, string $typed): bool
{
    $stored = (string)($row['password'] ?? '');

    // Hash moderne : $2y$..., $argon2id$...
    if ($stored !== '' && password_get_info($stored)['algo'] !== null) {
        return password_verify($typed, $stored);
    }
    // password { field = "password"; hash = "plain" }
    if ($stored !== '' && hash_equals($stored, $typed)) {
        return true;
    }
    // password { field = "passWithMd5"; hash = "plain" }
    $md5col = (string)($row['passWithMd5'] ?? '');
    if ($md5col !== '' && hash_equals($md5col, $typed)) {
        return true;
    }
    // password { field = "md5_ok"; hash = "flag" }
    if ($stored !== '' && hash_equals(md5(SALT_1 . strtolower($stored)), md5(SALT_2 . strtolower($typed)))) {
        return true;
    }
    return false;
}

// ---- Contrôles d'accès -----------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply(405, null);
}
if (ALLOWED_IPS && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ALLOWED_IPS, true)) {
    reply(403, null);
}
if (!hash_equals(ANOPE_SECRET, (string)($_SERVER['HTTP_X_ANOPE_SECRET'] ?? ''))) {
    reply(403, null);
}

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in) || !is_string($in['account'] ?? null) || !is_string($in['password'] ?? null)) {
    reply(400, null);
}

$account  = $in['account'];
$password = $in['password'];
$source   = (string)($in['source'] ?? 'other');
$ident    = $in['ident'] ?? null;          // null = inconnu
$webirc   = $in['webirc'] ?? null;

if ($account === '' || $password === '' || strlen($account) > 64) {
    reply(404, null);
}

// ---- Lecture du compte -----------------------------------------------------

try {
    $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $st = $pdo->prepare(
        'SELECT username, email_addr, password, passWithMd5, irc, confirmed,
                force_password_reset, selfie_verification_status
           FROM accounts
          WHERE username = ?
          LIMIT 1'
    );
    $st->execute([$account]);
    $row = $st->fetch();
} catch (Throwable $e) {
    error_log('irc-auth: ' . $e->getMessage());
    reply(500, null);   // Anope : msg_error, la connexion échoue
}

// Clé de connexion (tk1....) ou vrai mot de passe.
$is_token = irc_token_is_token($password);
if (!$row) {
    reply(404, null);
}
try {
    $ok = $is_token ? irc_token_check($account, $password, $pdo) : password_ok($row, $password);
} catch (Throwable $e) {
    error_log('irc-auth: ' . $e->getMessage());
    reply(500, null);
}
if (!$ok) {
    reply(404, null);   // inconnu, mauvais mot de passe ou clé invalide : même réponse
}

// ---- Réponse : les champs deviennent des "colonnes" pour Anope -------------
// Les blocs require{} de la conf (confirmed, force_password_reset,
// selfie_verification_status, irc + except_ident "o-*") s'appliquent tels quels.

$answer = [
    'account'                    => $row['username'],   // casse exacte (field_account)
    'email'                      => $row['email_addr'],
    'irc'                        => $row['irc'],
    'confirmed'                  => $row['confirmed'],
    'force_password_reset'       => $row['force_password_reset'],
    'selfie_verification_status' => $row['selfie_verification_status'],
    // 'vhost'    => 'membre.example.org',
    // 'language' => 'fr_FR.UTF-8',
];

// Exemple de règle décidée côté PHP : "deny" refuse la connexion avec ce
// message. Préfère les require{} d'Anope pour tout ce qui dépend de l'ident en
// SASL : Anope revérifie l'ident à l'arrivée sur le réseau, le PHP ne peut pas.
//
// if ($webirc === true && $row['irc'] !== 'true') {
//     $answer['deny'] = 'Connexion via la passerelle web non autorisée pour ce compte.';
// }

reply(200, $answer);
