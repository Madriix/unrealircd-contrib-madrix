<?php

require_once "../../inc/common.php";
if (!current_user_can(PERMISSION_SPAMFILTER_TESTER))
{
	header("Location: ".get_config("base_url"));
	die();
}
require_once "../../inc/connection.php";
require_once "../../inc/header.php";

$base = get_config("base_url");
$self = $base."plugins/spamfilter_tester/";
$uh = class_exists("UH") ? $base."plugins/user_history/" : NULL;

$tab = ($_GET["tab"] ?? "test") === "new" ? "new" : "test";
$P = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
/* Opened from the "Test" button of the Spamfilter page: check that filter right away */
if (!$P && $tab === "new" && isset($_GET["pattern"]) && is_string($_GET["pattern"]))
{
	$P = ["pattern" => $_GET["pattern"], "type" => $_GET["type"] ?? "regex", "targets" => $_GET["targets"] ?? [], "use_archive" => "1"];
	$from_existing = true;
}
$val = fn($k, $d = "") => is_string($P[$k] ?? NULL) ? $P[$k] : $d;

$filters = [];
$rpc_error = NULL;
try {
	$filters = SFT::filters($rpc);
} catch (Throwable $e) {
	$rpc_error = $e->getMessage();
}

/** One existing filter, as table cells */
function sft_filter_cells($f) : string
{
	GLOBAL $uh;
	$id = (string)($f->id ?? ($f->spamfilter_id ?? ""));
	$idhtml = $id === "" ? "" : ($uh ? '<a href="'.h($uh."?type=banid&q=".urlencode($id)).'"><code>'.h($id).'</code></a>' : "<code>".h($id)."</code>");
	$targets = [];
	foreach (str_split((string)($f->spamfilter_targets ?? "")) as $c)
		if ($c !== "")
			$targets[] = '<span title="'.h(SFT::TARGETS[$c] ?? $c).'">'.h($c).'</span>';
	return "<td>$idhtml</td>"
		."<td class=\"sft-wrap\"><code>".h($f->name ?? "")."</code></td>"
		."<td>".h($f->match_type ?? "")."</td>"
		."<td class=\"text-nowrap\">".implode(" ", $targets)."</td>"
		."<td><span class=\"badge badge-info\">".h(implode(", ", SFT::actions($f)))."</span></td>"
		."<td class=\"sft-wrap\">".h($f->reason ?? "")."</td>"
		."<td class=\"text-right\">".h((string)($f->hits ?? ""))."</td>";
}
const SFT_FILTER_HEAD = "<th>ID</th><th>Pattern</th><th>Type</th><th>Targets</th><th>Action</th><th>Reason</th><th class=\"text-right\">Hits</th>";
?>
<link rel="stylesheet" href="<?php echo h($self); ?>spamfilter_tester.css?v=1.1">

<h4>Spamfilter Tester</h4>
<p class="text-muted mb-2">
	Check which spamfilters a message or a user would trigger, and try a new filter before you add it.
	Nothing is changed on the server: this page only reads the <?php echo count($filters); ?> spamfilters.
</p>
<?php if ($rpc_error) Message::Fail("Could not read the spamfilters: ".$rpc_error); ?>

<ul class="nav nav-tabs mb-3">
	<li class="nav-item"><a class="nav-link <?php echo $tab === "test" ? "active" : ""; ?>" href="?tab=test">Test a text</a></li>
	<li class="nav-item"><a class="nav-link <?php echo $tab === "new" ? "active" : ""; ?>" href="?tab=new">Try a new filter</a></li>
</ul>

<?php if ($tab === "test") {
	$target = $val("target", "c");
	if (!isset(SFT::TARGETS[$target]))
		$target = "c";
	$text = $val("text");
	$per_line = !$P || !empty($P["per_line"]);
	$logged_in = !empty($P["logged_in"]);
	$u = ["nick" => $val("u_nick"), "ident" => $val("u_ident"), "host" => $val("u_host"), "realname" => $val("u_realname")];
?>
<form method="post" action="?tab=test" class="mb-3">
	<?php echo panel_csrf_field(); ?>
	<div class="form-row">
		<div class="col-md-4 mb-2">
			<label class="small mb-1">Where the text is used</label>
			<select name="target" id="sft-target" class="form-control">
				<?php foreach (SFT::TARGETS as $k => $l) { ?>
					<option value="<?php echo h($k); ?>" <?php echo $k === $target ? "selected" : ""; ?>><?php echo h("$k — $l"); ?></option>
				<?php } ?>
			</select>
		</div>
		<div class="col-md-8 mb-2 d-flex align-items-end flex-wrap">
			<div class="custom-control custom-checkbox mr-4 mb-2">
				<input type="checkbox" class="custom-control-input" id="per_line" name="per_line" value="1" <?php echo $per_line ? "checked" : ""; ?>>
				<label class="custom-control-label" for="per_line">One message per line</label>
			</div>
			<div class="custom-control custom-checkbox mb-2">
				<input type="checkbox" class="custom-control-input" id="logged_in" name="logged_in" value="1" <?php echo $logged_in ? "checked" : ""; ?>>
				<label class="custom-control-label" for="logged_in">The user is logged in to an account</label>
			</div>
		</div>
	</div>
	<div id="sft-user" class="form-row" <?php echo $target === "u" ? "" : "hidden"; ?>>
		<?php foreach (["nick" => "Nick", "ident" => "Ident", "host" => "Host", "realname" => "Realname"] as $k => $l) { ?>
			<div class="col-md-3 mb-2"><input type="text" class="form-control" name="u_<?php echo $k; ?>" placeholder="<?php echo h($l); ?>" value="<?php echo h($u[$k]); ?>"></div>
		<?php } ?>
		<div class="col-12 small text-muted mb-2">Or paste full <code>nick!user@host:realname</code> strings below, one per line.</div>
	</div>
	<textarea name="text" class="form-control mb-2 sft-mono" rows="5" placeholder="Paste a message (or several, one per line)"><?php echo h($text); ?></textarea>
	<button type="submit" class="btn btn-primary">Test</button>
</form>

<?php
	if ($P)
	{
		$inputs = [];
		if ($target === "u" && $u["nick"] !== "")
			$inputs[] = SFT::user_string($u["nick"], $u["ident"] ?: "user", $u["host"] ?: "host", $u["realname"]);
		$text = str_replace("\r", "", $text);
		if ($text !== "")
			foreach (($per_line ? explode("\n", $text) : [$text]) as $l)
				if ($l !== "")
					$inputs[] = $l;
		if (!$inputs)
			Message::Info("Nothing to test.");
		foreach (array_slice($inputs, 0, 50) as $in)
		{
			[$matches, $others] = SFT::test_existing($filters, $target, $in, $logged_in);
			$applied = array_filter($matches, fn($m) => !$m["notes"]);
			?>
			<div class="card mb-3">
				<div class="card-header d-flex justify-content-between flex-wrap">
					<code class="sft-wrap"><?php echo h($in); ?></code>
					<span><?php
						if ($applied) echo '<span class="badge badge-danger">'.count($applied).' filter(s) match</span>';
						else if ($matches) echo '<span class="badge badge-warning">matches, but not applied</span>';
						else echo '<span class="badge badge-success">no filter matches</span>';
					?></span>
				</div>
				<?php if ($matches) { ?>
				<div class="card-body p-0">
					<table class="table table-sm mb-0 sft-table">
						<thead><tr><?php echo SFT_FILTER_HEAD; ?><th>Note</th></tr></thead>
						<tbody>
						<?php foreach ($matches as $m) { ?>
							<tr class="<?php echo $m["notes"] ? "table-warning" : "table-danger"; ?>">
								<?php echo sft_filter_cells($m["f"]); ?>
								<td class="small"><?php echo h(implode("; ", array_merge($m["notes"], $m["error"] ? ["regex error: ".$m["error"]] : []))); ?></td>
							</tr>
						<?php } ?>
						</tbody>
					</table>
				</div>
				<?php } ?>
				<?php if ($others) { ?>
				<details class="px-3 py-2 small">
					<summary><?php echo count($others); ?> other filter(s) match this text, but on other targets</summary>
					<table class="table table-sm mb-0 mt-2 sft-table">
						<thead><tr><?php echo SFT_FILTER_HEAD; ?></tr></thead>
						<tbody><?php foreach ($others as $m) echo "<tr>".sft_filter_cells($m["f"])."</tr>"; ?></tbody>
					</table>
				</details>
				<?php } ?>
			</div>
			<?php
		}
	}
?>
<script>
document.getElementById("sft-target").addEventListener("change", function () {
	document.getElementById("sft-user").hidden = this.value !== "u";
});
</script>

<?php } else { /* ---------------- Try a new filter ---------------- */
	$pattern = $val("pattern");
	$type = $val("type", "regex") === "simple" ? "simple" : "regex";
	$targets = [];
	foreach ((array)($P["targets"] ?? ["c", "p", "n", "N"]) as $t)
		if (is_string($t) && isset(SFT::TARGETS[$t]))
			$targets[] = $t;
	$should = $val("should_match");
	$shouldnt = $val("should_not_match");
	$use_archive = !$P || !empty($P["use_archive"]);
?>
<form method="post" action="?tab=new" class="mb-3">
	<?php echo panel_csrf_field(); ?>
	<div class="form-row">
		<div class="col-md-7 mb-2">
			<label class="small mb-1">Pattern</label>
			<input type="text" name="pattern" class="form-control sft-mono" value="<?php echo h($pattern); ?>" placeholder="e.g. (bit\.ly|tinyurl\.com)/\S+" required>
		</div>
		<div class="col-md-2 mb-2">
			<label class="small mb-1">Match type</label>
			<select name="type" class="form-control">
				<option value="regex" <?php echo $type === "regex" ? "selected" : ""; ?>>regex</option>
				<option value="simple" <?php echo $type === "simple" ? "selected" : ""; ?>>simple</option>
			</select>
		</div>
		<div class="col-md-3 mb-2 d-flex align-items-end">
			<?php if (SFT::archive_available()) { ?>
			<div class="custom-control custom-checkbox mb-2">
				<input type="checkbox" class="custom-control-input" id="use_archive" name="use_archive" value="1" <?php echo $use_archive ? "checked" : ""; ?>>
				<label class="custom-control-label" for="use_archive">Also test on the User History archive</label>
			</div>
			<?php } ?>
		</div>
	</div>
	<div class="mb-2">
		<span class="small mr-2">Targets:</span>
		<?php foreach (SFT::TARGETS as $k => $l) { ?>
			<div class="custom-control custom-checkbox custom-control-inline">
				<input type="checkbox" class="custom-control-input" id="t_<?php echo h($k); ?>" name="targets[]" value="<?php echo h($k); ?>" <?php echo in_array($k, $targets, true) ? "checked" : ""; ?>>
				<label class="custom-control-label" for="t_<?php echo h($k); ?>" title="<?php echo h($l); ?>"><?php echo h($k); ?></label>
			</div>
		<?php } ?>
	</div>
	<div class="form-row">
		<div class="col-md-6 mb-2">
			<label class="small mb-1">Should be caught (one per line)</label>
			<textarea name="should_match" class="form-control sft-mono" rows="4"><?php echo h($should); ?></textarea>
		</div>
		<div class="col-md-6 mb-2">
			<label class="small mb-1">Should NOT be caught (one per line)</label>
			<textarea name="should_not_match" class="form-control sft-mono" rows="4"><?php echo h($shouldnt); ?></textarea>
		</div>
	</div>
	<button type="submit" class="btn btn-primary">Check this filter</button>
</form>

<?php
	if ($P && $pattern !== "")
	{
		$err = $type === "regex" ? SFT::regex_error($pattern) : NULL;
		$msg_targets = array_values(array_diff($targets, ["u", "T", "R", "d"]));
		$lines = fn($s) => array_values(array_filter(array_map("trim", explode("\n", str_replace("\r", "", $s))), fn($x) => $x !== ""));

		if ($err)
		{
			Message::Fail("This regex does not compile: ".$err);
		}
		else
		{
			$warn = SFT::warnings($type, $pattern);
			[$ms, $serr] = SFT::speed($type, $pattern);
			if ($serr)
				$warn[] = "On a long text the regex stops with an error ($serr): it is far too slow. UnrealIRCd removes a spamfilter that takes more than 500 ms by default.";
			else if ($ms > 20)
				$warn[] = sprintf("Slow: up to %.0f ms on a long text. UnrealIRCd warns above 250 ms and removes the filter above 500 ms (default settings).", $ms);
			if (!$targets)
				$warn[] = "No target selected: the filter would never be checked.";

			/* Checks against the texts given, normal chat, and real data */
			$check = function(array $texts, string $target) use ($type, $pattern) {
				$hit = [];
				foreach ($texts as $t)
					if (SFT::match($type, $pattern, SFT::input($target, $t)) === true)
						$hit[] = $t;
				return $hit;
			};
			$tt = $msg_targets[0] ?? ($targets[0] ?? "c");
			$should_l = $lines($should);
			$shouldnt_l = $lines($shouldnt);
			$should_hit = $check($should_l, $tt);
			$shouldnt_hit = $check($shouldnt_l, $tt);
			$normal_hit = $msg_targets ? $check(SFT::NORMAL_LINES, $tt) : [];
			$dups = SFT::duplicates($filters, $type, $pattern);

			/* Users online, and archived connections ('u' target) */
			$online_hit = []; $online_n = 0;
			$arch_users_hit = []; $arch_users_n = 0;
			$spam_hit = []; $spam_n = 0;
			if (in_array("u", $targets, true))
			{
				try {
					$list = $rpc->user()->getAll(2);
					foreach (is_array($list) ? $list : [] as $x)
					{
						$online_n++;
						$s = SFT::user_string($x->name ?? "", $x->user->username ?? "", $x->hostname ?? "", $x->user->realname ?? "");
						if (SFT::match($type, $pattern, $s) === true)
							$online_hit[] = $s;
					}
				} catch (Throwable $e) { }
				if ($use_archive && SFT::archive_available())
				{
					foreach (SFT::archive_users(20000) as $r)
					{
						$arch_users_n++;
						$s = SFT::user_string($r["nick"], $r["ident"], $r["host"], $r["realname"]);
						if (SFT::match($type, $pattern, $s) === true)
							$arch_users_hit[] = $r + ["s" => $s];
					}
				}
			}
			if ($msg_targets && $use_archive && SFT::archive_available())
			{
				foreach (SFT::archive_spam(5000) as $r)
				{
					$spam_n++;
					if (SFT::match($type, $pattern, SFT::strip_codes($r["text"])) === true)
						$spam_hit[] = $r;
				}
			}

			$ok = function($b) { return $b ? '<span class="badge badge-success">OK</span>' : '<span class="badge badge-danger">✗</span>'; };
			?>
			<div class="card mb-3">
				<div class="card-header"><strong>Result</strong><?php if (!empty($from_existing)) echo ' <span class="text-muted small">for an existing filter, opened from the Spamfilter page. Add your own examples above and check again.</span>'; ?></div>
				<div class="card-body">
					<?php if ($warn) { ?>
						<div class="alert alert-warning mb-3"><?php echo implode("<br>", array_map("h", $warn)); ?></div>
					<?php } else { ?>
						<div class="alert alert-success mb-3">No problem found in the pattern itself.</div>
					<?php } ?>
					<div class="sft-stats mb-3">
						<?php if ($should_l) { ?><span>Should be caught: <b><?php echo count($should_hit)." / ".count($should_l); ?></b> <?php echo $ok(count($should_hit) === count($should_l)); ?></span><?php } ?>
						<?php if ($shouldnt_l) { ?><span>Should not be caught: <b><?php echo count($shouldnt_hit)." caught"; ?></b> <?php echo $ok(!$shouldnt_hit); ?></span><?php } ?>
						<?php if ($msg_targets) { ?><span>Normal chat lines caught: <b><?php echo count($normal_hit)." / ".count(SFT::NORMAL_LINES); ?></b> <?php echo $ok(!$normal_hit); ?></span><?php } ?>
						<?php if (in_array("u", $targets, true)) { ?><span>Users online caught: <b><?php echo count($online_hit)." / ".$online_n; ?></b> <?php echo $ok(!$online_hit); ?></span><?php } ?>
						<?php if ($arch_users_n) { ?><span>Archived connections caught: <b><?php echo count($arch_users_hit)." / ".$arch_users_n; ?></b></span><?php } ?>
						<?php if ($spam_n) { ?><span>Recent spam caught: <b><?php echo count($spam_hit)." / ".$spam_n; ?></b></span><?php } ?>
						<span>Speed: <b><?php echo sprintf("%.1f ms", $ms); ?></b> max</span>
					</div>

					<?php
					$lists = [
						["Should be caught, but is NOT", array_diff($should_l, $should_hit), "danger"],
						["Should NOT be caught, but is", $shouldnt_hit, "danger"],
						["Normal chat lines it catches", $normal_hit, "warning"],
						["Users online it catches (nick!user@host:realname)", $online_hit, "warning"],
					];
					foreach ($lists as [$title, $items, $cls]) if ($items) { ?>
						<div class="mb-3">
							<div class="small font-weight-bold text-<?php echo $cls; ?>"><?php echo h($title); ?> (<?php echo count($items); ?>)</div>
							<ul class="sft-list"><?php foreach (array_slice($items, 0, 50) as $x) echo "<li><code>".h($x)."</code></li>"; ?></ul>
						</div>
					<?php } ?>

					<?php if ($arch_users_hit) { ?>
						<div class="mb-3">
							<div class="small font-weight-bold text-warning">Archived connections it would have caught (<?php echo count($arch_users_hit); ?>)</div>
							<ul class="sft-list"><?php foreach (array_slice($arch_users_hit, 0, 50) as $r) {
								$link = $uh ? '<a href="'.h($uh."?type=nick&q=".urlencode($r["nick"])).'">'.h($r["nick"]).'</a> ' : "";
								echo "<li>$link<code>".h($r["s"])."</code> <span class=\"text-muted\">".h(date("Y-m-d H:i", (int)$r["ts"]))."</span></li>";
							} ?></ul>
						</div>
					<?php } ?>

					<?php if ($spam_hit) { ?>
						<details class="mb-3">
							<summary class="small font-weight-bold">Recent spam it would also catch (<?php echo count($spam_hit); ?>)</summary>
							<ul class="sft-list mt-1"><?php foreach (array_slice($spam_hit, 0, 50) as $r)
								echo "<li><code>".h($r["text"])."</code> <span class=\"text-muted\">caught by <code>".h($r["filter"])."</code></span></li>"; ?></ul>
						</details>
					<?php } ?>

					<?php if ($dups) { ?>
						<div class="small font-weight-bold mb-1">Similar existing filters</div>
						<table class="table table-sm sft-table mb-3">
							<thead><tr><?php echo SFT_FILTER_HEAD; ?><th></th></tr></thead>
							<tbody><?php foreach ($dups as [$f, $why]) echo "<tr>".sft_filter_cells($f)."<td class=\"small\">".h($why)."</td></tr>"; ?></tbody>
						</table>
					<?php } ?>

					<?php if (empty($from_existing)) { ?>
					<div class="small font-weight-bold mb-1">Command to add it (to copy into IRC, or use the Spamfilter page)</div>
					<pre class="sft-pre">/SPAMFILTER add -<?php echo h($type); ?> <?php echo h(implode("", $targets) ?: "c"); ?> block 0 <?php echo h("No_spam"); ?> <?php echo h($pattern); ?></pre>
					<p class="small text-muted mb-0">Change <code>block</code>, the duration <code>0</code> and the reason (spaces written as <code>_</code>) as needed.
					<a href="<?php echo h($base."server-bans/spamfilter.php"); ?>">Open the Spamfilter page</a></p>
					<?php } else { ?>
					<p class="small mb-0"><a href="<?php echo h($base."server-bans/spamfilter.php"); ?>">Back to the Spamfilter page</a></p>
					<?php } ?>
				</div>
			</div>
			<?php
		}
	}
} ?>

<p class="small text-muted">
	Matching follows UnrealIRCd 6: <b>simple</b> = wildcards on the whole text, case-insensitive, <code>_</code> also matches a space;
	<b>regex</b> = PCRE2, case-insensitive, UTF-8 without Unicode properties. Colors and other control codes are removed before matching,
	except for the user (u) target. Not checked here: <code>except</code> rules, ban exceptions (ELINE), IRCOps (always exempt)
	and the "confusables" input conversion.
</p>

<?php require_once "../../inc/footer.php";
