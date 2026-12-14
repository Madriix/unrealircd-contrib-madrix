<?php
/*
 * Eject User - UnrealIRCd admin panel plugin
 *
 * Adds an "Eject User" entry under the "Tools" menu. The page removes
 * a user from IRC through the UnrealIRCd JSON-RPC API, with either
 *   - user.quit : looks like a normal QUIT
 *   - user.kill : shows that the user was forcefully removed
 * See https://www.unrealircd.org/docs/JSON-RPC:User
 */

class user_eject
{
	public $name = "Eject User";
	public $author = "Madrix";
	public $version = "1.0";
	public $description = "Eject a user from IRC (JSON-RPC user.quit / user.kill), from the Tools menu. EN/FR.";
	public $email = "armyndev@outlook.com";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'user_eject::add_navbar');
	}

	/** HOOKTYPE_NAVBAR: add the page under "Tools",
	 * only for panel users who are allowed to ban/kill users.
	 */
	public static function add_navbar(&$pages)
	{
		if (!current_user_can(PERMISSION_BAN_USERS))
			return;
		$pages["Tools"][user_eject::t("menu")] = ["script" => "plugins/user_eject/index.php"];
	}

	/** Very small EN/FR translation, based on the browser language */
	public static function t($key)
	{
		static $strings = [
			"en" => [
				"menu"        => "Eject User",
				"title"       => "Eject a user",
				"intro"       => "Remove a user from the IRC network through JSON-RPC.",
				"nick"        => "Nick",
				"hint"        => "Type the start of a nick and press Tab to complete it (Tab again for the next one).",
				"reason"      => "Reason",
				"method"      => "Method",
				"quit"        => "Quit (user.quit) — looks like a normal QUIT",
				"kill"        => "Kill (user.kill) — shows a forced removal",
				"submit"      => "Eject",
				"confirm"     => "Eject this user?",
				"no_perm"     => "You do not have permission to eject users.",
				"missing"     => "Please give a nick and a reason.",
				"not_found"   => "User not found:",
				"ok_quit"     => "has been disconnected (quit):",
				"ok_kill"     => "has been killed:",
				"fail"        => "Could not eject",
				"online"      => "users online",
				"default_reason" => "Disconnected by an operator",
			],
			"fr" => [
				"menu"        => "Éjecter un utilisateur",
				"title"       => "Éjecter un utilisateur",
				"intro"       => "Retirer un utilisateur du réseau IRC via JSON-RPC.",
				"nick"        => "Pseudo",
				"hint"        => "Tapez le début d'un pseudo et appuyez sur Tab pour le compléter (Tab à nouveau pour le suivant).",
				"reason"      => "Raison",
				"method"      => "Méthode",
				"quit"        => "Quit (user.quit) — ressemble à un QUIT normal",
				"kill"        => "Kill (user.kill) — montre une déconnexion forcée",
				"submit"      => "Éjecter",
				"confirm"     => "Éjecter cet utilisateur ?",
				"no_perm"     => "Vous n'avez pas la permission d'éjecter des utilisateurs.",
				"missing"     => "Indiquez un pseudo et une raison.",
				"not_found"   => "Utilisateur introuvable :",
				"ok_quit"     => "a été déconnecté (quit) :",
				"ok_kill"     => "a été killé :",
				"fail"        => "Impossible d'éjecter",
				"online"      => "utilisateurs connectés",
				"default_reason" => "Déconnecté par un opérateur",
			],
		];
		$lang = "en";
		if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) && stripos($_SERVER['HTTP_ACCEPT_LANGUAGE'], "fr") === 0)
			$lang = "fr";
		return $strings[$lang][$key] ?? $strings["en"][$key] ?? $key;
	}
}
