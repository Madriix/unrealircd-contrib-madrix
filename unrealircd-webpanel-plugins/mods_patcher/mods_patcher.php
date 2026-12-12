<?php

/**
 * Mods Patcher
 *
 * Installs, updates and restores the webpanel files published in
 * https://github.com/Madriix/unrealircd-contrib-madrix/tree/main/unrealircd-webpanel-mods
 *
 * Every file that gets replaced is first kept as a dated backup next to it,
 * for example users/details.php.20261212.bak
 */
class mods_patcher
{
	public $name = "Mods Patcher";
	public $author = "Madrix";
	public $version = "1.0";
	public $description = "Check, install and restore the webpanel mods from unrealircd-contrib-madrix";
	public $email = "";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'mods_patcher::add_navbar');
	}

	/** HOOKTYPE_NAVBAR: add "Mods Patcher" to the Settings menu */
	public static function add_navbar(&$pages)
	{
		if (!mods_patcher::allowed())
			return;
		$pages["Settings"]["Mods Patcher"] = [
			"script" => "plugins/mods_patcher/index.php",
			"no_irc_server_required" => true,
		];
	}

	/** Replacing panel files is the same as installing code: same permission as managing plugins */
	public static function allowed() : bool
	{
		if (!function_exists('current_user_can'))
			return false;
		if (defined('PERMISSION_MANAGE_PLUGINS'))
			return current_user_can(PERMISSION_MANAGE_PLUGINS);
		return current_user_can(PERMISSION_MANAGE_USERS);
	}
}
