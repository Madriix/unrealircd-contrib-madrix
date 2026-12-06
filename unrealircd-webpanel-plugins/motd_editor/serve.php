<?php
/* MOTD Editor - public endpoint fetched by UnrealIRCd.
 *
 * URL: serve.php?f=motd&key=<token>
 * Does not use inc/common.php: no session or login, only the secret
 * token gives access to the text.
 */
require_once __DIR__."/storage.php";

header("Content-Type: text/plain; charset=utf-8");
header("Cache-Control: no-store");
header("X-Content-Type-Options: nosniff");
header("X-Robots-Tag: noindex");

$f = $_GET["f"] ?? "";
$key = $_GET["key"] ?? "";

$data = MotdStore::load();

if (!is_string($key) || empty($data["token"]) || !hash_equals((string)$data["token"], $key))
{
	http_response_code(403);
	die("Forbidden\n");
}
if (!MotdStore::valid_file($f) || !isset($data["files"][$f]))
{
	/* UnrealIRCd then keeps its cached copy */
	http_response_code(404);
	die("Not found\n");
}

echo MotdStore::get($data, $f)."\n";
