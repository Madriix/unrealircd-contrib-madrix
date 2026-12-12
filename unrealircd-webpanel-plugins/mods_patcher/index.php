<?php
require_once "../../inc/common.php";
require_once __DIR__ . "/lib.php";

if (!mods_patcher::allowed())
{
	header("Location: " . get_config("base_url"));
	die();
}

/* The panel checks the CSRF token of every POST in common.php.
 * Older panels without that check get our own token. */
$mp_own_csrf = !function_exists('panel_csrf_field');
if ($mp_own_csrf)
{
	if (session_status() !== PHP_SESSION_ACTIVE)
		@session_start();
	if (empty($_SESSION['mods_patcher_token']))
		$_SESSION['mods_patcher_token'] = bin2hex(random_bytes(32));
}
function mp_csrf_field() : string
{
	GLOBAL $mp_own_csrf;
	if (!$mp_own_csrf)
		return panel_csrf_field();
	return '<input type="hidden" name="mp_token" value="' . mp_h($_SESSION['mods_patcher_token']) . '">';
}

$ok = [];
$fail = [];
$manifest = mp_load_manifest();

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
	if ($mp_own_csrf && !hash_equals($_SESSION['mods_patcher_token'], (string)($_POST['mp_token'] ?? '')))
		die("Invalid form token, please reload the page.");

	$action = $_POST['action'] ?? '';
	$selected = isset($_POST['files']) && is_array($_POST['files']) ? array_values(array_filter($_POST['files'], 'is_string')) : [];

	if ($action === 'check')
	{
		$m = mp_fetch_manifest($err);
		if ($m === null)
			$fail[] = "Could not check for updates: $err";
		else {
			mp_save_manifest($m);
			$manifest = $m;
			$ok[] = "Checked GitHub: " . count($m['files']) . " mod file(s) found.";
		}
	}
	elseif (($action === 'install' || $action === 'restore') && !$selected)
	{
		$fail[] = "Tick at least one file first.";
	}
	elseif ($action === 'install')
	{
		if (!$manifest)
			$fail[] = "Click \"Check for updates\" first.";
		else foreach ($selected as $target)
		{
			if (!isset($manifest['files'][$target]))
				continue;
			if (mp_install($target, $manifest, $err, $backup))
				$ok[] = "$target installed" . ($backup ? " (previous version kept as $backup)" : "") . ".";
			else
				$fail[] = "$target: $err" . ($backup ? " (backup $backup was created)" : "");
		}
	}
	elseif ($action === 'restore')
	{
		$chosen = isset($_POST['backup']) && is_array($_POST['backup']) ? $_POST['backup'] : [];
		foreach ($selected as $target)
		{
			if (!mp_valid_target($target))
				continue;
			$name = $chosen[$target] ?? '';
			if (!is_string($name) || $name === '')
			{
				$fail[] = "$target: no backup to restore.";
				continue;
			}
			if (mp_restore($target, $name, $err, $backup))
				$ok[] = "$target restored from $name" . ($backup ? " (the version it replaced is kept as $backup)" : "") . ".";
			else
				$fail[] = "$target: $err";
		}
	}
}

/* Files to show: every mod known from GitHub */
$rows = [];
if ($manifest)
	foreach ($manifest['files'] as $target => $mod)
		$rows[$target] = $mod;

require_once UPATH . "/inc/header.php";
?>
<h4>Mods Patcher</h4>
<p class="text-muted">
	Installs the files published in
	<a href="https://github.com/<?php echo MP_REPO; ?>/tree/<?php echo MP_BRANCH; ?>/unrealircd-webpanel-mods" target="_blank" rel="noopener">unrealircd-contrib-madrix / unrealircd-webpanel-mods</a>.
	Before a file is replaced, the current one is kept next to it as <code>file.YYYYMMDD.bak</code>.
</p>
<?php
if ($ok)
	Message::Success($ok);
if ($fail)
	Message::Fail($fail);
?>

<form method="post" class="mb-3">
	<?php echo mp_csrf_field(); ?>
	<input type="hidden" name="action" value="check">
	<button type="submit" class="btn btn-primary">Check for updates</button>
	<?php if ($manifest) { ?>
	<small class="ml-2">
		Last check: <?php echo mp_h(date('Y-m-d H:i', (int)$manifest['checked'])); ?>
		&middot; GitHub commit
		<a href="https://github.com/<?php echo MP_REPO; ?>/commit/<?php echo mp_h($manifest['commit']); ?>" target="_blank" rel="noopener"><?php echo mp_h(substr($manifest['commit'], 0, 7)); ?></a>
		<?php if (!empty($manifest['commit_date'])) echo '(' . mp_h(substr($manifest['commit_date'], 0, 10)) . ')'; ?>
	</small>
	<?php } ?>
</form>

<?php if (!$rows) { ?>
	<p>Click <b>Check for updates</b> to list the available mods.</p>
<?php } else { ?>
<form method="post" id="mp-form">
	<?php echo mp_csrf_field(); ?>
	<div class="table-responsive">
	<table class="table table-striped table-hover">
		<thead>
			<tr>
				<th style="width:1%"><input type="checkbox" id="mp-all" title="Select all"></th>
				<th>File</th>
				<th>Mod</th>
				<th>Status</th>
				<th>Backups</th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ($rows as $target => $mod) {
			[$label, $badge, $update] = mp_status($target, $mod);
			$backups = mp_backups($target);
			$writable = mp_writable($target);
			$id = 'mp-' . md5($target);
		?>
			<tr>
				<td><input type="checkbox" class="mp-file" name="files[]" value="<?php echo mp_h($target); ?>" id="<?php echo $id; ?>" <?php if (!$writable) echo 'disabled'; ?>></td>
				<td><label for="<?php echo $id; ?>" class="mb-0"><code><?php echo mp_h($target); ?></code></label></td>
				<td><a href="https://github.com/<?php echo MP_REPO; ?>/tree/<?php echo mp_h($manifest['commit']); ?>/<?php echo mp_h($mod['folder']); ?>" target="_blank" rel="noopener"><?php echo mp_h(basename($mod['folder'])); ?></a></td>
				<td>
					<span class="badge <?php echo $badge; ?>"><?php echo mp_h($label); ?></span>
					<?php if (!$writable) { ?><br><small class="text-danger">Not writable by PHP</small><?php } ?>
				</td>
				<td>
				<?php if ($backups) { ?>
					<select name="backup[<?php echo mp_h($target); ?>]" class="custom-select custom-select-sm" style="width:auto">
					<?php foreach ($backups as $b) { ?>
						<option value="<?php echo mp_h($b['name']); ?>"><?php echo mp_h($b['label']); ?></option>
					<?php } ?>
					</select>
				<?php } else { ?>
					<span class="text-muted">&mdash;</span>
				<?php } ?>
				</td>
			</tr>
		<?php } ?>
		</tbody>
	</table>
	</div>
	<button type="submit" name="action" value="install" class="btn btn-success"
		onclick="return confirm('Install the latest version of the selected files? The current files are kept as .bak.');">Update selected</button>
	<button type="submit" name="action" value="restore" class="btn btn-secondary"
		onclick="return confirm('Restore the selected files from the chosen backup? The current files are kept as .bak too.');">Restore selected</button>
</form>
<script>
document.getElementById('mp-all').addEventListener('change', function () {
	var on = this.checked;
	document.querySelectorAll('.mp-file:not(:disabled)').forEach(function (c) { c.checked = on; });
});
</script>
<?php } ?>

<?php require_once UPATH . "/inc/footer.php"; ?>
