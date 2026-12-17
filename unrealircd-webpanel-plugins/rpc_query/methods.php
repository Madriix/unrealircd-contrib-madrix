<?php
/* Known JSON-RPC methods: parameters, and who may call them.
 *
 * The list of methods that really exist comes from the server (rpc.info).
 * Methods which are not in this file still show up and can still be called,
 * with their parameters written as JSON. See rq_method_policy().
 *
 * Parameter: [name, type, required, hint]
 *   type: string, int, bool, list (one item per line)
 *   "string?" is a required string which may be empty
 */
if (!defined('UPATH'))
	die("Access denied");

function rq_known_methods() : array
{
	$nick = ["nick", "string", true, "Nick or UID"];
	$chan = ["channel", "string", true, "#channel"];
	$reason = ["reason", "string", true, ""];
	$srv = ["server", "string", false, "Server name (default: the server the panel is connected to)"];
	$detail = fn($hint) => ["object_detail_level", "int", false, $hint];
	$duration = ["duration_string", "string", false, "Eg 1d or 2h30m (default: permanent)"];
	$expire = ["expire_at", "string", false, "Instead of a duration, eg 2027-01-31T00:00:00.000Z"];
	$ban = [["name", "string", true, "Eg *@1.2.3.4"], ["type", "string", true, "gline, kline, gzline, zline, shun, ..."]];
	$sf = [["name", "string", true, "The regex or the text with wildcards"], ["match_type", "string", true, "simple or regex"],
	       ["spamfilter_targets", "string", true, "Letters, eg cpnN"], ["ban_action", "string", true, "Eg block, gline, shun"]];
	$sources = ["sources", "list", false, "One per line, eg connect or !debug"];

	return [
		"rpc.info" => [],
		"rpc.set_issuer" => [],
		"rpc.add_timer" => [],
		"rpc.del_timer" => [],
		"stats.get" => [$detail("Default 1")],
		"log.list" => [$sources],
		"log.send" => [["msg", "string", true, ""], ["level", "string", true, "info, warn, error, ..."], ["subsystem", "string", true, ""], ["event_id", "string", true, "Eg MY_EVENT"]],
		"log.subscribe" => [],
		"log.unsubscribe" => [],
		"user.list" => [$detail("0, 1, 2 (default) or 4 (with channels)")],
		"user.get" => [$nick, $detail("0, 1, 2, 4 (default) or 5"), ["object_remote_fetch", "bool", false, "Ask the server the user is on"]],
		"user.set_nick" => [$nick, ["newnick", "string", true, ""], ["force", "bool", false, ""]],
		"user.set_username" => [$nick, ["username", "string", true, ""]],
		"user.set_realname" => [$nick, ["realname", "string", true, ""]],
		"user.set_vhost" => [$nick, ["vhost", "string", true, ""]],
		"user.set_mode" => [$nick, ["modes", "string", true, "Eg +i-w"], ["hidden", "bool", false, "Do not tell the user"]],
		"user.set_snomask" => [$nick, ["snomask", "string", true, "Eg +bB"], ["hidden", "bool", false, "Do not tell the user"]],
		"user.set_oper" => [$nick, ["oper_account", "string", true, ""], ["oper_class", "string", true, "Eg netadmin"], ["class", "string", false, ""], ["modes", "string", false, ""], ["snomask", "string", false, ""], ["vhost", "string", false, ""]],
		"user.kill" => [$nick, $reason],
		"user.quit" => [$nick, $reason],
		"user.join" => [$nick, $chan, ["key", "string", false, ""], ["force", "bool", false, "Bypass bans, limits, ..."]],
		"user.part" => [$nick, $chan, ["reason", "string", false, ""], ["force", "bool", false, ""]],
		"whowas.get" => [["nick", "string", false, "Wildcards allowed"], ["ip", "string", false, "Wildcards allowed"], $detail("0, 1 or 2 (default)")],
		"server.list" => [],
		"server.get" => [$srv],
		"server.module_list" => [$srv],
		"server.rehash" => [$srv],
		"server.connect" => [["link", "string", true, "Server to link"], $srv],
		"server.disconnect" => [["link", "string", true, "Server to unlink"], $reason, $srv],
		"channel.list" => [$detail("0 to 4 (default 1)")],
		"channel.get" => [$chan, $detail("0 to 5 (default 3)")],
		"channel.set_mode" => [$chan, ["modes", "string", true, "Eg +b or +mn"], ["parameters", "string?", true, "Eg *!*@host (may be empty)"]],
		"channel.set_topic" => [$chan, ["topic", "string?", true, "Empty removes the topic"]],
		"channel.kick" => [$chan, $nick, $reason],
		"server_ban.list" => [],
		"server_ban.get" => $ban,
		"server_ban.add" => array_merge($ban, [$reason, $duration, $expire]),
		"server_ban.del" => $ban,
		"server_ban_exception.list" => [],
		"server_ban_exception.get" => [["name", "string", true, "Eg *@1.2.3.4"]],
		"server_ban_exception.add" => [["name", "string", true, "Eg *@1.2.3.4"], ["exception_types", "string", true, "Letters, eg kGzZ"], $reason, $duration, $expire],
		"server_ban_exception.del" => [["name", "string", true, "Eg *@1.2.3.4"]],
		"spamfilter.list" => [],
		"spamfilter.get" => $sf,
		"spamfilter.add" => array_merge($sf, [$reason, ["ban_duration", "string", false, "Eg 1d"]]),
		"spamfilter.del" => $sf,
		"name_ban.list" => [],
		"name_ban.get" => [["name", "string", true, "Nick or channel"]],
		"name_ban.add" => [["name", "string", true, "Nick or channel, wildcards allowed"], $reason, $duration, $expire],
		"name_ban.del" => [["name", "string", true, "Nick or channel"]],
		"message.send_privmsg" => [$nick, ["message", "string", true, ""]],
		"message.send_notice" => [$nick, ["message", "string", true, ""]],
		"message.send_numeric" => [$nick, ["numeric", "int", true, "1 to 999"], ["message", "string", true, ""]],
		"message.send_standard_reply" => [$nick, ["type", "string", true, "FAIL, WARN or NOTE"], ["code", "string", true, ""], ["context", "string", false, ""], ["description", "string", true, ""]],
		"connthrottle.status" => [],
		"connthrottle.set" => [["enabled", "bool", true, ""]],
		"connthrottle.reset" => [],
		"security_group.list" => [],
		"security_group.get" => [["name", "string", true, "Name of the security group"]],
	];
}

/** What may be done with a method?
 * @return array "blocked" => reason or null, "write" => bool, "permission" => string or null
 */
function rq_method_policy(string $method) : array
{
	/* These only make sense on a connection that stays open. A timer could
	 * also call other methods (so without any permission check), and
	 * set_issuer would let someone act under the name of another panel user.
	 */
	$blocked = [
		"rpc.set_issuer" => "The panel sets this itself, to the name of the logged in panel user.",
		"rpc.add_timer" => "Timers end with the connection, which the panel closes after every page.",
		"rpc.del_timer" => "Timers end with the connection, which the panel closes after every page.",
		"log.subscribe" => "This needs a connection that stays open. Use the Logs page, or log.list.",
		"log.unsubscribe" => "This needs a connection that stays open. Use the Logs page, or log.list.",
	];
	if (isset($blocked[$method]))
		return ["blocked" => $blocked[$method], "write" => true, "permission" => null];

	if (preg_match('/\.(list|get|info|status|[a-z]+_list)$/', $method))
		return ["blocked" => null, "write" => false, "permission" => null];

	$permissions = [
		"user.set_nick" => PERMISSION_EDIT_USER,
		"user.set_username" => PERMISSION_EDIT_USER,
		"user.set_realname" => PERMISSION_EDIT_USER,
		"user.set_vhost" => PERMISSION_EDIT_USER,
		"user.set_mode" => PERMISSION_EDIT_USER,
		"user.set_snomask" => PERMISSION_EDIT_USER,
		"user.join" => PERMISSION_EDIT_USER,
		"user.part" => PERMISSION_EDIT_USER,
		"user.kill" => PERMISSION_BAN_USERS,
		"user.quit" => PERMISSION_BAN_USERS,
		"channel.set_mode" => PERMISSION_EDIT_CHANNEL,
		"channel.set_topic" => PERMISSION_EDIT_CHANNEL,
		"channel.kick" => PERMISSION_EDIT_CHANNEL_USER,
		"server.rehash" => defined('PERMISSION_REHASH') ? PERMISSION_REHASH : PERMISSION_MANAGE_USERS,
		"server_ban.add" => PERMISSION_SERVER_BAN_ADD,
		"server_ban.del" => PERMISSION_SERVER_BAN_DEL,
		"server_ban_exception.add" => PERMISSION_BAN_EXCEPTION_ADD,
		"server_ban_exception.del" => PERMISSION_BAN_EXCEPTION_DEL,
		"spamfilter.add" => PERMISSION_SPAMFILTER_ADD,
		"spamfilter.del" => PERMISSION_SPAMFILTER_DEL,
		"name_ban.add" => PERMISSION_NAME_BAN_ADD,
		"name_ban.del" => PERMISSION_NAME_BAN_DEL,
	];
	/* Everything else that changes something, including methods that do not
	 * exist yet today, is only for those who manage the panel.
	 */
	return ["blocked" => null, "write" => true, "permission" => $permissions[$method] ?? PERMISSION_MANAGE_USERS];
}
