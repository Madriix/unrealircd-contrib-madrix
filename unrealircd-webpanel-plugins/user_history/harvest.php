<?php
/* User History - archiving endpoint for a cron job.
 *
 * UnrealIRCd keeps only its last 1000 log events in memory (often less than
 * an hour on a busy network). Call this URL every 5 minutes so nothing is lost:
 *   * /5 * * * *  curl -fsS 'https://your.panel/plugins/user_history/harvest.php?key=TOKEN' >/dev/null
 * The full line with your token is shown at the bottom of the User History page.
 */

define('PANEL_PAGE_LOGIN', 1); /* no login session: the token is checked below */
require_once "../../inc/common.php";

header("Content-Type: text/plain; charset=utf-8");
header("Cache-Control: no-store");

$s = UH::state();
$key = $_GET["key"] ?? "";
if (!is_string($key) || !hash_equals((string)$s["token"], $key))
{
	http_response_code(403);
	die("Forbidden\n");
}

require_once "../../inc/connection.php";
if (!$rpc)
{
	http_response_code(503);
	die("Cannot connect to UnrealIRCd\n");
}
$n = UH::harvest($rpc);
echo "OK: $n new event(s)\n";
