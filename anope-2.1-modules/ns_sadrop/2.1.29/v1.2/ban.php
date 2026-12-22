<?php
/*
 * Receives ban requests from the ns_sadrop Anope module.
 *
 * Only answers 200 once the member is banned: this status is what the
 * operator sees as the confirmation on IRC.
 */
declare(strict_types=1);

/* ---------- Settings to adapt ---------- */

// Must match webhook_secret in the Anope configuration.
const SECRET = 'CHANGE_ME';

const DB_DSN  = 'mysql:host=localhost;dbname=my_database;charset=utf8mb4';
const DB_USER = 'db_user';
const DB_PASS = 'db_password';

// Finds the member. If the website username is not the NickServ account name,
// change the column here.
const SQL_FIND = 'SELECT id FROM members WHERE username = :account LIMIT 2';

const SQL_BAN = 'UPDATE members
                    SET banned = 1, ban_reason = :reason, banned_by = :operator, banned_at = :date
                  WHERE id = :id';

/* ---------- End of settings ---------- */

function respond(int $code, string $message): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, 'Method not allowed');
}

if (SECRET === '' || SECRET === 'CHANGE_ME') {
    error_log('ban.php: SECRET is not configured');
    respond(500, 'Secret not configured');
}

// Depending on its configuration, Apache uses one variable or the other.
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!hash_equals('Bearer ' . SECRET, $auth)) {
    respond(401, 'Invalid secret');
}

$data = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($data) || ($data['event'] ?? '') !== 'ban') {
    respond(400, 'Invalid request');
}

$account = $data['account'] ?? '';
$reason = $data['reason'] ?? '';
$operator = $data['operator'] ?? '';
if (!is_string($account) || $account === '' || !is_string($reason) || !is_string($operator)) {
    respond(400, 'Invalid request');
}
if ($reason === '') {
    $reason = 'No reason given';
}

try {
    $db = new PDO(DB_DSN, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);

    $find = $db->prepare(SQL_FIND);
    $find->execute(['account' => $account]);
    $ids = $find->fetchAll(PDO::FETCH_COLUMN);

    if (count($ids) === 0) {
        respond(404, 'Member not found');
    }
    if (count($ids) > 1) {
        respond(409, 'Several members match, nobody was banned');
    }

    $db->prepare(SQL_BAN)->execute([
        'reason' => $reason,
        'operator' => $operator,
        'date' => date('Y-m-d H:i:s'),
        'id' => $ids[0],
    ]);
} catch (PDOException $e) {
    // Details go to the PHP log, not to the response.
    error_log('ban.php: ' . $e->getMessage());
    respond(500, 'Database error');
}

respond(200, 'Member banned');
