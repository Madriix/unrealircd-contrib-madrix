<?php
/**
  @title Neon Login
  @author Madrix
  @description Applies the Neon Midnight theme (login.css, shipped in the plugin folder) to the login page.
  @contact none
  @version 1.0
  @tested 1.0
  @minver 1.0
  @maxver *
  @license GPLv3
*/

class neon_login
{
	public $name = "neon_login";
	public $author = "Madrix";
	public $version = "1.0";
	public $description = "Applies the Neon Midnight theme to the login page";
	public $email = "";

	/* Login-only stylesheet, shipped in the plugin folder: plugins/neon_login/login.css */
	public static $css_file = "login.css";

	function __construct()
	{
		// The login page defines PANEL_PAGE_LOGIN before including
		// inc/common.php (which loads plugins): only that page is touched.
		if (defined('PANEL_PAGE_LOGIN') && PANEL_PAGE_LOGIN)
			ob_start([__CLASS__, 'inject']);
	}

	public static function css_url()
	{
		$base = function_exists('get_config') ? get_config("base_url") : null;
		if (!$base)
			$base = "/unrealircd-webpanel/";
		$url = rtrim($base, "/") . "/plugins/" . basename(__DIR__) . "/" . self::$css_file;

		// Version = file modification time, so browsers never use a stale copy
		$file = __DIR__ . "/" . self::$css_file;
		if (is_file($file))
			$url .= "?v=" . filemtime($file);
		return $url;
	}

	public static function inject($html)
	{
		// Only act on a real HTML page that doesn't already have the theme
		if (stripos($html, "</head>") === false || strpos($html, 'id="neon-login-theme"') !== false)
			return $html;

		$link = '<link rel="stylesheet" id="neon-login-theme" href="'
		      . htmlspecialchars(self::css_url(), ENT_QUOTES) . '">' . "\n";

		// Insert right before the first </head> tag
		$pos = stripos($html, "</head>");
		return substr($html, 0, $pos) . $link . substr($html, $pos);
	}
}
