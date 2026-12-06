<?php

require_once __DIR__."/storage.php";

/** Permission to edit the MOTD and related files */
define('PERMISSION_MOTD_EDITOR', 'motd_editor');

class motd_editor
{
	public $name = "MOTD Editor";
	public $author = "Madrix";
	public $version = "1.1";
	public $description = "Edit MOTD, rules, oper/bot MOTD with IRC colors, live preview and history; served to UnrealIRCd by URL, with rehash.";
	public $email = "armyndev@outlook.com";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'motd_editor::add_navbar');
		Hook::func(HOOKTYPE_USER_PERMISSION_LIST, 'motd_editor::permission_list');
	}

	public static function add_navbar(&$pages)
	{
		if (current_user_can(PERMISSION_MOTD_EDITOR))
			$pages["Tools"]["MOTD Editor"] = ["script" => "plugins/motd_editor/index.php"];
	}

	public static function permission_list(&$list)
	{
		$list["Can edit the MOTD and rules (MOTD Editor)"] = PERMISSION_MOTD_EDITOR;
	}
}
