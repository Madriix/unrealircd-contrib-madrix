<?php
require_once "../../inc/common.php";

if (!current_user_can(PERMISSION_BAN_USERS))
{
	header("Location: ".get_config("base_url"));
	die();
}

require_once "../../inc/header.php";
require_once "../../inc/connection.php";

$nick   = trim($_POST['nick'] ?? ($_GET['nick'] ?? ""));
$reason = trim($_POST['reason'] ?? "");
$method = (($_POST['eject_method'] ?? "quit") === "kill") ? "kill" : "quit";

/* Handle the form (the panel's header adds and checks the CSRF token) */
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
	if ($nick === "" || $reason === "")
	{
		Message::Fail(user_eject::t("missing"));
	}
	else if (!($target = $rpc->user()->get($nick)))
	{
		Message::Fail(user_eject::t("not_found")." ".$nick);
	}
	else
	{
		$who = $target->name . " (" . ($target->user->username ?? "*") . "@" . ($target->hostname ?? "*") . ")";
		/* Use the UID so a nick change in between cannot hit someone else */
		if ($method === "kill")
			$ok = $rpc->user()->kill($target->id, $reason);
		else
			$ok = $rpc->user()->quit($target->id, $reason);

		if ($ok)
		{
			Message::Success($who." ".user_eject::t($method === "kill" ? "ok_kill" : "ok_quit")." ".$reason);
			do_log("Eject User: user.$method on $who, reason: $reason");
			$nick = "";
			$reason = "";
		}
		else
		{
			Message::Fail(user_eject::t("fail")." ".$target->name.": ".$rpc->error);
		}
	}
}

/* Online users, for the drop-down list (same call as the panel's Users page) */
$users = $rpc->user()->getAll();
if (!is_array($users))
	$users = [];
usort($users, function($a, $b) { return strcasecmp($a->name, $b->name); });
$names = array_map(function($u) { return $u->name; }, $users);
?>

<h4><?php echo h(user_eject::t("title")); ?></h4>
<p class="text-muted"><?php echo h(user_eject::t("intro")); ?>
	(<?php echo count($users)." ".h(user_eject::t("online")); ?>)</p>

<form method="post" action="index.php" style="max-width: 640px"
      onsubmit="return confirm(<?php echo h(json_encode(user_eject::t("confirm"))); ?> + ' ' + this.elements['nick'].value);">
	<input type="hidden" name="csrf_token" value="<?php echo h(panel_csrf_token()); ?>">
	<div class="form-group mb-3">
		<label for="ue_nick"><?php echo h(user_eject::t("nick")); ?></label>
		<input type="text" class="form-control" id="ue_nick" name="nick"
		       value="<?php echo h($nick); ?>" required autocomplete="off" spellcheck="false">
		<small class="form-text text-muted"><?php echo h(user_eject::t("hint")); ?></small>
	</div>

	<script>
	/* IRC-style nick completion: type the start of a nick, press Tab to
	 * complete, Tab again for the next match, Shift+Tab for the previous one.
	 * With no match, Tab moves to the next field as usual.
	 */
	(function () {
		var NICKS = <?php echo json_encode(array_values($names), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
		var input = document.getElementById('ue_nick');
		var matches = [], pos = -1, last = null;

		input.addEventListener('keydown', function (e) {
			if (e.key !== 'Tab')
				return;
			/* Continue cycling only if the field still holds our last completion */
			if (last === null || input.value !== last) {
				var prefix = input.value.trim().toLowerCase();
				if (prefix === '')
					return;
				matches = NICKS.filter(function (n) { return n.toLowerCase().indexOf(prefix) === 0; });
				pos = -1;
				if (matches.length === 0)
					return;
			}
			e.preventDefault();
			pos = e.shiftKey ? (pos <= 0 ? matches.length - 1 : pos - 1)
			                 : (pos + 1) % matches.length;
			input.value = last = matches[pos];
		});
		input.addEventListener('input', function () { last = null; });
	})();
	</script>

	<div class="form-group mb-3">
		<label for="ue_reason"><?php echo h(user_eject::t("reason")); ?></label>
		<input type="text" class="form-control" id="ue_reason" name="reason" maxlength="300"
		       value="<?php echo h($reason !== "" ? $reason : user_eject::t("default_reason")); ?>" required>
	</div>

	<div class="form-group mb-3">
		<label><?php echo h(user_eject::t("method")); ?></label>
		<div class="form-check">
			<input class="form-check-input" type="radio" name="eject_method" id="ue_quit" value="quit" <?php echo $method === "quit" ? "checked" : ""; ?>>
			<label class="form-check-label" for="ue_quit"><?php echo h(user_eject::t("quit")); ?></label>
		</div>
		<div class="form-check">
			<input class="form-check-input" type="radio" name="eject_method" id="ue_kill" value="kill" <?php echo $method === "kill" ? "checked" : ""; ?>>
			<label class="form-check-label" for="ue_kill"><?php echo h(user_eject::t("kill")); ?></label>
		</div>
	</div>

	<button type="submit" class="btn btn-danger"><?php echo h(user_eject::t("submit")); ?></button>
</form>

<?php require_once "../../inc/footer.php";
