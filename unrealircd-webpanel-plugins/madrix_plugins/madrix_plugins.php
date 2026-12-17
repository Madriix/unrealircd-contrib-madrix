<?php

/**
 * Madrix Plugins
 *
 * Lists, installs, updates and deletes the webpanel plugins published in
 * https://github.com/Madriix/unrealircd-contrib-madrix/tree/main/unrealircd-webpanel-plugins
 */
class madrix_plugins
{
	public $name = "Madrix Plugins";
	public $author = "Madrix";
	public $version = "1.0";
	public $description = "Install, update and delete the webpanel plugins from unrealircd-contrib-madrix";
	public $email = "armyndev@outlook.com";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'madrix_plugins::add_navbar');
	}

	/** HOOKTYPE_NAVBAR: add "Madrix Plugins" to the Settings menu */
	public static function add_navbar(&$pages)
	{
		if (!self::allowed())
			return;
		$pages["Settings"]["Madrix Plugins"] = [
			"script" => "plugins/madrix_plugins/index.php",
			"no_irc_server_required" => true,
		];
	}

	/** Same permission as the panel's own Plugins page */
	public static function allowed() : bool
	{
		if (!function_exists('current_user_can'))
			return false;
		if (defined('PERMISSION_MANAGE_PLUGINS'))
			return current_user_can(PERMISSION_MANAGE_PLUGINS);
		return current_user_can(PERMISSION_MANAGE_USERS);
	}
}
