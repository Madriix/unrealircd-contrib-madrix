<?php
/*
 * irc-token-lib.php — clés de connexion IRC (version 1.2.0)
 *
 * À inclure à la fois :
 *   - par le site, pour générer une clé pour un membre déjà connecté
 *     (par exemple pour lancer le webchat sans redemander le mot de passe) ;
 *   - par irc-auth.php, pour la vérifier.
 *
 * Le client envoie la clé à la place du mot de passe, en SASL PLAIN
 * (account + clé) ou avec /msg NickServ IDENTIFY <account> <clé>.
 *
 * Format : tk1.<expiration unix>.<aléa 16 hex>.<HMAC-SHA256 hex>
 *          signé sur "<account en minuscules>|<expiration>|<aléa>"
 *
 * Usage unique : l'aléa est inscrit dans la table irc_tokens_used
 * (voir irc_tokens.sql) ; une clé déjà utilisée est refusée.
 */

declare(strict_types=1);

// Secret de signature : long, aléatoire, identique pour le site et
// irc-auth.php, et JAMAIS envoyé au navigateur.
// Générer par exemple avec : php -r 'echo bin2hex(random_bytes(32)), "\n";'
const IRC_TOKEN_SECRET = 'change-moi-secret-de-signature-des-cles';

const IRC_TOKEN_PREFIX  = 'tk1.';
const IRC_TOKEN_TTL     = 120;   // durée de validité par défaut, en secondes
const IRC_TOKEN_MAX_TTL = 3600;  // une clé plus longue est refusée

function irc_token_sign(string $account, int $expires, string $nonce): string
{
    return hash_hmac('sha256', strtolower($account) . '|' . $expires . '|' . $nonce, IRC_TOKEN_SECRET);
}

/** Génère une clé pour $account, valable $ttl secondes. */
function irc_token_make(string $account, int $ttl = IRC_TOKEN_TTL): string
{
    $ttl     = max(1, min($ttl, IRC_TOKEN_MAX_TTL));
    $expires = time() + $ttl;
    $nonce   = bin2hex(random_bytes(8));
    return IRC_TOKEN_PREFIX . $expires . '.' . $nonce . '.' . irc_token_sign($account, $expires, $nonce);
}

/** Vrai si $value a la forme d'une clé (et doit donc être vérifiée comme telle). */
function irc_token_is_token(string $value): bool
{
    return str_starts_with($value, IRC_TOKEN_PREFIX);
}

/**
 * Vérifie la clé pour $account. Si $pdo est fourni, la clé est consommée
 * (usage unique) ; sans $pdo, elle reste valable jusqu'à son expiration.
 */
function irc_token_check(string $account, string $token, ?PDO $pdo = null): bool
{
    $parts = explode('.', $token);
    if (count($parts) !== 4 || $parts[0] . '.' !== IRC_TOKEN_PREFIX) {
        return false;
    }
    [, $expires, $nonce, $sig] = $parts;

    if (!ctype_digit($expires) || !preg_match('/^[0-9a-f]{16}$/', $nonce) || !preg_match('/^[0-9a-f]{64}$/', $sig)) {
        return false;
    }
    $exp = (int)$expires;
    $now = time();
    if ($exp < $now || $exp > $now + IRC_TOKEN_MAX_TTL) {
        return false;   // expirée, ou durée anormale
    }
    if (!hash_equals(irc_token_sign($account, $exp, $nonce), $sig)) {
        return false;
    }

    if ($pdo !== null) {
        // Nettoyage occasionnel des clés expirées.
        if (random_int(1, 100) === 1) {
            $pdo->prepare('DELETE FROM irc_tokens_used WHERE expires < ?')->execute([$now]);
        }
        // L'aléa est la clé primaire : l'INSERT échoue si la clé a déjà servi.
        try {
            $pdo->prepare('INSERT INTO irc_tokens_used (nonce, expires) VALUES (?, ?)')->execute([$nonce, $exp]);
        } catch (PDOException $e) {
            return false;
        }
    }
    return true;
}
