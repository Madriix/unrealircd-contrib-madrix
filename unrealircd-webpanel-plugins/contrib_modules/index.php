<?php

require_once "../../inc/common.php";
require_once "lib.php";
require_once "../../inc/header.php";

$force = isset($_GET['refresh']);
[$text, $error, $fetched] = contrib_modules_fetch($force);
$modules = $text ? contrib_modules_parse($text) : [];

function cm_get($mod, $key)
{
	return (isset($mod[$key]) && is_string($mod[$key])) ? $mod[$key] : "";
}
?>

<h4>UnrealIRCd Contrib Modules</h4>
<p class="text-muted">
	Third-party modules from
	<a href="https://github.com/unrealircd/unrealircd-contrib" target="_blank" rel="noopener">unrealircd-contrib</a>.
	Install one with <code>./unrealircd module install third/name</code>.
</p>

<?php if ($error) Message::Fail(h($error)); ?>

<?php if ($text) { ?>
<p>
	<span class="badge badge-primary"><?php echo count($modules); ?> modules</span>
	<small class="text-muted ml-2">List fetched <?php echo h(date("Y-m-d H:i", $fetched)); ?></small>
	<a class="btn btn-sm btn-outline-secondary ml-2" href="?refresh=1">Refresh</a>
</p>

<table id="contrib_list" class="table table-sm table-hover">
	<thead class="table-primary">
		<tr>
			<th>Module</th>
			<th>Description</th>
			<th>Version</th>
			<th>Author</th>
			<th>Updated</th>
			<th>Min. version</th>
			<th>Links</th>
		</tr>
	</thead>
	<tbody>
<?php foreach ($modules as $i => $mod) {
	$name = $mod['name'];
	$updated = cm_get($mod, 'last-updated');
	$updated_short = $updated ? substr($updated, 0, 10) : "";
	$doc = contrib_modules_safe_url(cm_get($mod, 'documentation'));
	$src = contrib_modules_safe_url(cm_get($mod, 'source'));
	$post = (isset($mod['post-install-text']) && is_array($mod['post-install-text'])) ? implode("\n", $mod['post-install-text']) : "";
	$trouble = cm_get($mod, 'troubleshooting');
?>
		<tr>
			<td class="text-nowrap">
				<button type="button" class="btn btn-sm btn-outline-primary py-0 mr-1 cm-copy"
					data-cmd="<?php echo h("./unrealircd module install " . $name); ?>"
					title="Copy install command">Copy</button>
				<code><?php echo h($name); ?></code>
			</td>
			<td><?php echo h(cm_get($mod, 'description')); ?></td>
			<td><?php echo h(cm_get($mod, 'version')); ?></td>
			<td><?php echo h(cm_get($mod, 'author')); ?></td>
			<td data-order="<?php echo h($updated); ?>"><?php echo h($updated_short); ?></td>
			<td><?php echo h(cm_get($mod, 'min-unrealircd-version')); ?></td>
			<td class="text-nowrap">
				<?php if ($doc) { ?><a href="<?php echo h($doc); ?>" target="_blank" rel="noopener noreferrer">Docs</a><?php } ?>
				<?php if ($src) { ?> · <a href="<?php echo h($src); ?>" target="_blank" rel="noopener noreferrer">Source</a><?php } ?>
				· <a href="#" data-toggle="modal" data-target="#cm_modal_<?php echo $i; ?>">Info</a>
				<div class="modal fade" id="cm_modal_<?php echo $i; ?>" tabindex="-1" role="dialog" aria-hidden="true">
					<div class="modal-dialog modal-lg" role="document">
						<div class="modal-content">
							<div class="modal-header">
								<h5 class="modal-title"><code><?php echo h($name); ?></code></h5>
								<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
							</div>
							<div class="modal-body text-wrap" style="white-space: normal;">
								<p><?php echo h(cm_get($mod, 'description')); ?></p>
								<p><b>Install:</b> <code>./unrealircd module install <?php echo h($name); ?></code></p>
								<?php if ($post) { ?>
									<p><b>After install:</b></p>
									<pre class="bg-light p-2" style="white-space: pre-wrap;"><?php echo h($post); ?></pre>
								<?php } ?>
								<?php if ($trouble) { ?>
									<p><b>Troubleshooting:</b> <?php echo h($trouble); ?></p>
								<?php } ?>
								<?php if (cm_get($mod, 'sha256sum')) { ?>
									<p class="small text-muted">SHA256: <code><?php echo h(cm_get($mod, 'sha256sum')); ?></code></p>
								<?php } ?>
							</div>
						</div>
					</div>
				</div>
			</td>
		</tr>
<?php } ?>
	</tbody>
</table>

<script>
$(document).ready(function () {
	/* Move modals out of the table so DataTables paging doesn't hide them */
	$('#contrib_list .modal').appendTo('body');
	/* Copy install command (delegated: works on every DataTables page) */
	function cm_copy_fallback(text) {
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild(ta);
		ta.select();
		var ok = false;
		try { ok = document.execCommand('copy'); } catch (e) {}
		document.body.removeChild(ta);
		return ok;
	}
	$('#contrib_list').on('click', '.cm-copy', function (e) {
		e.preventDefault();
		e.stopPropagation();
		var btn = $(this);
		var text = btn.attr('data-cmd');
		var done = function (ok) {
			btn.text(ok ? 'Copied!' : 'Failed')
				.toggleClass('btn-outline-primary', false)
				.toggleClass(ok ? 'btn-success' : 'btn-danger', true);
			setTimeout(function () {
				btn.text('Copy').removeClass('btn-success btn-danger').addClass('btn-outline-primary');
			}, 1500);
		};
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(function () { done(true); },
				function () { done(cm_copy_fallback(text)); });
		} else {
			done(cm_copy_fallback(text));
		}
	});

	$('#contrib_list').DataTable({
		'pageLength': 50,
		'order': [[0, 'asc']],
		'responsive': true,
	});
});
</script>
<?php } ?>

<?php require_once "../../inc/footer.php";
