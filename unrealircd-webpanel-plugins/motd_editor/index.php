<?php

require_once "../../inc/common.php";
if (!current_user_can(PERMISSION_MOTD_EDITOR))
{
	header("Location: ".get_config("base_url"));
	die();
}
require_once "../../inc/connection.php";
require_once "../../inc/header.php";

$data = MotdStore::load();
$token_was_set = !empty($data["token"]);
MotdStore::token($data);
if (!$token_was_set)
	MotdStore::save($data);

$me = unreal_get_current_user();
$me_name = $me ? $me->username : "?";
$can_rehash = current_user_can(PERMISSION_REHASH);

/* Current file */
$f = $_GET["f"] ?? ($_POST["f"] ?? "motd");
if (!MotdStore::valid_file($f))
	$f = "motd";

/* UnrealIRCd servers (services left out) */
$servers = [];
try {
	$list = $rpc->server()->getAll();
	if (is_array($list))
	{
		foreach ($list as $s)
		{
			if (!empty($s->server->ulined))
				continue;
			if (!isset($s->server->features->software) || !str_contains($s->server->features->software, "UnrealIRCd"))
				continue;
			$servers[$s->id] = $s->name;
		}
	}
} catch (Exception $e) {
	/* no list: rehash is simply not offered */
}
asort($servers);

/** Rehash a list of servers and show the result */
function motd_editor_rehash(array $ids, array $servers)
{
	GLOBAL $rpc;
	$ok = [];
	$fail = [];
	foreach ($ids as $id)
	{
		if (!is_string($id) || !isset($servers[$id]))
			continue;
		$name = $servers[$id];
		$r = $rpc->server()->rehash($id);
		if ($r && (!isset($r->success) || $r->success))
		{
			$ok[] = $name;
		} else {
			$why = [];
			if (isset($r->log) && is_array($r->log))
				foreach ($r->log as $l)
					if (($l->level ?? "") == "error")
						$why[] = $l->msg;
			if (empty($why))
				$why[] = $rpc->error ?? "unknown error";
			$fail[] = "$name: ".implode(" / ", $why);
		}
	}
	if (!empty($ok))
		Message::Success("Rehashed: ".implode(", ", $ok));
	if (!empty($fail))
		Message::Fail("Rehash failed:", $fail);
}

/* Actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
	$action = $_POST["action"] ?? "";
	$rehash = (isset($_POST["rehash"]) && is_array($_POST["rehash"]) && $can_rehash) ? $_POST["rehash"] : [];

	if ($action === "save" && isset($_POST["content"]) && is_string($_POST["content"]))
	{
		$content = MotdStore::from_editor($_POST["content"]);
		$changed = MotdStore::set($data, $f, $content, $me_name);
		if (!$changed)
			Message::Info(MotdStore::FILES[$f].": no changes.");
		else if (MotdStore::save($data))
		{
			Message::Success(MotdStore::FILES[$f]." saved.");
			do_log("MOTD Editor: $me_name changed $f");
		}
		else
			Message::Fail("Could not write data/motd_editor.php: make sure the web server can write to data/.");
		if (!empty($rehash))
			motd_editor_rehash($rehash, $servers);
	}
	else if ($action === "restore" && isset($_POST["idx"]) && is_numeric($_POST["idx"]))
	{
		$idx = (int)$_POST["idx"];
		if (isset($data["history"][$f][$idx]))
		{
			$content = (string)$data["history"][$f][$idx]["content"];
			if (MotdStore::set($data, $f, $content, $me_name) && MotdStore::save($data))
				Message::Success("Version restored. Rehash to send it to the servers.");
			else
				Message::Info("This version is already the current one.");
		}
	}
	else if ($action === "rehash")
	{
		motd_editor_rehash($rehash, $servers);
	}
	else if ($action === "regen_token")
	{
		$data["token"] = bin2hex(random_bytes(24));
		if (MotdStore::save($data))
			Message::Warning("New token created. Update the tld block on your servers before the next rehash, or they will keep their cached copy.");
	}
}

/* Public URL */
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$base = ($https ? "https" : "http")."://".$host.get_config("base_url")."plugins/motd_editor/serve.php";
$url = function($file) use ($base, $data) {
	return $base."?f=".$file."&key=".$data["token"];
};

$current = MotdStore::get($data, $f);
$meta = $data["files"][$f] ?? NULL;
$history = $data["history"][$f] ?? [];
$history_js = [];
foreach ($history as $h)
	$history_js[] = MotdStore::to_editor((string)($h["content"] ?? ""));

$plugin_url = get_config("base_url")."plugins/motd_editor/";
?>
<link rel="stylesheet" href="<?php echo h($plugin_url); ?>motd_editor.css?v=1.1">

<h4>MOTD Editor</h4>
<p class="text-muted mb-2">
	Edit the files your servers show to users, with IRC colors and a live preview.
	The servers fetch them from the panel by URL on the next rehash.
</p>

<ul class="nav nav-tabs mb-3">
<?php foreach (MotdStore::FILES as $k => $label) {
	$set = isset($data["files"][$k]); ?>
	<li class="nav-item">
		<a class="nav-link <?php echo $k === $f ? "active" : ""; ?>" href="?f=<?php echo h($k); ?>">
			<?php echo h($label); ?><?php if (!$set) echo ' <span class="badge badge-secondary">empty</span>'; ?>
		</a>
	</li>
<?php } ?>
</ul>

<form method="post" id="motd-form" action="?f=<?php echo h($f); ?>">
<?php echo panel_csrf_field(); ?>
<input type="hidden" name="f" value="<?php echo h($f); ?>">
<input type="hidden" name="action" value="save">

<div class="row">
	<div class="col-xl-6 mb-3">
		<div class="btn-toolbar mb-2 motd-toolbar" role="toolbar">
			<div class="btn-group btn-group-sm mr-2">
				<button type="button" class="btn btn-outline-dark" data-code="2"  title="Bold (Ctrl+B)"><b>B</b></button>
				<button type="button" class="btn btn-outline-dark" data-code="29" title="Italic (Ctrl+I)"><i>I</i></button>
				<button type="button" class="btn btn-outline-dark" data-code="31" title="Underline (Ctrl+U)"><u>U</u></button>
				<button type="button" class="btn btn-outline-dark" data-code="30" title="Strikethrough"><s>S</s></button>
				<button type="button" class="btn btn-outline-dark" data-code="17" title="Monospace"><code>M</code></button>
				<button type="button" class="btn btn-outline-dark" data-code="22" title="Reverse (Ctrl+R)">⇄</button>
			</div>
			<div class="btn-group btn-group-sm mr-2">
				<button type="button" class="btn btn-outline-dark" id="motd-color-btn" title="Color (Ctrl+K)">🎨 Color</button>
				<button type="button" class="btn btn-outline-dark" data-code="15" title="End all formatting (Ctrl+O)">⌀ Reset</button>
			</div>
			<div class="btn-group btn-group-sm mr-2">
				<button type="button" class="btn btn-outline-secondary" id="motd-strip" title="Remove all formatting from the selected text (or from the whole text)">Strip</button>
				<button type="button" class="btn btn-outline-secondary" id="motd-import" title="Load a .motd / .txt file">Import</button>
				<button type="button" class="btn btn-outline-secondary" id="motd-export" title="Download the raw file">Export</button>
			</div>
			<input type="file" id="motd-file" accept=".motd,.rules,.txt,text/plain" hidden>
		</div>

		<div id="motd-palette" class="card p-2 mb-2" hidden>
			<div class="small mb-1">Click: text color — Shift+click or right-click: background color</div>
			<div id="motd-swatches"></div>
			<div class="d-flex align-items-center mt-2 small">
				<span class="mr-2">Text: <span id="motd-fg" class="motd-pick">—</span></span>
				<span class="mr-3">Background: <span id="motd-bg" class="motd-pick">—</span></span>
				<button type="button" class="btn btn-sm btn-primary mr-1" id="motd-color-insert">Insert</button>
				<button type="button" class="btn btn-sm btn-light" id="motd-color-cancel">Cancel</button>
			</div>
		</div>

		<textarea name="content" id="motd-text" class="form-control" rows="22" spellcheck="false"><?php echo h(MotdStore::to_editor($current)); ?></textarea>

		<div class="d-flex justify-content-between small text-muted mt-1">
			<span id="motd-stats"></span>
			<span>␂ bold · ␃ color · ␝ italic · ␟ underline · ␞ strike · ␖ reverse · ␏ reset</span>
		</div>
		<div id="motd-warnings" class="small text-danger"></div>
	</div>

	<div class="col-xl-6 mb-3">
		<div class="d-flex justify-content-between align-items-center mb-2">
			<strong>Preview</strong>
			<div class="btn-group btn-group-sm btn-group-toggle">
				<button type="button" class="btn btn-outline-secondary" id="motd-theme">Light / dark</button>
				<button type="button" class="btn btn-outline-secondary" id="motd-prefix" title="Show it like an IRC client does ('- ' in front of each line)">Client style</button>
			</div>
		</div>
		<div id="motd-preview" class="motd-preview dark"></div>
	</div>
</div>

<div class="card mb-3">
	<div class="card-body py-2">
		<div class="d-flex flex-wrap align-items-center">
			<button type="submit" class="btn btn-primary mr-3 mb-1">Save</button>
			<?php if ($can_rehash && !empty($servers)) { ?>
				<span class="mr-2 mb-1">then rehash:</span>
				<?php foreach ($servers as $id => $name) { ?>
					<div class="custom-control custom-checkbox mr-3 mb-1">
						<input type="checkbox" class="custom-control-input motd-rehash" name="rehash[]" value="<?php echo h($id); ?>" id="rh-<?php echo h($id); ?>">
						<label class="custom-control-label" for="rh-<?php echo h($id); ?>"><?php echo h($name); ?></label>
					</div>
				<?php } ?>
				<button type="button" class="btn btn-sm btn-link mb-1" id="motd-rehash-all">select all</button>
			<?php } else if (!$can_rehash) { ?>
				<span class="text-muted small">You don't have the rehash permission: someone who does will need to rehash.</span>
			<?php } ?>
			<span class="ml-auto small text-muted mb-1">
				<?php if ($meta) echo "Last changed: ".h(date("Y-m-d H:i", (int)$meta["updated"]))." by ".h($meta["by"]); else echo "Never saved"; ?>
			</span>
		</div>
	</div>
</div>
</form>

<div class="row">
	<div class="col-xl-6 mb-3">
		<div class="card h-100">
			<div class="card-header"><strong>History</strong> <span class="text-muted small">(<?php echo MotdStore::HISTORY_MAX; ?> latest versions)</span></div>
			<div class="card-body p-0">
			<?php if (empty($history)) { ?>
				<p class="text-muted p-3 mb-0">No older versions yet.</p>
			<?php } else { ?>
				<table class="table table-sm mb-0">
					<thead><tr><th>Date</th><th>By</th><th>Lines</th><th></th></tr></thead>
					<tbody>
					<?php foreach ($history as $i => $hv) { ?>
						<tr>
							<td><?php echo h(date("Y-m-d H:i", (int)($hv["updated"] ?? 0))); ?></td>
							<td><?php echo h($hv["by"] ?? "?"); ?></td>
							<td><?php echo substr_count((string)$hv["content"], "\n") + 1; ?></td>
							<td class="text-right text-nowrap">
								<button type="button" class="btn btn-sm btn-outline-secondary motd-load" data-idx="<?php echo (int)$i; ?>" title="Load into the editor without saving">View</button>
								<form method="post" action="?f=<?php echo h($f); ?>" class="d-inline">
									<?php echo panel_csrf_field(); ?>
									<input type="hidden" name="f" value="<?php echo h($f); ?>">
									<input type="hidden" name="action" value="restore">
									<input type="hidden" name="idx" value="<?php echo (int)$i; ?>">
									<button type="submit" class="btn btn-sm btn-outline-primary">Restore</button>
								</form>
							</td>
						</tr>
					<?php } ?>
					</tbody>
				</table>
			<?php } ?>
			</div>
		</div>
	</div>

	<div class="col-xl-6 mb-3">
		<div class="card h-100">
			<div class="card-header"><strong>Configuration UnrealIRCd</strong> <span class="text-muted small">(once, on each server)</span></div>
			<div class="card-body">
				<p class="small mb-2">Add this block to <code>unrealircd.conf</code>, then rehash.
				If the panel becomes unreachable, UnrealIRCd keeps its last cached copy.</p>
<?php $saved = array_keys(array_intersect_key(MotdStore::FILES, $data["files"])); ?>
<?php if (empty($saved)) { ?>
				<p class="alert alert-info small">Save at least one file first: the block to copy will appear here.</p>
				<pre class="motd-conf" id="motd-conf" hidden></pre>
<?php } else { ?>
<pre class="motd-conf" id="motd-conf">tld {
	mask *;
<?php foreach ($saved as $k) {
	echo "\t".str_pad($k, 9)." \"".h($url($k))."\";\n";
} ?>
}</pre>
				<p class="small text-muted mb-2">Only files that have been saved are listed: a missing file would make the rehash fail. Copy the block again if you add a file.</p>
<?php } ?>
				<div class="d-flex flex-wrap">
					<button type="button" class="btn btn-sm btn-outline-secondary mr-2 mb-1" id="motd-copy-conf">Copy</button>
					<a class="btn btn-sm btn-outline-secondary mr-2 mb-1" target="_blank" rel="noopener" href="<?php echo h($url($f)); ?>">Test the <?php echo h(MotdStore::FILES[$f]); ?> URL</a>
					<form method="post" action="?f=<?php echo h($f); ?>" class="d-inline" onsubmit="return confirm('Create a new token? The current URLs will stop working.');">
						<?php echo panel_csrf_field(); ?>
						<input type="hidden" name="action" value="regen_token">
						<button type="submit" class="btn btn-sm btn-outline-danger mb-1">New token</button>
					</form>
				</div>
				<p class="small text-muted mt-2 mb-0">
					The token in the URL is the only protection: do not share it.
					The servers get the text saved here; a file is only served once it has been saved.
				</p>
			</div>
		</div>
	</div>
</div>

<script>
	const MOTD_HISTORY = <?php echo js_value($history_js); ?>;
	const MOTD_FILENAME = <?php echo js_value("ircd.".$f); ?>;
</script>
<script src="<?php echo h($plugin_url); ?>motd_editor.js?v=1.1"></script>

<?php require_once "../../inc/footer.php";
