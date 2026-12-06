<?php
/* MOTD Editor - storage.
 * Included by motd_editor.php (panel) and serve.php (public endpoint).
 * Must not depend on anything else in the panel.
 */

if (!defined('MOTD_EDITOR_STORAGE'))
{
define('MOTD_EDITOR_STORAGE', 1);

class MotdStore
{
	/** Managed files => label */
	const FILES = [
		"motd"      => "MOTD",
		"shortmotd" => "Short MOTD",
		"rules"     => "Rules",
		"opermotd"  => "Oper MOTD",
		"botmotd"   => "Bot MOTD",
	];

	/** Number of versions kept per file */
	const HISTORY_MAX = 25;

	/** IRC formatting codes allowed in the text */
	const FORMAT_CODES = [0x02, 0x03, 0x04, 0x0F, 0x11, 0x16, 0x1D, 0x1E, 0x1F];

	/** PHP guard at the top of the file: even if the web server serves
	 * data/ (nginx without a rule, for example), the content stays hidden. */
	const GUARD = "<?php http_response_code(404); exit; ?>\n";

	static function path() : string
	{
		return dirname(__DIR__, 2)."/data/motd_editor.php";
	}

	static function load() : array
	{
		$data = [];
		$raw = @file_get_contents(self::path());
		if ($raw !== false)
		{
			if (str_starts_with($raw, self::GUARD))
				$raw = substr($raw, strlen(self::GUARD));
			$data = json_decode($raw, true);
			if (!is_array($data))
				$data = [];
		}
		if (!isset($data["files"]) || !is_array($data["files"]))
			$data["files"] = [];
		if (!isset($data["history"]) || !is_array($data["history"]))
			$data["history"] = [];
		return $data;
	}

	static function save(array $data) : bool
	{
		$json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($json === false)
			return false;
		$file = self::path();
		$tmp = dirname($file)."/motd_editor.tmp.".bin2hex(random_bytes(6)).".php";
		if (@file_put_contents($tmp, self::GUARD.$json, LOCK_EX) === false)
			return false;
		@chmod($tmp, 0640);
		if (!@rename($tmp, $file))
		{
			@unlink($tmp);
			return false;
		}
		if (function_exists('opcache_invalidate'))
			@opcache_invalidate($file, true);
		return true;
	}

	/** The token protecting the public URLs (created when needed) */
	static function token(array &$data) : string
	{
		if (empty($data["token"]) || !is_string($data["token"]))
			$data["token"] = bin2hex(random_bytes(24));
		return $data["token"];
	}

	static function valid_file($f) : bool
	{
		return is_string($f) && isset(self::FILES[$f]);
	}

	/** Text from the form => raw text with real IRC codes.
	 * The editor shows the codes as Unicode "Control Pictures"
	 * (U+2400 + code), e.g. ␂ = bold (0x02), ␃ = color (0x03).
	 */
	static function from_editor(string $s) : string
	{
		$s = str_replace(["\r\n", "\r"], "\n", $s);
		$s = str_replace("\t", "    ", $s);
		foreach (self::FORMAT_CODES as $c)
			$s = str_replace(mb_chr(0x2400 + $c, 'UTF-8'), chr($c), $s);
		/* Remove any other control character */
		$s = preg_replace('/[\x00\x01\x05-\x09\x0B-\x0E\x10\x12-\x15\x17-\x1C\x7F]/', '', $s);
		/* Remove trailing spaces and trailing empty lines */
		$s = preg_replace('/[ ]+$/m', '', $s);
		$s = rtrim($s, "\n");
		if (!mb_check_encoding($s, 'UTF-8'))
			$s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
		return $s;
	}

	/** Raw text => text shown in the textarea */
	static function to_editor(string $s) : string
	{
		foreach (self::FORMAT_CODES as $c)
			$s = str_replace(chr($c), mb_chr(0x2400 + $c, 'UTF-8'), $s);
		return $s;
	}

	static function get(array $data, string $f) : string
	{
		return (string)($data["files"][$f]["content"] ?? "");
	}

	/** Save a new version (the previous one goes to the history) */
	static function set(array &$data, string $f, string $content, string $by) : bool
	{
		$old = $data["files"][$f] ?? NULL;
		if ($old && ($old["content"] ?? "") === $content)
			return false; /* nothing changed */
		if ($old)
		{
			$data["history"][$f] = $data["history"][$f] ?? [];
			array_unshift($data["history"][$f], $old);
			$data["history"][$f] = array_slice($data["history"][$f], 0, self::HISTORY_MAX);
		}
		$data["files"][$f] = [
			"content" => $content,
			"updated" => time(),
			"by" => $by,
		];
		return true;
	}
}
}
