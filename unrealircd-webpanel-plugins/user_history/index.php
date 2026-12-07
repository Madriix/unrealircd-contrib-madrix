<?php

require_once "../../inc/common.php";
if (!current_user_can(PERMISSION_USER_HISTORY))
{
	header("Location: ".get_config("base_url"));
	die();
}
require_once "../../inc/connection.php";
require_once "../../inc/header.php";

$me = unreal_get_current_user();
$me_name = $me ? $me->username : "?";
$base = get_config("base_url");
$self = $base."plugins/user_history/";

/* ---------- Helpers ---------- */

function uh_time($ts) : string
{
	if (!$ts)
		return "—";
	return date("Y-m-d H:i", (int)$ts);
}

function uh_ago($ts) : string
{
	if (!$ts)
		return "never";
	$d = time() - (int)$ts;
	if ($d < 60) return "$d s ago";
	if ($d < 3600) return intdiv($d, 60)." min ago";
	if ($d < 86400) return intdiv($d, 3600)." h ago";
	return intdiv($d, 86400)." days ago";
}

/** Link to the profile of a nick / IP / account */
function uh_link(string $type, string $value, ?string $label = NULL) : string
{
	GLOBAL $self;
	if ($value === "")
		return "";
	return '<a href="'.h($self."?type=".urlencode($type)."&q=".urlencode($value)).'"><code>'.h($label ?? $value).'</code></a>';
}

function uh_rpc_list($r) : array
{
	if (is_array($r)) return $r;
	if (is_object($r) && isset($r->list) && is_array($r->list)) return $r->list;
	return [];
}

/** Escape a text and turn ban / spamfilter IDs in it into links */
function uh_text($s) : string
{
	GLOBAL $self;
	return preg_replace_callback(UH::BANID_IN_TEXT, function($m) use ($self) {
		return $m[1].'<a href="'.h($self."?type=banid&q=".urlencode($m[2])).'">'.$m[2].'</a>';
	}, h((string)$s));
}

/** Link to a ban ID */
function uh_banid(string $id) : string
{
	GLOBAL $self;
	if ($id === "")
		return "";
	return '<a href="'.h($self."?type=banid&q=".urlencode($id)).'"><code>'.h($id).'</code></a>';
}

/** Badge for an archived event */
function uh_badge(array $r) : string
{
	$ev = $r["ev"];
	$map = [
		"TKL_ADD" => ["danger", "Ban added"],
		"TKL_DEL" => ["success", "Ban removed"],
		"TKL_EXPIRE" => ["secondary", "Ban expired"],
		"SPAMFILTER_MATCH" => ["warning", "Spamfilter"],
		"FORCED_NICK_CHANGE" => ["info", "Forced nick"],
		"BLACKLIST_HIT" => ["danger", "Blacklist"],
		"LOCAL_CLIENT_CONNECT" => ["primary", "Connect"],
		"REMOTE_CLIENT_CONNECT" => ["primary", "Connect"],
		"LOCAL_CLIENT_DISCONNECT" => ["light", "Disconnect"],
		"REMOTE_CLIENT_DISCONNECT" => ["light", "Disconnect"],
	];
	if (isset($map[$ev]))
		[$cls, $txt] = $map[$ev];
	else if (stripos($ev, "KILL") !== false)
		[$cls, $txt] = ["dark", "Kill"];
	else if (str_ends_with($ev, "_REJECTED"))
		[$cls, $txt] = ["danger", "Connection refused"];
	else
		[$cls, $txt] = ["secondary", strtolower(str_replace("_", " ", $ev))];
	return '<span class="badge badge-'.$cls.'">'.h($txt).'</span>';
}

/* ---------- Actions ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
	$a = $_POST["action"] ?? "";
	$nt = $_POST["note_type"] ?? "";
	$nv = $_POST["note_value"] ?? "";
	$valid_note = in_array($nt, ["nick", "ip", "account"], true) && is_string($nv) && $nv !== "";
	if ($a === "add_note" && $valid_note && is_string($_POST["note"] ?? NULL) && trim($_POST["note"]) !== "")
	{
		if (UH::add_note($nt, $nv, trim($_POST["note"]), $me_name))
			Message::Success("Note added.");
		else
			Message::Fail("Could not write data/user_history_notes.php: make sure the web server can write to data/.");
	}
	else if ($a === "delete_note" && $valid_note && is_string($_POST["note_id"] ?? NULL))
	{
		UH::delete_note($nt, $nv, $_POST["note_id"]);
		Message::Info("Note deleted.");
	}
	else if ($a === "harvest")
	{
		$n = UH::harvest($rpc);
		Message::Success("Server log archived: $n new event(s).");
	}
	else if ($a === "regen_token")
	{
		$st = UH::state();
		$st["token"] = bin2hex(random_bytes(20));
		UH::write_json("user_history_state", $st);
		Message::Warning("New token created: update your cron job.");
	}
	else if ($a === "retention")
	{
		$st = UH::state();
		$st["retention_connect"] = max(1, min(3650, (int)($_POST["retention_connect"] ?? 90)));
		$st["retention_sanction"] = max(1, min(3650, (int)($_POST["retention_sanction"] ?? 730)));
		UH::write_json("user_history_state", $st);
		Message::Success("Retention saved.");
	}
}

/* Archive what the server has now, so the profile is up to date */
$state = UH::state();
if (($state["last_harvest"] ?? 0) < time() - 30)
{
	UH::harvest($rpc);
	$state = UH::state();
}

/* ---------- Target ---------- */

$q = trim((string)($_GET["q"] ?? ""));
$type = (string)($_GET["type"] ?? "auto");
if (!in_array($type, ["auto", "nick", "ip", "account", "banid"], true))
	$type = "auto";
if ($q !== "" && $type === "auto")
{
	if (filter_var($q, FILTER_VALIDATE_IP))
		$type = "ip";
	else if (UH::is_banid(strtoupper($q)) && preg_match('/^[A-Za-z0-9]+$/', $q) && strtoupper($q) === $q)
		$type = "banid";
	else if (preg_match('/^(?:~a:|~account:|account:)(.+)$/i', $q, $m))
	{
		$type = "account";
		$q = $m[1];
	}
	else
		$type = "nick";
}
?>
<link rel="stylesheet" href="<?php echo h($self); ?>user_history.css?v=1.3">

<h4>User History</h4>
<p class="text-muted mb-2">Moderation profile for a nick, an IP, an account or a ban ID: live data from the server, plus the archive of bans, sanctions and connections kept by this plugin.</p>

<form method="get" class="form-inline mb-3">
	<input type="text" name="q" class="form-control mr-2 mb-1 uh-q" placeholder="Nick, IP, account or ban ID" value="<?php echo h($q); ?>" autofocus>
	<select name="type" class="form-control mr-2 mb-1">
		<?php foreach (["auto" => "Auto", "nick" => "Nick", "ip" => "IP", "account" => "Account", "banid" => "Ban ID"] as $k => $l) { ?>
			<option value="<?php echo $k; ?>" <?php echo ($k === ($q === "" ? "auto" : $type)) ? "selected" : ""; ?>><?php echo $l; ?></option>
		<?php } ?>
	</select>
	<button type="submit" class="btn btn-primary mb-1">Look up</button>
</form>

<?php
if ($q !== "" && $type === "banid")
{
	$q = strtoupper($q);
	/* --- Live: is the ban still active? --- */
	$live = NULL;
	$live_kind = "";
	try {
		foreach (["Server ban" => fn() => $rpc->serverban()->getAll(),
		          "Name ban" => fn() => $rpc->nameban()->getAll(),
		          "Ban exception" => fn() => $rpc->serverbanexception()->getAll(),
		          "Spamfilter" => fn() => $rpc->spamfilter()->getAll()] as $kind => $get)
		{
			foreach (uh_rpc_list($get()) as $b)
				if (($b->id ?? "") === $q) { $live = $b; $live_kind = $kind; break 2; }
		}
	} catch (Throwable $e) { }

	$events = UH::events_by_banid($q);
	$life = array_values(array_filter($events, fn($r) => in_array($r["ev"], ["TKL_ADD", "TKL_DEL", "TKL_EXPIRE"], true)));
	$hits = array_values(array_filter($events, fn($r) => !in_array($r["ev"], ["TKL_ADD", "TKL_DEL", "TKL_EXPIRE"], true)));

	/* What we know about the ban: live data first, then the archive */
	$info = [];
	if ($live)
	{
		$info = [
			"Kind" => $live_kind,
			"Type" => $live->type_string ?? ($live->type ?? ""),
			"Mask" => $live->name ?? "",
			"Set by" => $live->set_by ?? "",
			"Set at" => $live->set_at_string ?? "",
			"Expires" => $live->expire_at_string ?? "Never",
			"Duration" => $live->duration_string ?? "",
			"Reason" => $live->reason ?? "",
		];
		if (isset($live->match_type)) $info["Match type"] = $live->match_type;
		if (isset($live->ban_action)) $info["Action"] = is_array($live->ban_action) ? implode(", ", $live->ban_action) : $live->ban_action;
		if (isset($live->spamfilter_targets)) $info["Targets"] = $live->spamfilter_targets;
		if (isset($live->hits)) $info["Hits"] = $live->hits;
		if (!empty($live->last_hit_at)) $info["Last hit"] = $live->last_hit_at;
	}
	else if ($life)
	{
		$add = end($life); /* oldest */
		foreach ($life as $r) if ($r["ev"] === "TKL_ADD") $add = $r;
		$info = [
			"Kind" => "Server ban (no longer active)",
			"Type" => explode(" · ", $add["extra"])[0] ?? "",
			"Mask" => $add["mask"],
			"Set by" => $add["actor"],
			"Reason" => $add["reason"],
		];
	}
	$mask = (string)($info["Mask"] ?? "");
	$status = $live ? '<span class="badge badge-danger">Active</span>' : ($life || $hits ? '<span class="badge badge-secondary">Not active</span>' : '');
	?>
	<div class="card mb-3">
		<div class="card-body py-2">
			<h5 class="mb-1"><span class="text-muted small">Ban ID</span> <code><?php echo h($q); ?></code> <?php echo $status; ?></h5>
			<?php if (!$info && !$events) { ?>
				<p class="mb-0 text-muted">No active ban or spamfilter has this ID, and the archive has no event about it.
				<?php if (preg_match('/^[A-Za-z\[\]\\`_^{|}][A-Za-z0-9\[\]\\`_^{|}-]*$/', $q)) echo 'Look it up as a '.uh_link("nick", $q, "nick").' instead?'; ?></p>
			<?php } ?>
		</div>
	</div>

	<?php if ($info) { ?>
	<div class="row">
	<div class="col-xl-6">
		<div class="card mb-3">
			<div class="card-header"><strong>Details</strong></div>
			<div class="card-body p-0">
				<table class="table table-sm mb-0 uh-table">
				<?php foreach ($info as $k => $v) if ((string)$v !== "") { ?>
					<tr><th class="text-nowrap"><?php echo h($k); ?></th><td class="uh-wrap"><?php echo $k === "Reason" ? uh_text($v) : ($k === "Mask" ? "<code>".h($v)."</code>" : h($v)); ?></td></tr>
				<?php } ?>
				</table>
			</div>
		</div>
	</div>
	<div class="col-xl-6">
		<div class="card mb-3">
			<div class="card-header"><strong>Who it targets</strong></div>
			<div class="card-body">
			<?php
			$links = [];
			$m = ltrim($mask, "%");
			if (preg_match('/^~(?:a|account):(.+)$/i', $m, $mm))
				$links[] = "Account ".uh_link("account", $mm[1]);
			else if ($m !== "" && !str_contains($m, "@") && $live_kind !== "Spamfilter")
				$links[] = "Nick ".(str_contains($m, "*") || str_contains($m, "?") ? "<code>".h($m)."</code> (pattern)" : uh_link("nick", $m));
			else if (str_contains($m, "@"))
			{
				[$u, $hst] = explode("@", $m, 2);
				if (filter_var($hst, FILTER_VALIDATE_IP))
					$links[] = "IP ".uh_link("ip", $hst);
				else if ($hst !== "*")
					$links[] = "Host <code>".h($hst)."</code>".(str_contains($hst, "/") ? " (IP range)" : "");
				if ($u !== "*")
					$links[] = "Ident <code>".h($u)."</code>";
			}
			if ($live_kind === "Spamfilter")
				$links[] = "Messages matching <code>".h($m)."</code>";
			echo $links ? implode("<br>", $links) : '<span class="text-muted">—</span>';
			?>
			</div>
		</div>
	</div>
	</div>
	<?php } ?>

	<?php if ($life) { ?>
	<div class="card mb-3">
		<div class="card-header"><strong>History of the ban</strong></div>
		<div class="card-body p-0">
			<table class="table table-sm mb-0 uh-table">
				<thead><tr><th>Date</th><th>Event</th><th>Mask</th><th>By</th><th>Details</th></tr></thead>
				<tbody>
				<?php foreach ($life as $r) { ?>
					<tr title="<?php echo h($r["msg"]); ?>">
						<td class="text-nowrap"><?php echo h(uh_time($r["ts"])); ?></td>
						<td><?php echo uh_badge($r); ?></td>
						<td class="uh-wrap"><code><?php echo h($r["mask"]); ?></code></td>
						<td class="uh-wrap"><?php echo h($r["actor"]); ?></td>
						<td class="small text-muted"><?php echo h($r["extra"]); ?></td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		</div>
	</div>
	<?php } ?>

	<?php if ($hits) { ?>
	<div class="card mb-3">
		<div class="card-header"><strong>People it stopped</strong> <span class="text-muted small">(<?php echo count($hits); ?> event(s) in the archive)</span></div>
		<div class="card-body p-0 uh-scroll">
			<table class="table table-sm mb-0 uh-table">
				<thead><tr><th>Date</th><th>Event</th><th>Nick</th><th>IP</th><th>Account</th><th>Details</th></tr></thead>
				<tbody>
				<?php foreach (array_slice($hits, 0, 500) as $r) { ?>
					<tr title="<?php echo h($r["msg"]); ?>">
						<td class="text-nowrap"><?php echo h(uh_time($r["ts"])); ?></td>
						<td><?php echo uh_badge($r); ?></td>
						<td><?php echo uh_link("nick", $r["nick"]); ?></td>
						<td><?php echo uh_link("ip", $r["ip"]); ?></td>
						<td><?php echo uh_link("account", $r["account"]); ?></td>
						<td class="small text-muted uh-wrap"><?php echo h($r["extra"]); ?></td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		</div>
	</div>
	<?php } ?>
	<p class="small text-muted">The archive only has events since this plugin was installed.</p>
<?php
}
else if ($q !== "")
{
	/* --- Online now --- */
	$online = [];
	try {
		if ($type === "nick")
		{
			$u = $rpc->user()->get($q, 4);
			if ($u && isset($u->name))
				$online[] = $u;
		}
		else
		{
			foreach (uh_rpc_list($rpc->user()->getAll(2)) as $u)
			{
				$hit = ($type === "ip") ? (($u->ip ?? "") === $q)
				                        : (strcasecmp($u->user->account ?? "", $q) == 0);
				if ($hit && count($online) < 25)
				{
					$full = $rpc->user()->get($u->id ?? $u->name, 4);
					$online[] = ($full && isset($full->name)) ? $full : $u;
				}
			}
		}
	} catch (Throwable $e) { }

	/* --- WHOWAS --- */
	$whowas = [];
	try {
		$params = ["object_detail_level" => 2];
		if ($type === "nick") $params["nick"] = $q;
		if ($type === "ip") $params["ip"] = $q;
		foreach (uh_rpc_list($rpc->query("whowas.get", $params)) as $w)
			if ($type !== "account" || strcasecmp($w->user->account ?? "", $q) == 0)
				$whowas[] = $w;
		usort($whowas, fn($a, $b) => strcmp($b->logoff_time ?? "", $a->logoff_time ?? ""));
	} catch (Throwable $e) { }

	/* --- What the archive knows --- */
	$t = [$type => $q];
	$known = UH::known($t);

	/* Add live data to the lists */
	$add = function($col, $v, $ts) use (&$known) {
		if ($v === NULL || $v === "")
			return;
		$o = $known[$col][$v] ?? [0, 0];
		$known[$col][$v] = [$o[0], max($o[1], $ts)];
	};
	foreach ($online as $u)
	{
		$add("nick", $u->name ?? "", time());
		$add("ident", $u->user->username ?? "", time());
		$add("ip", $u->ip ?? "", time());
		$add("host", $u->hostname ?? "", time());
		$add("account", $u->user->account ?? "", time());
		$add("realname", $u->user->realname ?? "", time());
		$add("country", $u->geoip->country_code ?? "", time());
	}
	foreach ($whowas as $w)
	{
		$ts = strtotime($w->logoff_time ?? "") ?: 0;
		$add("nick", $w->name ?? "", $ts);
		$add("ident", $w->user->username ?? "", $ts);
		$add("ip", $w->ip ?? "", $ts);
		$add("host", $w->hostname ?? "", $ts);
		$add("account", $w->user->account ?? "", $ts);
		$add("realname", $w->user->realname ?? "", $ts);
	}
	unset($known[$type][$q]);

	/* Context for ban masks: the target and its known IPs/hosts */
	$ctx = [
		"nick" => $type === "nick" ? $q : "",
		"account" => $type === "account" ? $q : (array_key_first($known["account"]) ?? ""),
		"ips" => $type === "ip" ? [$q] : array_slice(array_keys($known["ip"]), 0, 10),
		"hosts" => array_slice(array_keys($known["host"]), 0, 10),
		"idents" => array_slice(array_map("strval", array_keys($known["ident"])), 0, 10),
	];

	$events = UH::events($t, $ctx);
	$sanctions = array_values(array_filter($events, fn($r) => UH::is_sanction($r)));
	$connections = array_values(array_filter($events, fn($r) => $r["sub"] === "connect"));
	$nickchanges = array_values(array_filter($events, fn($r) => $r["sub"] === "nick" && !UH::is_sanction($r)));

	/* --- Active bans that cover the target --- */
	$active = [];
	try {
		foreach (["Server ban" => uh_rpc_list($rpc->serverban()->getAll()),
		          "Name ban" => uh_rpc_list($rpc->nameban()->getAll()),
		          "Exception" => uh_rpc_list($rpc->serverbanexception()->getAll())] as $kind => $list)
			foreach ($list as $b)
				if (UH::mask_matches((string)($b->name ?? ""), $ctx))
					$active[] = [$kind, $b];
	} catch (Throwable $e) { }
	$banned = count(array_filter($active, fn($a) => $a[0] !== "Exception")) > 0;

	/* --- Summary --- */
	$times = array_column($events, "ts");
	foreach ($whowas as $w) $times[] = strtotime($w->logon_time ?? "") ?: NULL;
	$times = array_filter($times);
	$first = $times ? min($times) : 0;
	$last = $online ? time() : ($times ? max($times) : 0);
	$count = function($fn) use ($sanctions) { return count(array_filter($sanctions, $fn)); };
	$n_bans = $count(fn($r) => $r["ev"] === "TKL_ADD");
	$n_sf = $count(fn($r) => $r["ev"] === "SPAMFILTER_MATCH");
	$n_kills = $count(fn($r) => stripos($r["ev"], "KILL") !== false);
	$n_rej = $count(fn($r) => str_ends_with($r["ev"], "_REJECTED"));
	$n_sessions = count(array_filter($connections, fn($r) => str_ends_with($r["ev"], "_CONNECT")));
	$notes = UH::notes($type, $q);
	?>

	<div class="card mb-3">
		<div class="card-body py-2">
			<div class="d-flex flex-wrap align-items-center">
				<h5 class="mb-0 mr-3"><span class="text-muted small"><?php echo h($type === "ip" ? "IP" : ucfirst($type)); ?></span> <code><?php echo h($q); ?></code></h5>
				<?php if ($online) { ?><span class="badge badge-success mr-2">Online now</span><?php } else { ?><span class="badge badge-secondary mr-2">Offline</span><?php } ?>
				<?php if ($banned) { ?><span class="badge badge-danger mr-2">Covered by an active ban</span><?php } ?>
				<?php if ($notes) { ?><span class="badge badge-warning mr-2"><?php echo count($notes); ?> note(s)</span><?php } ?>
			</div>
			<div class="uh-stats mt-2">
				<span>First seen <b><?php echo h(uh_time($first)); ?></b></span>
				<span>Last seen <b><?php echo $online ? "now" : h(uh_time($last)); ?></b></span>
				<span>Sessions <b><?php echo $n_sessions; ?></b></span>
				<span>Bans <b><?php echo $n_bans; ?></b></span>
				<span>Spamfilter hits <b><?php echo $n_sf; ?></b></span>
				<span>Kills <b><?php echo $n_kills; ?></b></span>
				<span>Refused connections <b><?php echo $n_rej; ?></b></span>
			</div>
		</div>
	</div>

	<div class="row">
	<div class="col-xl-7">

	<?php /* ---------- Online now ---------- */ ?>
	<div class="card mb-3">
		<div class="card-header"><strong>Online now</strong></div>
		<div class="card-body p-0">
		<?php if (!$online) { ?>
			<p class="text-muted p-3 mb-0">Not connected.</p>
		<?php } else { ?>
			<table class="table table-sm mb-0 uh-table">
				<thead><tr><th>Nick</th><th>User@host</th><th>IP</th><th>Account</th><th>Channels</th><th>Since</th></tr></thead>
				<tbody>
				<?php foreach ($online as $u) {
					$chans = [];
					foreach ($u->user->channels ?? [] as $c)
						$chans[] = is_object($c) ? (($c->level ?? "").($c->name ?? "")) : (string)$c;
				?>
					<tr>
						<td><a href="<?php echo h($base."users/details.php?nick=".urlencode($u->id ?? $u->name)); ?>"><?php echo h($u->name); ?></a></td>
						<td class="uh-wrap"><?php echo h(($u->user->username ?? "")."@".($u->hostname ?? "")); ?></td>
						<td><?php echo uh_link("ip", $u->ip ?? ""); ?> <?php if (!empty($u->geoip->country_code)) echo '<span class="badge badge-light">'.h($u->geoip->country_code).'</span>'; ?></td>
						<td><?php echo uh_link("account", $u->user->account ?? ""); ?></td>
						<td class="uh-wrap"><?php echo h(implode(" ", $chans)); ?></td>
						<td class="text-nowrap"><?php echo h(uh_time(strtotime($u->connected_since ?? "") ?: 0)); ?></td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		<?php } ?>
		</div>
	</div>

	<?php /* ---------- Active bans ---------- */ ?>
	<div class="card mb-3">
		<div class="card-header"><strong>Active bans and exceptions that cover this <?php echo h($type === "ip" ? "IP" : $type); ?></strong></div>
		<div class="card-body p-0">
		<?php if (!$active) { ?>
			<p class="text-muted p-3 mb-0">None.</p>
		<?php } else { ?>
			<table class="table table-sm mb-0 uh-table">
				<thead><tr><th>Kind</th><th>ID</th><th>Mask</th><th>Type</th><th>Set by</th><th>Reason</th><th>Expires</th></tr></thead>
				<tbody>
				<?php foreach ($active as [$kind, $b]) { ?>
					<tr class="<?php echo $kind === "Exception" ? "table-success" : "table-danger"; ?>">
						<td><?php echo h($kind); ?></td>
						<td><?php echo uh_banid((string)($b->id ?? "")); ?></td>
						<td class="uh-wrap"><code><?php echo h($b->name ?? ""); ?></code></td>
						<td><?php echo h($b->type_string ?? ($b->type ?? "")); ?></td>
						<td class="uh-wrap"><?php echo h($b->set_by ?? ""); ?></td>
						<td class="uh-wrap"><?php echo uh_text($b->reason ?? ""); ?></td>
						<td class="text-nowrap"><?php echo h($b->expire_at_string ?? "Never"); ?></td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		<?php } ?>
		</div>
	</div>

	<?php /* ---------- Sanctions ---------- */ ?>
	<div class="card mb-3">
		<div class="card-header"><strong>Sanctions and moderation history</strong> <span class="text-muted small">(<?php echo count($sanctions); ?>)</span></div>
		<div class="card-body p-0 uh-scroll">
		<?php if (!$sanctions) { ?>
			<p class="text-muted p-3 mb-0">Nothing in the archive.</p>
		<?php } else { ?>
			<table class="table table-sm mb-0 uh-table">
				<thead><tr><th>Date</th><th>Event</th><th>Target</th><th>By</th><th>Reason / details</th></tr></thead>
				<tbody>
				<?php foreach (array_slice($sanctions, 0, 500) as $r) { ?>
					<tr title="<?php echo h($r["msg"]); ?>">
						<td class="text-nowrap"><?php echo h(uh_time($r["ts"])); ?></td>
						<td class="text-nowrap"><?php echo uh_badge($r); ?></td>
						<td class="uh-wrap">
							<?php if ($r["mask"] !== "" && $r["sub"] === "tkl" && $r["ev"] !== "SPAMFILTER_MATCH") { ?>
								<code><?php echo h($r["mask"]); ?></code>
							<?php } else { echo uh_link("nick", $r["nick"]); if ($r["ip"]) echo " ".uh_link("ip", $r["ip"]); } ?>
						</td>
						<td class="uh-wrap"><?php echo $r["ev"] === "SPAMFILTER_MATCH" ? '<span class="text-muted">automatic</span>' : h($r["actor"]); ?></td>
						<td class="uh-wrap">
							<?php echo uh_text($r["reason"]); ?>
							<?php if (($r["banid"] ?? "") !== "" && !str_contains((string)$r["reason"], $r["banid"])) echo '<div class="small">ID '.uh_banid($r["banid"]).'</div>'; ?>
							<?php if ($r["extra"] !== "") { ?><div class="small text-muted"><?php echo h($r["extra"]); ?><?php if ($r["ev"] === "SPAMFILTER_MATCH" && $r["mask"] !== "") echo " · filter: <code>".h($r["mask"])."</code>"; ?></div><?php } ?>
						</td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		<?php } ?>
		</div>
	</div>

	<?php /* ---------- Connections ---------- */ ?>
	<div class="card mb-3">
		<div class="card-header"><strong>Connection history</strong> <span class="text-muted small">(archive <?php echo count($connections); ?>, WHOWAS <?php echo count($whowas); ?>)</span></div>
		<div class="card-body p-0 uh-scroll">
		<?php if (!$connections && !$whowas) { ?>
			<p class="text-muted p-3 mb-0">Nothing recorded.</p>
		<?php } else { ?>
			<table class="table table-sm mb-0 uh-table">
				<thead><tr><th>Date</th><th>Event</th><th>Nick</th><th>User@host</th><th>IP</th><th>Account</th><th>Info</th></tr></thead>
				<tbody>
				<?php
				$rows = [];
				foreach ($whowas as $w)
					$rows[] = ["ts" => strtotime($w->logoff_time ?? "") ?: 0, "whowas" => $w];
				foreach (array_slice($connections, 0, 300) as $r)
					$rows[] = ["ts" => $r["ts"], "r" => $r];
				usort($rows, fn($a, $b) => $b["ts"] <=> $a["ts"]);
				foreach ($rows as $row) {
					if (isset($row["whowas"])) { $w = $row["whowas"]; ?>
					<tr>
						<td class="text-nowrap"><?php echo h(uh_time($row["ts"])); ?></td>
						<td><span class="badge badge-info">WHOWAS</span> <span class="small text-muted"><?php echo h($w->event ?? ""); ?></span></td>
						<td><?php echo uh_link("nick", $w->name ?? ""); ?></td>
						<td class="uh-wrap"><?php echo h(($w->user->username ?? "")."@".($w->hostname ?? "")); ?></td>
						<td><?php echo uh_link("ip", $w->ip ?? ""); ?></td>
						<td><?php echo uh_link("account", $w->user->account ?? ""); ?></td>
						<td class="small text-muted uh-wrap">online since <?php echo h(uh_time(strtotime($w->logon_time ?? "") ?: 0)); ?></td>
					</tr>
				<?php } else { $r = $row["r"]; ?>
					<tr title="<?php echo h($r["msg"]); ?>">
						<td class="text-nowrap"><?php echo h(uh_time($r["ts"])); ?></td>
						<td><?php echo uh_badge($r); ?></td>
						<td><?php echo uh_link("nick", $r["nick"]); ?></td>
						<td class="uh-wrap"><?php echo h($r["ident"]."@".$r["host"]); ?></td>
						<td><?php echo uh_link("ip", $r["ip"]); ?> <?php if ($r["country"]) echo '<span class="badge badge-light">'.h($r["country"]).'</span>'; ?></td>
						<td><?php echo uh_link("account", $r["account"]); ?></td>
						<td class="small text-muted uh-wrap"><?php echo h($r["reason"] !== "" ? $r["reason"] : $r["realname"]); ?></td>
					</tr>
				<?php } } ?>
				</tbody>
			</table>
		<?php } ?>
		</div>
	</div>

	<?php if ($nickchanges) { ?>
	<div class="card mb-3">
		<div class="card-header"><strong>Nick changes</strong></div>
		<div class="card-body p-0 uh-scroll">
			<table class="table table-sm mb-0 uh-table"><tbody>
			<?php foreach (array_slice($nickchanges, 0, 200) as $r) { ?>
				<tr><td class="text-nowrap"><?php echo h(uh_time($r["ts"])); ?></td><td class="uh-wrap"><?php echo h($r["msg"]); ?></td></tr>
			<?php } ?>
			</tbody></table>
		</div>
	</div>
	<?php } ?>

	</div>
	<div class="col-xl-5">

	<?php /* ---------- Related identities ---------- */ ?>
	<div class="card mb-3">
		<div class="card-header"><strong>Linked identities</strong></div>
		<div class="card-body">
		<?php
		$labels = ["nick" => "Nicks", "ident" => "Idents", "ip" => "IPs", "account" => "Accounts", "host" => "Hosts", "realname" => "Realnames", "country" => "Countries", "asn" => "ASN"];
		$any = false;
		foreach ($labels as $col => $label)
		{
			if (empty($known[$col]))
				continue;
			$any = true;
			uasort($known[$col], fn($a, $b) => $b[1] <=> $a[1]);
			echo '<div class="mb-2"><div class="small text-muted">'.h($label).'</div>';
			foreach (array_slice($known[$col], 0, 25, true) as $v => [$n, $ts])
			{
				$v = (string)$v;
				$inner = in_array($col, ["nick", "ip", "account"], true) ? uh_link($col, $v) : '<code>'.h($v).'</code>';
				echo '<span class="uh-chip" title="'.h(($n ? "$n event(s), " : "")."last ".uh_time($ts)).'">'.$inner.($n ? ' <span class="text-muted">'.$n.'</span>' : '').'</span>';
			}
			echo '</div>';
		}
		if (!$any)
			echo '<p class="text-muted mb-0">Nothing yet.</p>';
		?>
		</div>
	</div>

	<?php /* ---------- Notes ---------- */ ?>
	<div class="card mb-3">
		<div class="card-header"><strong>Moderation notes</strong> <span class="text-muted small">on <?php echo h($type); ?> <code><?php echo h($q); ?></code></span></div>
		<div class="card-body">
			<?php foreach ($notes as $n) { ?>
				<div class="uh-note">
					<div class="small text-muted d-flex justify-content-between">
						<span><?php echo h($n["by"]); ?> · <?php echo h(uh_time($n["ts"])); ?></span>
						<form method="post" class="d-inline" onsubmit="return confirm('Delete this note?');">
							<?php echo panel_csrf_field(); ?>
							<input type="hidden" name="action" value="delete_note">
							<input type="hidden" name="note_type" value="<?php echo h($type); ?>">
							<input type="hidden" name="note_value" value="<?php echo h($q); ?>">
							<input type="hidden" name="note_id" value="<?php echo h($n["id"]); ?>">
							<button type="submit" class="btn btn-link btn-sm p-0 text-danger">delete</button>
						</form>
					</div>
					<div class="uh-note-text"><?php echo nl2br(h($n["text"])); ?></div>
				</div>
			<?php } ?>
			<?php
			/* Notes made with the panel's own notes feature (read only) */
			if (class_exists("Notes")) {
				$pn = Notes::find([$type => $q]);
				foreach ($pn as $p)
					foreach ($p["notes"] ?? [] as $text) { ?>
						<div class="uh-note"><div class="small text-muted">panel note</div><div class="uh-note-text"><?php echo nl2br(h($text)); ?></div></div>
			<?php } } ?>
			<form method="post" class="mt-2">
				<?php echo panel_csrf_field(); ?>
				<input type="hidden" name="action" value="add_note">
				<input type="hidden" name="note_type" value="<?php echo h($type); ?>">
				<input type="hidden" name="note_value" value="<?php echo h($q); ?>">
				<textarea name="note" class="form-control mb-2" rows="3" placeholder="Add a note (warnings given, context, decisions...)"></textarea>
				<button type="submit" class="btn btn-sm btn-primary">Add note</button>
			</form>
		</div>
	</div>

	</div>
	</div>
<?php
}

/* ---------- Archive status ---------- */
$stats = UH::stats();
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$cron_url = ($https ? "https" : "http")."://".($_SERVER['HTTP_HOST'] ?? "localhost").$self."harvest.php?key=".$state["token"];
?>
<details class="card mb-5 uh-archive" <?php echo $q === "" ? "open" : ""; ?>>
	<summary class="card-header"><strong>Archive</strong>
		<span class="text-muted small">· <?php echo number_format($stats["count"]); ?> events · last archived <?php echo h(uh_ago($state["last_harvest"] ?? 0)); ?></span>
	</summary>
	<div class="card-body small">
		<p class="mb-2">
			UnrealIRCd only keeps its last 1000 log events in memory, which can be less than an hour on a busy network.
			This plugin copies them to <b><?php echo h(UH::use_sql() ? "the SQL table ".UH::table() : "data/user_history_events.php (bans and sanctions only, connections need the SQLDB plugin)"); ?></b>.
			It does this every <?php echo intdiv(UH::AUTO_HARVEST_EVERY, 60); ?> minutes while someone uses the panel. To miss nothing, also add a cron job:
		</p>
		<pre class="uh-pre" id="uh-cron">*/5 * * * * curl -fsS '<?php echo h($cron_url); ?>' >/dev/null</pre>
		<div class="d-flex flex-wrap align-items-center mb-2">
			<button type="button" class="btn btn-sm btn-outline-secondary mr-2 mb-1" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('uh-cron').textContent); this.textContent='Copied ✓';">Copy</button>
			<form method="post" class="d-inline mr-2 mb-1">
				<?php echo panel_csrf_field(); ?>
				<input type="hidden" name="action" value="harvest">
				<button type="submit" class="btn btn-sm btn-outline-primary">Archive now</button>
			</form>
			<form method="post" class="d-inline mb-1" onsubmit="return confirm('Create a new token? The current cron URL will stop working.');">
				<?php echo panel_csrf_field(); ?>
				<input type="hidden" name="action" value="regen_token">
				<button type="submit" class="btn btn-sm btn-outline-danger">New token</button>
			</form>
		</div>
		<p class="mb-2 text-muted">
			Oldest event: <?php echo h(uh_time($stats["oldest"] ?? 0)); ?> ·
			last run added <?php echo (int)($state["last_added"] ?? 0); ?> event(s).
			Channel joins and parts are not kept by UnrealIRCd, so only current channels can be shown.
		</p>
		<?php if (UH::use_sql()) { ?>
		<form method="post" class="form-inline">
			<?php echo panel_csrf_field(); ?>
			<input type="hidden" name="action" value="retention">
			<label class="mr-2">Keep connections</label>
			<input type="number" name="retention_connect" min="1" max="3650" class="form-control form-control-sm mr-1 uh-num" value="<?php echo (int)$state["retention_connect"]; ?>">
			<span class="mr-3">days</span>
			<label class="mr-2">Keep bans and sanctions</label>
			<input type="number" name="retention_sanction" min="1" max="3650" class="form-control form-control-sm mr-1 uh-num" value="<?php echo (int)$state["retention_sanction"]; ?>">
			<span class="mr-3">days</span>
			<button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
		</form>
		<?php } ?>
	</div>
</details>

<?php require_once "../../inc/footer.php";
