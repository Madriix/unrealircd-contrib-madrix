<?php
require_once "../../inc/common.php";
require_once __DIR__ . "/lib.php";

if (!madrix_plugins::allowed())
{
	header("Location: " . get_config("base_url"));
	die();
}

/* The panel checks the CSRF token of every POST in common.php.
 * Older panels without that check get our own token. */
$mpm_own_csrf = !function_exists('panel_csrf_field');
if (session_status() !== PHP_SESSION_ACTIVE)
	@session_start();
if ($mpm_own_csrf && empty($_SESSION['mpm_token']))
	$_SESSION['mpm_token'] = bin2hex(random_bytes(32));

function mpm_csrf_field() : string
{
	GLOBAL $mpm_own_csrf;
	if (!$mpm_own_csrf)
		return panel_csrf_field();
	return '<input type="hidden" name="mpm_token" value="' . mpm_h($_SESSION['mpm_token']) . '">';
}

$manifest = mpm_load_manifest();

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
	if ($mpm_own_csrf && !hash_equals($_SESSION['mpm_token'], (string)($_POST['mpm_token'] ?? '')))
		die("Invalid form token, please reload the page.");

	$ok = [];
	$fail = [];
	$action = $_POST['action'] ?? '';
	$selected = is_array($_POST['plugins'] ?? null) ? array_values(array_filter($_POST['plugins'], 'is_string')) : [];
	/* Only plugins we know from GitHub */
	$selected = array_values(array_filter($selected, fn($n) => mpm_valid_name($n) && isset($manifest['plugins'][$n])));

	ignore_user_abort(true); /* closing the page does not stop an update halfway */
	@set_time_limit(300);
	$lock = mpm_lock();

	if (!$lock)
		$fail[] = is_writable(MPM_DATA) ? "Another change is still running, try again in a moment." : "PHP is not allowed to write the data/ folder of the panel.";
	elseif ($action === 'check')
	{
		$m = mpm_fetch_manifest($manifest, $err);
		if ($m === null)
			$fail[] = "Could not check for updates: $err";
		elseif (!mpm_write_data('manifest.php', $m))
			$fail[] = "Could not save the list in data/madrix_plugins/.";
		else {
			mpm_adopt($m);
			$ok[] = "Checked GitHub: " . count($m['plugins']) . " plugins found.";
		}
	}
	elseif (!$selected)
		$fail[] = "Tick at least one plugin first.";
	elseif ($action === 'install')
	{
		foreach ($selected as $name)
		{
			$had = is_file(mpm_dir($name) . "/$name.php");
			if (mpm_install($name, $manifest, $err))
				$ok[] = "$name " . $manifest['plugins'][$name]['version'] . ($had ? " updated." : " installed and enabled.");
			else
				$fail[] = "$name: $err.";
		}
	}
	elseif ($action === 'delete')
	{
		foreach ($selected as $name)
		{
			if (mpm_delete($name, $manifest, !empty($_POST['data']), $err, $kept))
				$ok[] = "$name deleted" . ($kept ? " ($kept file(s) of its own kept in plugins/$name/)" : "") . ".";
			else
				$fail[] = "$name: $err.";
		}
	}

	/* Load the page again: the menu then shows the plugins as they are now */
	$_SESSION['mpm_messages'] = [$ok, $fail];
	header("Location: " . get_config("base_url") . "plugins/madrix_plugins/", true, 303);
	die();
}

[$ok, $fail] = $_SESSION['mpm_messages'] ?? [[], []];
unset($_SESSION['mpm_messages']);

$badges = [
	'absent' => ['Not installed', 'badge-secondary'],
	'current' => ['Up to date', 'badge-success'],
	'update' => ['Update available', 'badge-warning'],
	'newer' => ['Newer than GitHub', 'badge-info'],
	'modified' => ['Modified here', 'badge-info'],
];

$rows = [];
$updates = 0;
foreach ($manifest['plugins'] ?? [] as $name => $p)
{
	$rows[$name] = mpm_status($name, $p);
	if ($rows[$name]['state'] === 'update')
		$updates++;
}

$repo = "https://github.com/" . MPM_REPO;
require_once UPATH . "/inc/header.php";
?>
<h4>Madrix Plugins</h4>
<p class="text-muted">
	Installs, updates and deletes the plugins published in
	<a href="<?php echo $repo; ?>/tree/<?php echo MPM_BRANCH; ?>/unrealircd-webpanel-plugins" target="_blank" rel="noopener">unrealircd-contrib-madrix / unrealircd-webpanel-plugins</a>.
</p>
<?php
if ($ok)
	Message::Success($ok);
if ($fail)
	Message::Fail($fail);
?>

<form method="post" class="mb-3 mpm-busy">
	<?php echo mpm_csrf_field(); ?>
	<input type="hidden" name="action" value="check">
	<button type="submit" class="btn btn-primary">Check for updates</button>
	<?php if ($manifest) { ?>
	<small class="ml-2">
		Last check: <?php echo mpm_h(date('Y-m-d H:i', (int)$manifest['checked'])); ?>
		&middot; GitHub commit
		<a href="<?php echo $repo; ?>/commit/<?php echo mpm_h($manifest['commit']); ?>" target="_blank" rel="noopener"><?php echo mpm_h(substr($manifest['commit'], 0, 7)); ?></a>
		(<?php echo mpm_h(substr($manifest['commit_date'], 0, 10)); ?>)
		&middot; <?php echo $updates ? "$updates update(s) available" : "no updates"; ?>
	</small>
	<?php } ?>
</form>

<?php if (!$rows) { ?>
	<p>Click <b>Check for updates</b> to list the plugins.</p>
<?php } else { ?>
<form method="post" id="mpm-form" class="mpm-busy">
	<?php echo mpm_csrf_field(); ?>
	<div class="table-responsive">
	<table class="table table-striped table-hover">
		<thead>
			<tr>
				<th style="width:1%"><input type="checkbox" id="mpm-all" title="Select all"></th>
				<th>Plugin</th>
				<th>Installed</th>
				<th>GitHub</th>
				<th>Status</th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ($rows as $name => $s) {
			$p = $manifest['plugins'][$name];
			[$label, $badge] = $badges[$s['state']];
			$details = [];
			foreach (['changed' => 'different', 'missing' => 'missing here', 'obsolete' => 'removed on GitHub'] as $k => $txt)
				foreach ($s[$k] as $f)
					$details[] = "$f ($txt)";
		?>
			<tr>
				<td><input type="checkbox" class="mpm-plugin" name="plugins[]" value="<?php echo mpm_h($name); ?>" id="mpm-<?php echo mpm_h($name); ?>"
					data-state="<?php echo $s['state']; ?>" data-enabled="<?php echo (int)$s['enabled']; ?>" data-own="<?php echo count($s['own']); ?>"
					data-local="<?php echo mpm_h($s['version']); ?>" data-remote="<?php echo mpm_h($p['version']); ?>"></td>
				<td>
					<label for="mpm-<?php echo mpm_h($name); ?>" class="mb-0"><b><?php echo mpm_h($p['name'] ?: $name); ?></b></label>
					<a class="ml-1" href="<?php echo $repo; ?>/tree/<?php echo mpm_h($manifest['commit']); ?>/<?php echo MPM_PREFIX . mpm_h($name); ?>" target="_blank" rel="noopener"><code><?php echo mpm_h($name); ?></code></a>
					<br><small class="text-muted"><?php echo mpm_h($p['description']); ?></small>
				</td>
				<td><?php echo $s['installed'] ? mpm_h($s['version'] ?: '?') : '<span class="text-muted">&mdash;</span>'; ?></td>
				<td><?php echo mpm_h($p['version'] ?: '?'); ?></td>
				<td>
					<span class="badge <?php echo $badge; ?>"><?php echo $label; ?></span>
					<?php if ($s['installed'] && !$s['enabled']) { ?><span class="badge badge-secondary">Disabled</span><?php } ?>
					<?php if ($details) { ?>
					<details><summary><small><?php echo count($details); ?> file(s)</small></summary><small><?php echo implode('<br>', array_map('mpm_h', $details)); ?></small></details>
					<?php } ?>
					<?php if ($s['own']) { ?>
					<details><summary><small><?php echo count($s['own']); ?> own file(s)</small></summary><small><?php echo implode('<br>', array_map('mpm_h', array_slice($s['own'], 0, 30))) . (count($s['own']) > 30 ? '<br>&hellip;' : ''); ?></small></details>
					<?php } ?>
					<?php if ($p['skipped']) { ?><br><small class="text-danger"><?php echo count($p['skipped']); ?> file(s) on GitHub have a type that is not installed</small><?php } ?>
				</td>
			</tr>
		<?php } ?>
		</tbody>
	</table>
	</div>
	<button type="submit" name="action" value="install" class="btn btn-success">Install / update selected</button>
	<button type="submit" name="action" value="delete" class="btn btn-danger">Delete selected</button>
	<label class="ml-2 mb-0"><input type="checkbox" name="data" value="1" id="mpm-data"> also delete their own files (settings, databases, themes you added)</label>
</form>
<script>
(function () {
	var form = document.getElementById('mpm-form');
	document.getElementById('mpm-all').addEventListener('change', function () {
		var on = this.checked;
		form.querySelectorAll('.mpm-plugin').forEach(function (c) { c.checked = on; });
	});

	/* Say exactly what is going to happen */
	function question(action, picked) {
		var lines = picked.map(function (c) {
			var d = c.dataset, n = c.value;
			if (action === 'install') {
				if (d.state === 'absent') return n + ': install ' + d.remote;
				if (d.state === 'current') return n + (d.enabled === '1' ? ': already up to date' : ': enable');
				if (d.state === 'newer') return n + ': GO BACK from ' + d.local + ' to ' + d.remote;
				if (d.state === 'modified') return n + ': replace your changes by the GitHub version';
				return n + ': update ' + d.local + ' to ' + d.remote;
			}
			return n + (d.own !== '0' && document.getElementById('mpm-data').checked ? ': and ' + d.own + ' own file(s)' : '');
		});
		var title = { install: 'Install / update these plugins?', 'delete': 'Delete these plugins?' }[action];
		return title + '\n\n' + lines.join('\n');
	}

	document.querySelectorAll('.mpm-busy').forEach(function (f) {
		f.addEventListener('submit', function (e) {
			if (f === form) {
				var picked = Array.prototype.slice.call(form.querySelectorAll('.mpm-plugin:checked'));
				if (picked.length && e.submitter && !confirm(question(e.submitter.value, picked))) {
					e.preventDefault();
					return;
				}
			}
			/* after the form data was collected, so the button's value is still sent */
			setTimeout(function () {
				document.querySelectorAll('.mpm-busy button').forEach(function (b) { b.disabled = true; });
				if (e.submitter) e.submitter.textContent = 'Please wait...';
			}, 0);
		});
	});
	/* "Back" in the browser must not show disabled buttons */
	window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
})();
</script>
<?php } ?>

<?php require_once UPATH . "/inc/footer.php"; ?>
