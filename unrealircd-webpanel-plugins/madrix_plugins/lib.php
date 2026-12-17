<?php
/* Madrix Plugins: logic (no output). Included by index.php only. */

if (!defined('UPATH'))
	die("Access denied");

define('MPM_REPO', 'Madriix/unrealircd-contrib-madrix');
define('MPM_BRANCH', 'main');
define('MPM_PREFIX', 'unrealircd-webpanel-plugins/');
define('MPM_API', 'https://api.github.com/repos/' . MPM_REPO);
define('MPM_RAW', 'https://raw.githubusercontent.com/' . MPM_REPO);
define('MPM_SELF', 'madrix_plugins');
define('MPM_DATA', UPATH . '/data/madrix_plugins');
define('MPM_MAX_SIZE', 10 * 1024 * 1024);
/** Our data files start with this line, so a web server never shows their content */
define('MPM_GUARD', "<?php die(); ?>\n");

/** Plugins that belong to the panel itself: never touched */
function mpm_reserved() : array
{
	return ['file_db', 'sql_db', 'config_blocks'];
}

function mpm_h($s) : string
{
	return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ---------------------------------------------------------------- paths */

/** A plugin name is a folder name, a file name and a PHP class name */
function mpm_valid_name($n) : bool
{
	return is_string($n) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $n) && !in_array($n, mpm_reserved(), true);
}

/** A file path inside a plugin folder */
function mpm_valid_path($p) : bool
{
	if (!is_string($p) || strlen($p) > 250)
		return false;
	foreach (explode('/', $p) as $part)
		if ($part !== '.htaccess' && !preg_match('/^[A-Za-z0-9_\-][A-Za-z0-9_.\-]*$/D', $part))
			return false;
	if (basename($p) === '.htaccess')
		return true;
	return in_array(strtolower(pathinfo($p, PATHINFO_EXTENSION)), [
		'php', 'css', 'js', 'html', 'json', 'txt', 'md', 'csv', 'map',
		'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'woff', 'woff2', 'ttf',
	], true);
}

function mpm_dir(string $name) : string
{
	return UPATH . "/plugins/$name";
}

/** True if the plugin folder, or a folder on the way to $path, is a symbolic link */
function mpm_has_link(string $name, string $path = '') : bool
{
	$cur = mpm_dir($name);
	if (is_link($cur))
		return true;
	foreach ($path === '' ? [] : explode('/', $path) as $part)
	{
		$cur .= "/$part";
		if (is_link($cur))
			return true;
	}
	return false;
}

/** Can PHP create, replace or delete this file? Folders that do not exist yet are fine if they can be created. */
function mpm_can_write(string $name, string $path) : bool
{
	$dir = dirname(mpm_dir($name) . "/$path");
	while (!file_exists($dir) && strlen($dir) > strlen(UPATH))
		$dir = dirname($dir);
	return is_dir($dir) && is_writable($dir);
}

/** Every file in a plugin folder (relative paths). Links are listed, never followed. */
function mpm_local_files(string $name, string $sub = '') : array
{
	$out = [];
	$dir = mpm_dir($name) . ($sub === '' ? '' : "/$sub");
	if (!is_dir($dir) || ($sub === '' && is_link($dir)))
		return [];
	foreach (@scandir($dir) ?: [] as $f)
	{
		if ($f === '.' || $f === '..')
			continue;
		$rel = $sub === '' ? $f : "$sub/$f";
		if (is_dir("$dir/$f") && !is_link("$dir/$f"))
			$out = array_merge($out, mpm_local_files($name, $rel));
		else
			$out[] = $rel;
	}
	return $out;
}

/** Remove the folders that are empty, deepest first. Returns true if the folder itself is gone. */
function mpm_prune_dirs(string $dir) : bool
{
	if (!is_dir($dir) || is_link($dir))
		return false;
	$empty = true;
	foreach (@scandir($dir) ?: ['?'] as $f)
		if ($f !== '.' && $f !== '..' && !mpm_prune_dirs("$dir/$f"))
			$empty = false;
	return $empty && @rmdir($dir);
}

/* --------------------------------------------------------------- GitHub */

/** HTTP GET with curl (or streams as a fallback). Returns the body or null. */
function mpm_http_get(string $url, ?string &$err) : ?string
{
	static $ch = null; /* one connection for all the files */
	$err = null;
	$ua = 'UnrealIRCd-Webpanel-MadrixPlugins/1.0';
	if (function_exists('curl_init'))
	{
		if ($ch === null)
			$ch = curl_init();
		curl_reset($ch);
		curl_setopt_array($ch, [
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_USERAGENT => $ua,
			CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json, */*'],
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
		]);
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($body === false)
		{
			$err = "Connection failed: " . curl_error($ch);
			return null;
		}
	} else {
		$ctx = stream_context_create(['http' => [
			'header' => "User-Agent: $ua\r\nAccept: application/vnd.github+json, */*\r\n",
			'timeout' => 30,
			'ignore_errors' => true,
		]]);
		$body = @file_get_contents($url, false, $ctx);
		if ($body === false)
		{
			$err = "Connection failed (no curl, and allow_url_fopen may be off)";
			return null;
		}
		$code = 0;
		if (isset($http_response_header[0]) && preg_match('#\s(\d{3})(\s|$)#', $http_response_header[0], $m))
			$code = (int)$m[1];
	}
	if ($code !== 200)
	{
		$err = "GitHub answered HTTP $code";
		if ($code == 403 || $code == 429)
			$err .= " (rate limit reached, try again later)";
		return null;
	}
	if (strlen($body) > MPM_MAX_SIZE)
	{
		$err = "File too large";
		return null;
	}
	return $body;
}

/** Same hash as git uses for a file, so it can be compared with GitHub's */
function mpm_blob_sha(string $content) : string
{
	return sha1("blob " . strlen($content) . "\0" . $content);
}

/** Hash of a local file, or null if there is no such file */
function mpm_local_sha(string $name, string $path) : ?string
{
	$abs = mpm_dir($name) . "/$path";
	$c = is_file($abs) ? @file_get_contents($abs) : false;
	return $c === false ? null : mpm_blob_sha($c);
}

/** Download one plugin file at the checked commit, and verify it */
function mpm_download(string $commit, string $name, string $path, string $sha, ?string &$err) : ?string
{
	$url = MPM_RAW . "/$commit/" . implode('/', array_map('rawurlencode', explode('/', MPM_PREFIX . "$name/$path")));
	$c = mpm_http_get($url, $err);
	if ($c === null)
	{
		$err = "$path: $err";
		return null;
	}
	if (mpm_blob_sha($c) !== $sha)
	{
		$err = "$path does not match GitHub's checksum";
		return null;
	}
	return $c;
}

/** Read name, version and description from a plugin's main file, without running it */
function mpm_parse_meta(string $code) : array
{
	$out = ['name' => '', 'version' => '', 'description' => ''];
	foreach ($out as $k => $_)
		if (preg_match('/\bpublic\s+(?:static\s+)?\$' . $k . '\s*=\s*(["\'])((?:\\\\.|(?!\1).)*)\1/s', $code, $m))
			$out[$k] = stripslashes($m[2]);
	return $out;
}

/** Read the list of plugins from GitHub */
function mpm_fetch_manifest(?array $old, ?string &$err) : ?array
{
	$body = mpm_http_get(MPM_API . '/commits/' . MPM_BRANCH, $err);
	if ($body === null)
		return null;
	$commit = json_decode($body, true);
	if (!is_array($commit) || !is_string($commit['sha'] ?? null) || !preg_match('/^[0-9a-f]{40}$/D', $commit['sha']))
	{
		$err = "Unexpected answer from GitHub (commit)";
		return null;
	}
	$sha = $commit['sha'];
	$body = mpm_http_get(MPM_API . "/git/trees/$sha?recursive=1", $err);
	if ($body === null)
		return null;
	$tree = json_decode($body, true);
	/* A cut list would look like deleted files: refuse it */
	if (!is_array($tree) || !is_array($tree['tree'] ?? null) || !empty($tree['truncated']))
	{
		$err = "Unexpected answer from GitHub (tree)";
		return null;
	}
	$plugins = mpm_parse_tree($tree['tree']);
	if (!$plugins)
	{
		$err = "No plugins found in the repository";
		return null;
	}
	foreach ($plugins as $name => &$p)
	{
		$main = $p['files']["$name.php"];
		if (($old['plugins'][$name]['files']["$name.php"] ?? '') === $main && ($old['plugins'][$name]['version'] ?? '') !== '')
		{
			$p += array_intersect_key($old['plugins'][$name], ['name' => 1, 'version' => 1, 'description' => 1]);
			continue;
		}
		if (mpm_local_sha($name, "$name.php") === $main)
			$code = (string)file_get_contents(mpm_dir($name) . "/$name.php");
		else
			$code = (string)mpm_download($sha, $name, "$name.php", $main, $e);
		$p += mpm_parse_meta($code);
	}
	unset($p);
	return [
		'commit' => $sha,
		'commit_date' => (string)($commit['commit']['committer']['date'] ?? ''),
		'checked' => time(),
		'plugins' => $plugins,
	];
}

/** Turn GitHub's file tree into [plugin => ['files' => [path => hash], 'skipped' => [paths]]] */
function mpm_parse_tree(array $entries) : array
{
	$out = [];
	foreach ($entries as $e)
	{
		$path = $e['path'] ?? null;
		if (($e['type'] ?? '') !== 'blob' || !is_string($path) || !str_starts_with($path, MPM_PREFIX))
			continue;
		$parts = explode('/', substr($path, strlen(MPM_PREFIX)), 2);
		if (count($parts) < 2 || !mpm_valid_name($parts[0]))
			continue;
		[$name, $file] = $parts;
		$out[$name] ??= ['files' => [], 'skipped' => []];
		/* regular files only: no symbolic links */
		if (mpm_valid_path($file) && in_array($e['mode'] ?? '', ['100644', '100755'], true)
		    && preg_match('/^[0-9a-f]{40}$/D', $e['sha'] ?? ''))
			$out[$name]['files'][$file] = $e['sha'];
		else
			$out[$name]['skipped'][] = $file;
	}
	$out = array_filter($out, fn($p, $name) => isset($p['files']["$name.php"]), ARRAY_FILTER_USE_BOTH);
	ksort($out, SORT_FLAG_CASE | SORT_STRING);
	return $out;
}

/* ----------------------------------------------------------- data files */

function mpm_read_data(string $file) : ?array
{
	$raw = @file_get_contents(MPM_DATA . "/$file");
	if ($raw === false || !str_starts_with($raw, MPM_GUARD))
		return null;
	$d = json_decode(substr($raw, strlen(MPM_GUARD)), true);
	return is_array($d) ? $d : null;
}

function mpm_write_data(string $file, array $data) : bool
{
	if (!is_dir(MPM_DATA) && !@mkdir(MPM_DATA, 0750, true))
		return false;
	$json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
	$tmp = MPM_DATA . '/tmp.' . bin2hex(random_bytes(6)) . '.php';
	if ($json === false || @file_put_contents($tmp, MPM_GUARD . $json) !== strlen(MPM_GUARD . $json) || !@rename($tmp, MPM_DATA . "/$file"))
	{
		@unlink($tmp);
		return false;
	}
	return true;
}

function mpm_load_manifest() : ?array
{
	$m = mpm_read_data('manifest.php');
	return isset($m['plugins'], $m['commit']) ? $m : null;
}

/** What we installed: [plugin => [path => hash]]. Needed to recognise files that were removed on GitHub since. */
function mpm_record(string $name) : array
{
	$files = mpm_read_data('installed.php')[$name] ?? [];
	return is_array($files) ? array_filter($files, 'mpm_valid_path', ARRAY_FILTER_USE_KEY) : [];
}

function mpm_set_record(string $name, ?array $files) : void
{
	$all = mpm_read_data('installed.php') ?? [];
	if ($files === null)
		unset($all[$name]);
	else
		$all[$name] = $files;
	mpm_write_data('installed.php', $all);
}

/** Plugins that were copied by hand and are identical to GitHub: remember their files too */
function mpm_adopt(array $manifest) : void
{
	$all = mpm_read_data('installed.php') ?? [];
	$before = $all;
	foreach ($manifest['plugins'] as $name => $p)
	{
		if (isset($all[$name]))
			continue;
		foreach ($p['files'] as $path => $sha)
			if (mpm_local_sha($name, $path) !== $sha)
				continue 2;
		$all[$name] = $p['files'];
	}
	if ($all !== $before)
		mpm_write_data('installed.php', $all);
}

/* --------------------------------------------------------------- status */

function mpm_enabled(string $name) : bool
{
	return in_array($name, (array)(get_config('plugins') ?? []), true);
}

/** Compare a plugin with GitHub */
function mpm_status(string $name, array $p) : array
{
	$record = mpm_record($name);
	$local = mpm_local_files($name);
	$s = [
		'installed' => is_file(mpm_dir($name) . "/$name.php"),
		'enabled' => mpm_enabled($name),
		'version' => '',
		'changed' => [], 'missing' => [], 'obsolete' => [],
		/* files that are not ours: settings, databases, own themes, ... */
		'own' => array_values(array_filter($local, fn($f) => !isset($p['files'][$f]) && !isset($record[$f]))),
	];
	if (!$s['installed'])
	{
		$s['state'] = 'absent';
		return $s;
	}
	$s['version'] = mpm_parse_meta((string)@file_get_contents(mpm_dir($name) . "/$name.php"))['version'];
	foreach ($p['files'] as $path => $sha)
	{
		$l = mpm_local_sha($name, $path);
		if ($l === null)
			$s['missing'][] = $path;
		elseif ($l !== $sha)
			$s['changed'][] = $path;
	}
	foreach ($record as $path => $_)
		if (!isset($p['files'][$path]) && in_array($path, $local, true))
			$s['obsolete'][] = $path;

	if (!$s['changed'] && !$s['missing'] && !$s['obsolete'])
		$s['state'] = 'current';
	elseif ($s['version'] !== '' && $p['version'] !== '' && version_compare($s['version'], $p['version'], '>'))
		$s['state'] = 'newer';
	elseif ($record && $record == $p['files'])
		$s['state'] = 'modified'; /* nothing new on GitHub: the files were edited here */
	else
		$s['state'] = 'update';
	return $s;
}

/* -------------------------------------------------------------- changes */

/** Replace a file in one step (temporary file + rename) */
function mpm_write_file(string $abs, string $content) : bool
{
	$dir = dirname($abs);
	if (!is_dir($dir) && !@mkdir($dir, 0755, true))
		return false;
	$perms = is_file($abs) ? (fileperms($abs) & 0777) : 0644;
	$tmp = "$dir/.mpm." . bin2hex(random_bytes(6)) . '.tmp';
	if (@file_put_contents($tmp, $content) !== strlen($content))
	{
		@unlink($tmp);
		return false;
	}
	@chmod($tmp, $perms);
	if (!@rename($tmp, $abs))
	{
		@unlink($tmp);
		return false;
	}
	mpm_forget($abs);
	return true;
}

function mpm_forget(string $abs) : void
{
	clearstatcache(true, $abs);
	if (function_exists('opcache_invalidate') && str_ends_with($abs, '.php'))
		@opcache_invalidate($abs, true);
}

/** Write and remove files of a plugin. All or nothing: on an error the old files are put back.
 * $undo gets a function that does the same later on.
 */
function mpm_apply(string $name, array $write, array $remove, ?string &$err, ?callable &$undo = null) : bool
{
	$paths = array_merge(array_keys($write), $remove);
	$old = [];
	foreach ($paths as $path)
	{
		if (mpm_has_link($name, $path))
			$err = "$path is (in) a symbolic link, not touched";
		elseif (!mpm_can_write($name, $path))
			$err = "PHP is not allowed to write plugins/$name/" . (dirname($path) === '.' ? '' : dirname($path) . '/');
		elseif (is_dir(mpm_dir($name) . "/$path"))
			$err = "$path is a folder";
		if ($err)
			return false;
		$abs = mpm_dir($name) . "/$path";
		$old[$path] = is_file($abs) ? @file_get_contents($abs) : null;
		if ($old[$path] === false)
		{
			$err = "Could not read $path";
			return false;
		}
	}
	$undo = function () use ($name, $old) {
		foreach ($old as $path => $c)
		{
			$abs = mpm_dir($name) . "/$path";
			if ($c !== null)
				mpm_write_file($abs, $c);
			elseif (is_file($abs))
			{
				@unlink($abs);
				mpm_forget($abs);
			}
		}
		mpm_prune_dirs(mpm_dir($name));
	};
	/* The main file goes last: it may need the others */
	if (isset($write["$name.php"]))
	{
		$main = $write["$name.php"];
		unset($write["$name.php"]);
		$write["$name.php"] = $main;
	}
	foreach ($write as $path => $content)
		if (!mpm_write_file(mpm_dir($name) . "/$path", $content))
		{
			$err = "Could not write $path, the previous files were put back";
			$undo();
			return false;
		}
	foreach ($remove as $path)
	{
		$abs = mpm_dir($name) . "/$path";
		if (is_file($abs) && !@unlink($abs))
		{
			$err = "Could not delete $path, the previous files were put back";
			$undo();
			return false;
		}
		mpm_forget($abs);
	}
	mpm_prune_dirs(mpm_dir($name));
	return true;
}

/** Add the plugin to, or remove it from, the plugins list in config/config.php */
function mpm_set_enabled(string $name, bool $on, ?string &$err) : bool
{
	GLOBAL $config;
	if (mpm_enabled($name) === $on)
		return true;
	if (!is_writable(UPATH . '/config'))
	{
		$err = "PHP is not allowed to write the config/ folder";
		return false;
	}
	$before = $config['plugins'];
	$config['plugins'] = array_values(array_filter($before, fn($v) => $v !== $name));
	if ($on)
		$config['plugins'][] = $name;
	if (!(function_exists('write_config_file') ? write_config_file() : write_config()))
	{
		$config['plugins'] = $before;
		$err = "Could not write config/config.php";
		return false;
	}
	return true;
}

/** Check the PHP files with this server's own PHP, without running them */
function mpm_syntax_ok(array $files, ?string &$err) : bool
{
	if (!function_exists('token_get_all'))
		return true;
	foreach ($files as $path => $code)
	{
		if (!str_ends_with($path, '.php'))
			continue;
		try {
			token_get_all($code, TOKEN_PARSE);
		} catch (Throwable $e) {
			$err = "$path does not work with PHP " . PHP_VERSION . " (" . $e->getMessage() . ")";
			return false;
		}
	}
	return true;
}

/** Load a plugin that is not enabled yet, like the panel will do. If that
 * crashes, config.php was not changed yet, so the panel keeps working. */
function mpm_try_load(string $name, ?string &$err) : bool
{
	if (class_exists($name, false))
		return true;
	ob_start();
	try {
		$err = (new Plugin($name))->error;
	} catch (Throwable $e) {
		$err = $e->getMessage();
	}
	ob_end_clean();
	if ($err)
		$err = "The plugin does not load: $err";
	return !$err;
}

/** Put the given set of files in place, then enable the plugin */
function mpm_deploy(string $name, array $write, array $remove, ?string &$err) : bool
{
	if (!mpm_syntax_ok($write, $err) || !mpm_apply($name, $write, $remove, $err, $undo))
		return false;
	if (!mpm_enabled($name) && (!mpm_try_load($name, $err) || !mpm_set_enabled($name, true, $err)))
	{
		$undo();
		return false;
	}
	return true;
}

/** Install or update a plugin, and enable it */
function mpm_install(string $name, array $manifest, ?string &$err) : bool
{
	$err = null;
	$p = $manifest['plugins'][$name];
	$s = mpm_status($name, $p);
	if ($s['state'] === 'current' && $s['enabled'])
	{
		$err = "Already up to date";
		return false;
	}
	/* Download everything first, so a network problem changes nothing */
	$write = [];
	foreach ($p['files'] as $path => $sha)
	{
		if (mpm_local_sha($name, $path) === $sha)
			continue;
		$c = mpm_download($manifest['commit'], $name, $path, $sha, $err);
		if ($c === null)
			return false;
		$write[$path] = $c;
	}
	if (!mpm_deploy($name, $write, $s['obsolete'], $err))
		return false;
	mpm_set_record($name, $p['files']);
	return true;
}

/** Disable a plugin and delete its files. Its own data stays, unless $data is true. */
function mpm_delete(string $name, array $manifest, bool $data, ?string &$err, ?int &$kept) : bool
{
	$err = null;
	$kept = 0;
	if ($name === MPM_SELF)
	{
		$err = "This plugin cannot delete itself";
		return false;
	}
	if (is_link(mpm_dir($name)))
	{
		$err = "The plugin folder is a symbolic link, not touched";
		return false;
	}
	$ours = array_keys($manifest['plugins'][$name]['files'] + mpm_record($name));
	$local = mpm_local_files($name);
	$remove = array_values(array_intersect($local, $ours));
	$own = array_values(array_diff($local, $ours));
	$was = mpm_enabled($name);
	if (!$local && !$was)
	{
		$err = "Not installed";
		return false;
	}
	/* Disable first: the panel must not look for files that are gone */
	if (!mpm_set_enabled($name, false, $err))
		return false;
	if (!mpm_apply($name, [], $remove, $err))
	{
		if ($was)
			mpm_set_enabled($name, true, $e);
		return false;
	}
	mpm_set_record($name, null);
	if ($data)
	{
		foreach ($own as $path)
			if (!@unlink(mpm_dir($name) . "/$path"))
				$kept++;
		mpm_prune_dirs(mpm_dir($name));
	} else
		$kept = count($own);
	return true;
}

/** Only one change at a time */
function mpm_lock()
{
	if (!is_dir(MPM_DATA))
		@mkdir(MPM_DATA, 0750, true);
	$fh = @fopen(MPM_DATA . '/lock.php', 'c');
	return ($fh && flock($fh, LOCK_EX | LOCK_NB)) ? $fh : null;
}
