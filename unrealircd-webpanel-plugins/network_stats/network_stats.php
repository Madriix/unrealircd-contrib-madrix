<?php

require_once __DIR__."/lib.php";

/** Permission to view the network statistics */
define('PERMISSION_NETWORK_STATS', 'network_stats');

class network_stats
{
	public $name = "Network Stats";
	public $author = "Madrix";
	public $version = "1.3";
	public $description = "Statistics: user, oper and channel history (24 h, 7 days, 30 days, peaks), channel ranking, map of countries, and client types (web, WEBIRC, TLS, security groups).";
	public $email = "armyndev@outlook.com";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'network_stats::add_navbar');
		Hook::func(HOOKTYPE_USER_PERMISSION_LIST, 'network_stats::permission_list');
		Hook::func(HOOKTYPE_FOOTER, 'network_stats::auto_collect');
	}

	public static function add_navbar(&$pages)
	{
		if (!current_user_can(PERMISSION_NETWORK_STATS))
			return;
		/* "Statistics" as a sub-item of "Users" (like "Server Bans" and its sub-items) */
		$entry = ["script" => "plugins/network_stats/index.php"];
		if (isset($pages["Overview"]["script"]))
			$pages["Overview"] = ["Overview" => $pages["Overview"], "Statistics" => $entry];
		else if (isset($pages["Overview"]) && is_array($pages["Overview"]))
			$pages["Overview"]["Statistics"] = $entry;
		else
			$pages["Statistics"] = $entry;
	}

	public static function permission_list(&$list)
	{
		$list["Can view Network Stats"] = PERMISSION_NETWORK_STATS;
	}

	/** While someone uses the panel, take a snapshot every 5 minutes */
	public static function auto_collect(&$arr)
	{
		GLOBAL $rpc;
		if (!$rpc || !is_object($rpc) || !method_exists($rpc, "user"))
			return;
		$s = NS::state();
		if (($s["last_collect"] ?? 0) > time() - NS::INTERVAL + 15)
			return;
		NS::collect($rpc);
	}
}
