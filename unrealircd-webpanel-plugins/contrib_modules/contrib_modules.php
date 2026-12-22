<?php

/* contrib_modules - Lists third-party modules from unrealircd-contrib
 * Install: put this folder in plugins/contrib_modules/ and enable it
 * in Settings -> Plugins (or add "contrib_modules" to $config["plugins"]).
 */

class contrib_modules
{
	public $name = "Contrib Modules";
	public $author = "Madrix";
	public $version = "1.0";
	public $description = "Lists third-party modules available in the unrealircd-contrib repository";
	public $email = "";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'contrib_modules::add_navbar');
	}

	/** HOOKTYPE_NAVBAR: add a link to the "Tools" menu */
	public static function add_navbar(&$pages)
	{
		$pages["Tools"]["Contrib Modules"] = [
			"script" => "plugins/contrib_modules/index.php",
		];
	}
}
