<?php
/**
 * UnrealDocs — navigateur rapide de la documentation UnrealIRCd
 * pour l'UnrealIRCd Admin Panel (unrealircd-webpanel).
 *
 * Installation : copier ce dossier dans  <webpanel>/plugins/unrealdocs/
 * puis ajouter "unrealdocs" à la liste $config["plugins"] de config/config.php.
 */
class unrealdocs
{
	public $name = "UnrealDocs";
	public $author = "Madrix";
	public $version = "1.1.4";
	public $description = "Fast navigation of the UnrealIRCd documentation (built-in reader, iframe, search, favorites). EN/FR/DE/PL/IT/ES/NL.";
	public $email = "";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'unrealdocs::add_navbar');
	}

	public static function add_navbar(&$pages)
	{
		$pages["Documentation"] = [
			"script" => "plugins/unrealdocs/index.php",
			"no_irc_server_required" => true,
		];
	}
}
