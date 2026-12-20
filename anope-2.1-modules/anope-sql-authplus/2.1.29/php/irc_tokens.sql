-- Table des clés de connexion IRC déjà utilisées (usage unique).
-- Le compte MySQL de irc-auth.php a besoin de SELECT, INSERT et DELETE dessus :
--   GRANT SELECT, INSERT, DELETE ON site.irc_tokens_used TO 'irc_auth'@'localhost';

CREATE TABLE IF NOT EXISTS irc_tokens_used (
    nonce   CHAR(16)     NOT NULL PRIMARY KEY,
    expires INT UNSIGNED NOT NULL,
    KEY expires (expires)
) ENGINE=InnoDB DEFAULT CHARSET=ascii;
