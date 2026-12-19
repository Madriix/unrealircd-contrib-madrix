<?php
/* RPC Query - search live IRC data and call JSON-RPC methods from the panel */

class rpc_query
{
	public $name = "RPC Query";
	public $author = "Madrix";
	public $version = "1.1";
	public $description = "Search live data (security_group = known-users, channel.num_users > 10, ...) and call any JSON-RPC method of the server.";
	public $email = "";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'rpc_query::add_navbar');
	}

	public static function add_navbar(&$pages)
	{
		$item = ["script" => "plugins/rpc_query/index.php"];
		if (isset($pages["Tools"]) && is_array($pages["Tools"]) && !isset($pages["Tools"]["script"]))
			$pages["Tools"]["RPC Query"] = $item;
		else
			$pages["RPC Query"] = $item;
	}
}
