<?php

require_once "../../inc/common.php";
if (!current_user_can(PERMISSION_NETWORK_STATS))
{
	header("Location: ".get_config("base_url"));
	die();
}
require_once "../../inc/connection.php";
require_once "../../inc/header.php";

$self = get_config("base_url")."plugins/network_stats/";
$uh = class_exists("UH") ? get_config("base_url")."plugins/user_history/" : NULL;
$sql = NS::has_sql();

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
	if (($_POST["action"] ?? "") === "collect" && $sql)
	{
		NS::collect($rpc, true);
		Message::Success("Snapshot taken.");
	}
	else if (($_POST["action"] ?? "") === "regen_token")
	{
		$s = NS::state();
		$s["token"] = bin2hex(random_bytes(20));
		NS::save_state($s);
		Message::Warning("New token created: update your cron job.");
	}
}

/* Keep the history up to date when the page is opened */
if ($sql)
	NS::collect($rpc);

function ns_ago($ts) : string
{
	if (!$ts) return "never";
	$d = time() - $ts;
	if ($d < 90) return "$d s ago";
	if ($d < 5400) return round($d / 60)." min ago";
	if ($d < 172800) return round($d / 3600)." h ago";
	return round($d / 86400)." days ago";
}

/* ---------------- Live data ---------------- */

$live = ["users" => [], "channels" => [], "servers" => 0, "services" => 0];
$rpc_error = NULL;
try {
	$live = NS::live($rpc);
} catch (Throwable $e) {
	$rpc_error = $e->getMessage();
}
$users = $live["users"];

$bars = ["type" => [], "tls" => [], "tlsver" => [], "cipher" => [], "flags" => [], "groups" => [], "idents" => [], "asn" => [], "servers" => [], "ports" => []];
$countries = [];
$opers = 0;
$dashed = 0;
$inc = function (string $k, string $v, int $n = 1) use (&$bars) { $bars[$k][$v] = ($bars[$k][$v] ?? 0) + $n; };
foreach ($users as $u)
{
	$ws = NS::is_websocket($u);
	$wi = NS::is_webirc($u);
	$inc("type", $ws ? "Web (websocket)" : ($wi ? "WEBIRC gateway" : "IRC client (direct)"));
	if (NS::is_tls($u))
	{
		$inc("tls", "TLS");
		$cipher = (string)($u->tls->cipher ?? "");
		if ($cipher !== "")
		{
			$ver = explode("-", $cipher, 2)[0];
			$inc("tlsver", $ver);
			$inc("cipher", $cipher);
		}
	}
	else
		$inc("tls", "No TLS");
	if (!empty($u->user->account)) $inc("flags", "Logged in to an account");
	if (!empty($u->user->away_reason) || !empty($u->user->away_since)) $inc("flags", "Away");
	if (NS::is_oper($u)) { $inc("flags", "IRC operator"); $opers++; }
	if (!empty($u->user->reputation) && (int)$u->user->reputation < 25) $inc("flags", "Low reputation (< 25)");
	foreach (NS::groups($u) as $g)
		$inc("groups", $g);
	$ident = (string)($u->user->username ?? "");
	if (preg_match('/^([A-Za-z0-9]{1,4}-[A-Za-z0-9]{2,4})-/', $ident, $m))
	{
		$dashed++;
		$inc("idents", strtolower($m[1]));
	}
	if (!empty($u->geoip->asn))
		$inc("asn", "AS".$u->geoip->asn.(empty($u->geoip->asname) ? "" : " ".$u->geoip->asname));
	if (!empty($u->user->servername))
		$inc("servers", $u->user->servername);
	if (!empty($u->server_port))
		$inc("ports", "port ".$u->server_port);
	$cc = strtoupper((string)($u->geoip->country_code ?? ""));
	if ($cc !== "")
		$countries[$cc] = ($countries[$cc] ?? 0) + 1;
}
if ($dashed < count($users) * 0.3)
	$bars["idents"] = [];

/* ---------------- History ---------------- */

$series = ["d1" => [], "d7" => [], "d30" => []];
$peaks = [];
$first = 0;
$last = 0;
$hist = [];
$sql_error = NULL;
if ($sql)
{
	try {
		$series = [
			"d1" => NS::series(86400, 300),
			"d7" => NS::series(7 * 86400, 3600),
			"d30" => NS::series(30 * 86400, 3 * 3600),
		];
		$midnight = strtotime("today");
		$peaks = [
			"Today" => NS::peak($midnight),
			"7 days" => NS::peak(time() - 7 * 86400),
			"30 days" => NS::peak(time() - 30 * 86400),
			"Ever" => NS::peak(0),
		];
		$first = NS::first_snapshot();
		$last = NS::last_snapshot();
		$hist = NS::channel_history();
	} catch (Throwable $e) {
		$sql_error = $e->getMessage();
	}
}

/* ---------------- Channels ---------------- */

$chans = [];
foreach ($live["channels"] as $c)
{
	$h = $hist[$c["name"]] ?? [NULL, NULL, 0, 0, 0];
	$trend = NULL;
	if ($h[0] !== NULL && $h[1] !== NULL && max($h[0], $h[1]) >= 3)
		$trend = ($h[0] - $h[1]) / max($h[1], 1) * 100;
	$chans[] = $c + ["avg24" => $h[0], "avgprev" => $h[1], "peak7" => max($h[2], $c["real"]), "trend" => $trend,
	                 "registered" => str_contains($c["modes"], "r")];
}
usort($chans, fn($a, $b) => $b["real"] <=> $a["real"]);
$growing = array_filter($chans, fn($c) => $c["trend"] !== NULL && $c["trend"] >= 15);
usort($growing, fn($a, $b) => $b["trend"] <=> $a["trend"]);
$shrinking = array_filter($chans, fn($c) => $c["trend"] !== NULL && $c["trend"] <= -15);
usort($shrinking, fn($a, $b) => $a["trend"] <=> $b["trend"]);
$empty_reg = array_filter($chans, fn($c) => $c["registered"] && $c["real"] == 0);
$almost = array_filter($chans, fn($c) => $c["real"] == 1 || ($c["real"] == 0 && !$c["registered"]));
$live_names = array_flip(array_column($live["channels"], "name"));
$gone = [];
foreach ($hist as $name => $h)
	if (!isset($live_names[$name]))
		$gone[$name] = $h;
uasort($gone, fn($a, $b) => $b[4] <=> $a[4]);

$kpi = ["users" => count($users), "opers" => $opers, "channels" => count($live["channels"]), "servers" => $live["servers"]];

$state = NS::state();
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$cron_url = ($https ? "https" : "http")."://".($_SERVER['HTTP_HOST'] ?? "localhost").$self."collect.php?key=".$state["token"];

function ns_trend($t) : string
{
	if ($t === NULL) return '<span class="text-muted">—</span>';
	$cls = $t >= 15 ? "text-success" : ($t <= -15 ? "text-danger" : "text-muted");
	return '<span class="'.$cls.'">'.($t > 0 ? "+" : "").round($t).'%</span>';
}
/** Topic without IRC colors and other control codes */
function ns_plain(string $s) : string
{
	$s = preg_replace('/\x03(\d{1,2}(,\d{1,2})?)?|\x04([0-9a-fA-F]{6}(,[0-9a-fA-F]{6})?)?/', '', $s);
	return preg_replace('/[\x00-\x1F\x7F]/', '', $s);
}
function ns_num($v) : string
{
	return $v === NULL ? '<span class="text-muted">—</span>' : (string)round($v, 1);
}
?>
<link rel="stylesheet" href="<?php echo h($self); ?>network_stats.css?v=1.1">

<h4>Statistics</h4>
<?php
if ($rpc_error) Message::Fail("Could not read live data: ".$rpc_error);
if (!$sql) Message::Info("History (curves, peaks, channel trends) needs the SQLDB plugin. Live statistics still work.");
if ($sql_error) Message::Fail("Database error: ".$sql_error);
?>

<div class="ns-kpis mb-3">
	<div class="ns-kpi"><div class="ns-kpi-v"><?php echo $kpi["users"]; ?></div><div class="ns-kpi-l">users online</div></div>
	<div class="ns-kpi"><div class="ns-kpi-v"><?php echo $kpi["channels"]; ?></div><div class="ns-kpi-l">channels</div></div>
	<div class="ns-kpi"><div class="ns-kpi-v"><?php echo $kpi["opers"]; ?></div><div class="ns-kpi-l">IRC operators</div></div>
	<?php foreach ($peaks as $label => [$n, $ts]) if ($n) { ?>
		<div class="ns-kpi ns-kpi-peak" title="<?php echo h(date("Y-m-d H:i", $ts)); ?>">
			<div class="ns-kpi-v"><?php echo $n; ?></div>
			<div class="ns-kpi-l">peak <?php echo h(strtolower($label)); ?><br><span class="text-muted"><?php echo h(date($label === "Today" ? "H:i" : "d/m H:i", $ts)); ?></span></div>
		</div>
	<?php } ?>
</div>

<ul class="nav nav-pills ns-tabs mb-3" role="tablist">
	<li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#ns-activity" role="tab"><i class="fa-solid fa-chart-line"></i> Activity</a></li>
	<li class="nav-item"><a class="nav-link" data-toggle="tab" href="#ns-channels" role="tab"><i class="fa-solid fa-hashtag"></i> Channels</a></li>
	<li class="nav-item"><a class="nav-link" data-toggle="tab" href="#ns-geo" role="tab"><i class="fa-solid fa-earth-europe"></i> Map</a></li>
	<li class="nav-item"><a class="nav-link" data-toggle="tab" href="#ns-clients" role="tab"><i class="fa-solid fa-laptop"></i> Clients</a></li>
</ul>

<div class="tab-content">

<!-- ================= Activity ================= -->
<div class="tab-pane fade show active" id="ns-activity" role="tabpanel">
	<div class="card mb-3">
		<div class="card-header d-flex justify-content-between align-items-center flex-wrap">
			<span>
				<strong>Users, channels and opers</strong>
				<span class="ns-legend"><i style="background:#0d6efd"></i>Users <i style="background:#20a35a"></i>Channels <i style="background:#e6a100"></i>Opers <i style="background:#dc3545;border-radius:50%"></i>Peak</span>
			</span>
			<div class="btn-group btn-group-sm">
				<button type="button" class="btn btn-outline-secondary active" data-ns-period="d1">24 h</button>
				<button type="button" class="btn btn-outline-secondary" data-ns-period="d7">7 days</button>
				<button type="button" class="btn btn-outline-secondary" data-ns-period="d30">30 days</button>
			</div>
		</div>
		<div class="card-body"><div id="ns-chart" class="ns-chart-box"></div></div>
		<div class="card-footer small text-muted">
			A snapshot every 5 minutes<?php if ($first) echo ", since ".h(date("Y-m-d H:i", $first)); ?>.
			On 7 and 30 days, each point is an average (1 h or 3 h); hover to see the highest value too.
		</div>
	</div>
</div>

<!-- ================= Channels ================= -->
<div class="tab-pane fade" id="ns-channels" role="tabpanel">
	<div class="row">
		<div class="col-lg-4 mb-3">
			<div class="card h-100"><div class="card-header"><strong>Growing</strong> <span class="text-muted small">last 24 h vs. the week before</span></div>
			<div class="card-body small">
				<?php if (!$growing) echo '<span class="text-muted">'.($hist ? "None." : "Needs a few days of history.").'</span>';
				foreach (array_slice($growing, 0, 8) as $c) echo '<div class="d-flex justify-content-between"><span>'.h($c["name"]).'</span><span>'.ns_num($c["avgprev"]).' → '.ns_num($c["avg24"]).' '.ns_trend($c["trend"]).'</span></div>'; ?>
			</div></div>
		</div>
		<div class="col-lg-4 mb-3">
			<div class="card h-100"><div class="card-header"><strong>Emptying</strong> <span class="text-muted small">last 24 h vs. the week before</span></div>
			<div class="card-body small">
				<?php if (!$shrinking) echo '<span class="text-muted">'.($hist ? "None." : "Needs a few days of history.").'</span>';
				foreach (array_slice($shrinking, 0, 8) as $c) echo '<div class="d-flex justify-content-between"><span>'.h($c["name"]).'</span><span>'.ns_num($c["avgprev"]).' → '.ns_num($c["avg24"]).' '.ns_trend($c["trend"]).'</span></div>'; ?>
			</div></div>
		</div>
		<div class="col-lg-4 mb-3">
			<div class="card h-100"><div class="card-header"><strong>Abandoned</strong></div>
			<div class="card-body small">
				<div class="font-weight-bold">Registered (+r), nobody inside <span class="text-muted font-weight-normal">only services</span></div>
				<?php echo $empty_reg ? implode(", ", array_map(fn($c) => "<code>".h($c["name"])."</code>", $empty_reg)) : '<span class="text-muted">None.</span>'; ?>
				<div class="font-weight-bold mt-2">One user or less</div>
				<?php echo $almost ? implode(", ", array_map(fn($c) => "<code>".h($c["name"])."</code>", $almost)) : '<span class="text-muted">None.</span>'; ?>
				<div class="font-weight-bold mt-2">Gone in the last 30 days</div>
				<?php
				if (!$gone) echo '<span class="text-muted">None.</span>';
				foreach (array_slice($gone, 0, 15, true) as $name => $h)
					echo '<div class="d-flex justify-content-between"><code>'.h($name).'</code><span class="text-muted">last seen '.h(date("d/m H:i", $h[4])).'</span></div>';
				?>
			</div></div>
		</div>
	</div>

	<div class="card mb-3">
		<div class="card-header"><strong>All channels</strong> <span class="text-muted small">(click a column to sort; users = real users, services not counted)</span></div>
		<div class="card-body p-0">
			<table class="table table-sm table-hover mb-0 ns-table ns-sortable">
				<thead><tr>
					<th data-sort>Channel</th><th data-sort class="text-right">Users now</th><th data-sort class="text-right">Avg 24 h</th>
					<th data-sort class="text-right">Avg week before</th><th data-sort class="text-right">Trend</th><th data-sort class="text-right">Peak 7 d</th>
					<th data-sort>Modes</th><th>Topic</th>
				</tr></thead>
				<tbody>
				<?php foreach ($chans as $c) { ?>
					<tr>
						<td data-v="<?php echo h(strtolower($c["name"])); ?>"><a href="<?php echo h(get_config("base_url")."channels/details.php?chan=".urlencode($c["name"])); ?>"><?php echo h($c["name"]); ?></a><?php if ($c["registered"]) echo ' <span class="badge badge-light" title="registered">+r</span>'; ?></td>
						<td class="text-right" data-v="<?php echo $c["real"]; ?>"><b><?php echo $c["real"]; ?></b></td>
						<td class="text-right" data-v="<?php echo $c["avg24"] ?? -1; ?>"><?php echo ns_num($c["avg24"]); ?></td>
						<td class="text-right" data-v="<?php echo $c["avgprev"] ?? -1; ?>"><?php echo ns_num($c["avgprev"]); ?></td>
						<td class="text-right" data-v="<?php echo $c["trend"] ?? -9999; ?>"><?php echo ns_trend($c["trend"]); ?></td>
						<td class="text-right" data-v="<?php echo $c["peak7"]; ?>"><?php echo $c["peak7"]; ?></td>
						<td data-v="<?php echo h($c["modes"]); ?>"><code><?php echo h($c["modes"]); ?></code></td>
						<?php $topic = ns_plain($c["topic"]); ?>
						<td class="ns-topic" title="<?php echo h($topic); ?>"><?php echo h(mb_strimwidth($topic, 0, 70, "…")); ?></td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		</div>
	</div>
</div>

<!-- ================= Map ================= -->
<div class="tab-pane fade" id="ns-geo" role="tabpanel">
	<div class="card mb-3">
		<div class="card-header d-flex justify-content-between align-items-center flex-wrap">
			<strong>Where users come from</strong>
			<div class="btn-group btn-group-sm">
				<button type="button" class="btn btn-outline-secondary active" data-ns-map="live">Online now</button>
				<?php if ($uh) { ?><button type="button" class="btn btn-outline-secondary" data-ns-map="uh" title="From the User History archive: distinct IPs that connected">Connections, last 24 h</button><?php } ?>
			</div>
		</div>
		<div class="card-body">
			<div class="row">
				<div class="col-xl-8 mb-3"><div id="ns-map" class="ns-map"></div><div id="ns-map-note" class="small text-muted"></div></div>
				<div class="col-xl-4"><div id="ns-countries"></div></div>
			</div>
		</div>
		<div class="card-footer small text-muted">Countries come from UnrealIRCd's GeoIP. Small territories are not on the map but are in the list.</div>
	</div>
</div>

<!-- ================= Clients ================= -->
<div class="tab-pane fade" id="ns-clients" role="tabpanel">
	<div class="row">
		<div class="col-lg-6 mb-3"><div class="card h-100"><div class="card-header"><strong>How users connect</strong></div>
			<div class="card-body"><div data-ns-bars="type"></div><hr><div data-ns-bars="tls" data-color="#20a35a"></div></div></div></div>
		<div class="col-lg-6 mb-3"><div class="card h-100"><div class="card-header"><strong>Users</strong></div>
			<div class="card-body"><div data-ns-bars="flags" data-color="#6f42c1"></div><hr><div data-ns-bars="servers" data-color="#6c757d"></div><div data-ns-bars="ports" data-color="#adb5bd" class="mt-2"></div></div></div></div>
		<div class="col-lg-6 mb-3"><div class="card h-100"><div class="card-header"><strong>TLS versions and ciphers</strong></div>
			<div class="card-body"><div data-ns-bars="tlsver" data-color="#20a35a"></div><hr><div data-ns-bars="cipher" data-color="#7cc79c" data-limit="8"></div></div></div></div>
		<div class="col-lg-6 mb-3"><div class="card h-100"><div class="card-header"><strong>Security groups</strong></div>
			<div class="card-body"><div data-ns-bars="groups" data-color="#e6a100"></div></div></div></div>
		<?php if ($bars["idents"]) { ?>
		<div class="col-lg-6 mb-3"><div class="card h-100"><div class="card-header"><strong>Ident prefixes</strong> <span class="text-muted small">(often the website or gateway used)</span></div>
			<div class="card-body"><div data-ns-bars="idents" data-color="#d63384" data-limit="15"></div></div></div></div>
		<?php } ?>
		<div class="col-lg-6 mb-3"><div class="card h-100"><div class="card-header"><strong>Networks (ASN)</strong></div>
			<div class="card-body"><div data-ns-bars="asn" data-color="#0dcaf0" data-limit="15"></div></div></div></div>
	</div>
	<p class="small text-muted">
		Client versions (CTCP VERSION) are not available: UnrealIRCd does not keep them and they are not in its JSON-RPC.
		Types and TLS come from UnrealIRCd's own information on each user.
	</p>
</div>
</div>

<details class="card mb-5 ns-archive">
	<summary class="card-header"><strong>Collecting</strong>
		<span class="text-muted small">· last snapshot <?php echo h(ns_ago($last)); ?></span></summary>
	<div class="card-body small">
		<?php if ($sql) { ?>
		<p class="mb-2">A snapshot is taken every 5 minutes while someone uses the panel. So that the curves have no holes, add this cron job:</p>
		<pre class="ns-pre" id="ns-cron">*/5 * * * * curl -fsS '<?php echo h($cron_url); ?>' >/dev/null</pre>
		<div class="d-flex flex-wrap">
			<button type="button" class="btn btn-sm btn-outline-secondary mr-2 mb-1" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('ns-cron').textContent); this.textContent='Copied ✓';">Copy</button>
			<form method="post" class="d-inline mr-2 mb-1"><?php echo panel_csrf_field(); ?><input type="hidden" name="action" value="collect"><button type="submit" class="btn btn-sm btn-outline-primary">Snapshot now</button></form>
			<form method="post" class="d-inline mb-1" onsubmit="return confirm('Create a new token? The current cron URL will stop working.');"><?php echo panel_csrf_field(); ?><input type="hidden" name="action" value="regen_token"><button type="submit" class="btn btn-sm btn-outline-danger">New token</button></form>
		</div>
		<p class="text-muted mt-2 mb-0">Kept: snapshots <?php echo NS::KEEP_SNAPSHOTS; ?> days, channel sizes <?php echo NS::KEEP_CHANNELS; ?> days, in the SQL tables <?php echo h(NS::t("snapshots")); ?> and <?php echo h(NS::t("channels")); ?>.</p>
		<?php } else { ?>
		<p class="mb-0">Install the SQLDB plugin to keep history.</p>
		<?php } ?>
	</div>
</details>

<script>
window.jsVectorMap = window.jsVectorMap || { addMap: function (name, data) { window.NS_WORLD = data; } };
window.NS_DATA = <?php echo js_value([
	"series" => $series,
	"kpi" => $kpi,
	"bars" => $bars,
	"countries" => (object)$countries,
	"countries24" => (object)(NS::uh_countries() ?? []),
]); ?>;
</script>
<script src="<?php echo h($self); ?>world.js?v=1.0"></script>
<script src="<?php echo h($self); ?>network_stats.js?v=1.0"></script>

<?php require_once "../../inc/footer.php";
