<?php
/* Network Stats - snapshot endpoint for a cron job (every 5 minutes):
 *   * /5 * * * *  curl -fsS 'https://your.panel/plugins/network_stats/collect.php?key=TOKEN' >/dev/null
 * The full line with your token is shown at the bottom of the Statistics page.
 */

define('PANEL_PAGE_LOGIN', 1); /* no login session: the token is checked below */
require_once "../../inc/common.php";

header("Content-Type: text/plain; charset=utf-8");
header("Cache-Control: no-store");

$s = NS::state();
$key = $_GET["key"] ?? "";
if (!is_string($key) || !hash_equals((string)$s["token"], $key))
{
	http_response_code(403);
	die("Forbidden\n");
}
if (!NS::has_sql())
{
	http_response_code(503);
	die("The SQLDB plugin is needed to keep history\n");
}

require_once "../../inc/connection.php";
if (!$rpc)
{
	http_response_code(503);
	die("Cannot connect to UnrealIRCd\n");
}
echo NS::collect($rpc) ? "OK: snapshot taken\n" : "OK: nothing to do (last snapshot is recent)\n";
