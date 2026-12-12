<?php
/* Mods Patcher: logic (no output). Included by index.php only. */

if (!defined('UPATH'))
	die("Access denied");

define('MP_REPO', 'Madriix/unrealircd-contrib-madrix');
define('MP_BRANCH', 'main');
define('MP_PREFIX', 'unrealircd-webpanel-mods/');
define('MP_CACHE', __DIR__ . '/cache/manifest.json');
define('MP_MAX_SIZE', 5 * 1024 * 1024);

/** Only these file types are ever written into the panel */
function mp_allowed_ext() : array
{
	return ['php', 'css', 'js', 'html'];
}

function mp_h($s) : string
{
	return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** HTTP GET with curl (or streams as a fallback). Returns the body or null. */
function mp_http_get(string $url, ?string &$err) : ?string
{
	$err = null;
	$ua = 'UnrealIRCd-Webpanel-ModsPatcher/1.0';
	if (function_exists('curl_init'))
	{
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_USERAGENT => $ua,
			CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json, */*'],
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
		]);
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$cerr = curl_error($ch);
		curl_close($ch);
		if ($body === false)
		{
			$err = "Connection failed: $cerr";
			return null;
		}
	} else {
		$ctx = stream_context_create(['http' => [
			'header' => "User-Agent: $ua\r\nAccept: application/vnd.github+json, */*\r\n",
			'timeout' => 30,
			'ignore_errors' => true,
		]]);
		$body = @file_get_contents($url, false, $ctx);
		$code = 0;
		if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m))
			$code = (int)$m[1];
		if ($body === false)
		{
			$err = "Connection failed (no curl, and allow_url_fopen may be off)";
			return null;
		}
	}
	if ($code !== 200)
	{
		$err = "GitHub answered HTTP $code";
		if ($code == 403 || $code == 429)
			$err .= " (rate limit reached, try again later)";
		return null;
	}
	if (strlen($body) > MP_MAX_SIZE)
	{
		$err = "File too large";
		return null;
	}
	return $body;
}

/** Same hash as git uses for a file, so it can be compared with GitHub's */
function mp_blob_sha(string $content) : string
{
	return sha1("blob " . strlen($content) . "\0" . $content);
}

/** A target path is relative to the panel root and stays inside it */
function mp_valid_target(string $t) : bool
{
	if (!preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-][A-Za-z0-9_.\-]*)*\.[A-Za-z0-9]+$#', $t))
		return false;
	if (str_contains($t, '..'))
		return false;
	if (!in_array(strtolower(pathinfo($t, PATHINFO_EXTENSION)), mp_allowed_ext(), true))
		return false;
	/* never touch the panel configuration, the vendor libraries or this plugin */
	foreach (['config/', 'vendor/', 'plugins/mods_patcher/'] as $p)
		if (str_starts_with($t, $p))
			return false;
	return true;
}

function mp_abs(string $target) : string
{
	return UPATH . '/' . $target;
}

/**
 * Read the mods from GitHub.
 * unrealircd-webpanel-mods/<dir>/<mod-folder>/<file>  ->  <dir>/<file> in the panel
 */
function mp_fetch_manifest(?string &$err) : ?array
{
	$api = 'https://api.github.com/repos/' . MP_REPO;
	$body = mp_http_get("$api/commits/" . MP_BRANCH, $err);
	if ($body === null)
		return null;
	$commit = json_decode($body, true);
	if (!is_array($commit) || !isset($commit['sha']) || !preg_match('/^[0-9a-f]{40}$/', $commit['sha']))
	{
		$err = "Unexpected answer from GitHub (commit)";
		return null;
	}
	$sha = $commit['sha'];
	$date = $commit['commit']['committer']['date'] ?? '';

	$body = mp_http_get("$api/git/trees/$sha?recursive=1", $err);
	if ($body === null)
		return null;
	$tree = json_decode($body, true);
	if (!is_array($tree) || !isset($tree['tree']) || !is_array($tree['tree']))
	{
		$err = "Unexpected answer from GitHub (tree)";
		return null;
	}
	return mp_parse_tree($tree['tree'], $sha, $date);
}

/** Turn GitHub's file tree into the list of mod files, keyed by their path in the panel */
function mp_parse_tree(array $entries, string $sha, string $date) : array
{
	$files = [];
	foreach ($entries as $e)
	{
		if (($e['type'] ?? '') !== 'blob' || !is_string($e['path'] ?? null) || !str_starts_with($e['path'], MP_PREFIX))
			continue;
		$rel = substr($e['path'], strlen(MP_PREFIX));
		$parts = explode('/', $rel);
		$n = count($parts);
		if ($n < 2)
			continue;
		$file = $parts[$n - 1];
		if (!in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), mp_allowed_ext(), true))
			continue; /* README.md, screenshots, ... */
		$target = implode('/', array_merge(array_slice($parts, 0, $n - 2), [$file]));
		if (!mp_valid_target($target) || isset($files[$target]))
			continue;
		if (!preg_match('/^[0-9a-f]{40}$/', $e['sha'] ?? ''))
			continue;
		$files[$target] = [
			'source' => $e['path'],
			'folder' => dirname($e['path']),
			'sha' => $e['sha'],
		];
	}
	ksort($files);
	return [
		'commit' => $sha,
		'commit_date' => $date,
		'checked' => time(),
		'files' => $files,
	];
}

function mp_load_manifest() : ?array
{
	if (is_file(MP_CACHE))
	{
		$m = json_decode((string)@file_get_contents(MP_CACHE), true);
		if (is_array($m) && isset($m['files']))
			return $m;
	}
	if (isset($_SESSION['mods_patcher_manifest']) && is_array($_SESSION['mods_patcher_manifest']))
		return $_SESSION['mods_patcher_manifest'];
	return null;
}

function mp_save_manifest(array $m) : void
{
	if (@file_put_contents(MP_CACHE, json_encode($m), LOCK_EX) === false)
		$_SESSION['mods_patcher_manifest'] = $m; /* cache folder not writable: keep it for this session */
}

/** Can PHP replace this file (and create backups next to it)? */
function mp_writable(string $target) : bool
{
	$abs = mp_abs($target);
	if (!is_dir(dirname($abs)) || !is_writable(dirname($abs)))
		return false;
	return !file_exists($abs) || is_writable($abs);
}

/** Dated backups of a file, newest first */
function mp_backups(string $target) : array
{
	$abs = mp_abs($target);
	$base = basename($abs);
	$re = '/^' . preg_quote($base, '/') . '\.(\d{8})(?:-(\d{6}))?(?:-(\d+))?\.bak$/';
	$out = [];
	foreach (glob(dirname($abs) . '/' . glob_escape_str($base) . '.*.bak') ?: [] as $f)
	{
		$name = basename($f);
		if (!preg_match($re, $name, $m))
			continue;
		$label = substr($m[1], 0, 4) . '-' . substr($m[1], 4, 2) . '-' . substr($m[1], 6, 2);
		if (!empty($m[2]))
			$label .= ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2);
		$key = $m[1] . (!empty($m[2]) ? $m[2] : '000000') . sprintf('%03d', (int)($m[3] ?? 0));
		$out[] = ['name' => $name, 'label' => $label, 'key' => $key];
	}
	usort($out, fn($a, $b) => strcmp($b['key'], $a['key']));
	return $out;
}

function glob_escape_str(string $s) : string
{
	return preg_replace('/([*?\[\]])/', '[$1]', $s);
}

/** Copy the current file to <file>.YYYYMMDD.bak (or a later free name). Returns the backup name, or '' if there was nothing to back up. */
function mp_backup(string $target, ?string &$err) : ?string
{
	$abs = mp_abs($target);
	if (!file_exists($abs))
		return '';
	$name = $abs . '.' . date('Ymd') . '.bak';
	if (file_exists($name))
		$name = $abs . '.' . date('Ymd-His') . '.bak';
	for ($i = 2; file_exists($name) && $i < 100; $i++)
		$name = $abs . '.' . date('Ymd-His') . "-$i.bak";
	if (!@copy($abs, $name))
	{
		$err = "Could not create the backup " . basename($name);
		return null;
	}
	@chmod($name, fileperms($abs) & 0777);
	return basename($name);
}

/** Replace a file in one step (temporary file + rename), so a visitor never gets a half-written page */
function mp_write(string $target, string $content, ?string &$err) : bool
{
	$abs = mp_abs($target);
	$perms = file_exists($abs) ? (fileperms($abs) & 0777) : 0644;
	$tmp = dirname($abs) . '/.mods_patcher.' . bin2hex(random_bytes(6)) . '.tmp';
	if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content))
	{
		@unlink($tmp);
		$err = "Could not write to " . dirname($target) . "/";
		return false;
	}
	@chmod($tmp, $perms);
	if (!@rename($tmp, $abs))
	{
		@unlink($tmp);
		$err = "Could not replace $target";
		return false;
	}
	clearstatcache(true, $abs);
	if (function_exists('opcache_invalidate'))
		@opcache_invalidate($abs, true);
	return true;
}

/** Download a mod from GitHub (at the checked commit), verify it, back up the old file and install it */
function mp_install(string $target, array $manifest, ?string &$err, ?string &$backup) : bool
{
	$err = null;
	$backup = null;
	if (!isset($manifest['files'][$target]))
	{
		$err = "Unknown file";
		return false;
	}
	$mod = $manifest['files'][$target];
	if (!mp_writable($target))
	{
		$err = "PHP is not allowed to write this file or its folder";
		return false;
	}
	if (file_exists(mp_abs($target)) && mp_blob_sha((string)file_get_contents(mp_abs($target))) === $mod['sha'])
	{
		$err = "Already up to date";
		return false;
	}
	$url = 'https://raw.githubusercontent.com/' . MP_REPO . '/' . $manifest['commit'] . '/'
		. implode('/', array_map('rawurlencode', explode('/', $mod['source'])));
	$content = mp_http_get($url, $err);
	if ($content === null)
		return false;
	if (mp_blob_sha($content) !== $mod['sha'])
	{
		$err = "Downloaded file does not match GitHub's checksum, nothing changed";
		return false;
	}
	$backup = mp_backup($target, $err);
	if ($backup === null)
		return false;
	return mp_write($target, $content, $err);
}

/** Put a backup back in place. The current file is backed up first, so a restore can be undone too. */
function mp_restore(string $target, string $backupName, ?string &$err, ?string &$backup) : bool
{
	$err = null;
	$backup = null;
	$abs = mp_abs($target);
	$valid = false;
	foreach (mp_backups($target) as $b)
		if ($b['name'] === $backupName)
			$valid = true;
	if (!$valid)
	{
		$err = "Backup not found";
		return false;
	}
	if (!mp_writable($target))
	{
		$err = "PHP is not allowed to write this file or its folder";
		return false;
	}
	$content = @file_get_contents(dirname($abs) . '/' . $backupName);
	if ($content === false)
	{
		$err = "Could not read the backup";
		return false;
	}
	$backup = mp_backup($target, $err);
	if ($backup === null)
		return false;
	return mp_write($target, $content, $err);
}

/** Status of one file compared with GitHub */
function mp_status(string $target, array $mod) : array
{
	$abs = mp_abs($target);
	if (!file_exists($abs))
		return ['Not installed', 'badge-secondary', true];
	if (mp_blob_sha((string)@file_get_contents($abs)) === $mod['sha'])
		return ['Up to date', 'badge-success', false];
	return ['Update available', 'badge-warning', true];
}
