<?php
/* JSON backend of the RPC Query page */
require_once "../../inc/common.php";

header("Content-type: application/json; charset=utf-8");
header("Cache-Control: no-store");

function rq_reply(array $data, int $status = 200)
{
	while (ob_get_level() > 0)
		ob_end_clean();
	http_response_code($status);
	die(json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

/* common.php already checked the login and (on POST) the CSRF token. The extra
 * header cannot be sent by other websites, so it also covers older panels.
 */
if (!unreal_get_current_user())
	rq_reply(["error" => "You are not logged in"], 403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_RPC_QUERY'] ?? '') !== '1')
	rq_reply(["error" => "Invalid request"], 400);
/* Do not make other pages of this user wait for us */
session_write_close();

/* connection.php prints HTML and stops if it cannot connect */
ob_start();
$rq_connected = false;
register_shutdown_function(function () use (&$rq_connected) {
	if ($rq_connected)
		return;
	$text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)ob_get_clean()), ENT_QUOTES)));
	echo json_encode(["error" => $text !== '' ? $text : "Could not connect to UnrealIRCd"], JSON_INVALID_UTF8_SUBSTITUTE);
});
require_once UPATH . "/inc/connection.php";
global $rpc;
if (!$rpc)
	die;
$rq_connected = true;
ob_end_clean();

require_once __DIR__ . "/methods.php";
require_once __DIR__ . "/query.php";

/** Call a method. Throws RqError if the server refuses it. */
function rq_call(string $method, ?array $params = null)
{
	global $rpc;
	$rpc->error = null;
	$rpc->errno = 0;
	$ret = $rpc->query($method, $params ?: null);
	if ($ret === false && $rpc->error !== null)
		throw new RqError("$method: ".$rpc->error." (code ".$rpc->errno.")");
	return $ret;
}

/** The methods of this server: name => info */
function rq_server_methods() : array
{
	static $methods = null;
	if ($methods === null)
		$methods = (array)(rq_call("rpc.info")->methods ?? []);
	return $methods;
}

/** For kinds of objects we do not know: "something.list", if the server has it */
function rq_extra_source(string $name) : ?string
{
	$name = strtolower($name);
	try {
		$methods = rq_server_methods();
	} catch (RqError $e) {
		return null;
	}
	foreach ([$name, str_replace('-', '_', $name)] as $n)
		if (isset($methods["$n.list"]))
			return "$n.list";
	return null;
}

function rq_load(string $source) : array
{
	$def = rq_sources()[$source] ?? null;
	$method = $def ? $def[0] : rq_extra_source($source);
	if (!$method)
		throw new RqError("Unknown kind of object: $source");
	$ret = rq_call($method, $def[1] ?? null);
	if ($source === "rpc")
		return array_values((array)($ret->methods ?? []));
	if (is_array($ret))
		$list = $ret;
	else if (isset($ret->list) && is_array($ret->list))
		$list = $ret->list;
	else
		$list = [$ret];
	if ($source === "security_group")
	{
		/* Also show who is in each group. This is not part of security_group.* itself. */
		$members = [];
		foreach (rq_call("user.list", ["object_detail_level" => 2])->list ?? [] as $u)
			foreach ($u->user->{'security-groups'} ?? [] as $name)
				$members[$name][] = $u->name;
		/* The list only has the names, the criteria need one call per group */
		foreach ($list as $i => $g)
		{
			try {
				$list[$i] = (object)array_merge((array)$g, (array)rq_call("security_group.get", ["name" => $g->name]));
			} catch (RqError $e) {
				/* keep what we have */
			}
			$users = $members[$g->name] ?? [];
			natcasesort($users);
			$list[$i]->num_connected_users = count($users);
			$list[$i]->connected_users = array_values($users);
		}
	}
	return $list;
}

function rq_cell($obj, string $path) : string
{
	$values = array_map('RqSearch::text', RqSearch::values($obj, RqSearch::split($path)));
	$s = implode(", ", array_slice($values, 0, 50)).(count($values) > 50 ? ", ..." : "");
	return mb_strlen($s) > 500 ? mb_substr($s, 0, 500)."..." : $s;
}

try {
	$action = (string)($_POST['action'] ?? '');

	if ($action === "search")
	{
		$q = trim((string)($_POST['q'] ?? ''));
		$search = new RqSearch($q, 'rq_extra_source');
		$objects = rq_load($search->source);
		$found = array_values(array_filter($objects, fn($o) => $search->match($o)));

		/* Default columns, and those of the search */
		$columns = rq_sources()[$search->source][2] ?? ["name"];
		$have = [];
		foreach ($columns as $c)
		{
			$have[implode('.', RqSearch::split($c))] = true;
			$have[rq_norm(substr(strrchr(".$c", '.'), 1))] = true;
		}
		foreach ($search->labels as $l)
		{
			$n = implode('.', RqSearch::split($l));
			if ($l !== '' && !isset($have[$n]))
			{
				$have[$n] = true;
				$columns[] = $l;
			}
		}
		$limit = 1000;
		$rows = [];
		foreach (array_slice($found, 0, $limit) as $o)
			$rows[] = ["cells" => array_map(fn($c) => rq_cell($o, $c), $columns), "data" => $o];
		rq_reply([
			"source" => $search->source,
			"columns" => $columns,
			"rows" => $rows,
			"count" => count($found),
			"total" => count($objects),
			"unseen" => $objects ? $search->unseen() : [],
		]);
	}

	if ($action === "fields")
		rq_reply(["fields" => (object)rq_fields(rq_load((string)($_POST['source'] ?? '')))]);

	if ($action === "methods")
	{
		$known = rq_known_methods();
		$warning = null;
		try {
			$server = rq_server_methods();
		} catch (RqError $e) {
			$server = null;
			$warning = "Could not ask the server for its methods, so this is the built-in list. ".$e->getMessage();
		}
		$out = [];
		foreach (array_unique(array_merge(array_keys($known), array_keys($server ?? []))) as $m)
		{
			$m = (string)$m;
			$policy = rq_method_policy($m);
			$out[] = [
				"name" => $m,
				"known" => isset($known[$m]),
				"params" => array_map(fn($p) => ["name" => $p[0], "type" => $p[1], "required" => $p[2], "hint" => $p[3]], $known[$m] ?? []),
				"available" => $server === null || isset($server[$m]),
				"module" => $server[$m]->module ?? null,
				"write" => $policy["write"],
				"blocked" => $policy["blocked"],
				"allowed" => $policy["permission"] === null || current_user_can($policy["permission"]),
			];
		}
		usort($out, fn($a, $b) => strcmp($a["name"], $b["name"]));
		rq_reply(["methods" => $out, "warning" => $warning]);
	}

	if ($action === "call")
	{
		$method = (string)($_POST['method'] ?? '');
		if (!preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $method))
			throw new RqError("Invalid method name");
		$params = json_decode((string)($_POST['params'] ?? '{}'));
		if (!is_object($params))
			throw new RqError("The parameters are not a valid JSON object");
		if (property_exists($params, 'set_by'))
			throw new RqError("set_by cannot be used here: the server already records the name of the logged in panel user");
		$policy = rq_method_policy($method);
		if ($policy["blocked"])
			throw new RqError("$method cannot be used here. ".$policy["blocked"]);
		if ($policy["permission"] !== null && !current_user_can($policy["permission"]))
			rq_reply(["error" => "Permission denied: your panel account is not allowed to use $method"], 403);
		if ($policy["write"] && ($_POST['confirm'] ?? '') !== '1')
			throw new RqError("$method changes something on the server and was not confirmed");
		$start = microtime(true);
		$ret = rq_call($method, (array)$params);
		rq_reply(["result" => $ret, "msec" => (int)round((microtime(true) - $start) * 1000)]);
	}

	rq_reply(["error" => "Invalid request"], 400);
}
catch (RqError $e) {
	rq_reply(["error" => $e->getMessage()]);
}
catch (Throwable $e) {
	error_log("rpc_query: ".$e);
	rq_reply(["error" => "Error while talking to UnrealIRCd: ".$e->getMessage()]);
}
