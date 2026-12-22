<?php

if (!defined('UPATH'))
	die("Access denied");

define('CONTRIB_MODULES_URL', 'https://raw.githubusercontent.com/unrealircd/unrealircd-contrib/unreal6/index/modules.list');
define('CONTRIB_MODULES_CACHE_TTL', 3600); /* 1 hour */

/** Path of the cache file (in the plugin's own folder) */
function contrib_modules_cache_file()
{
	return __DIR__ . "/contrib_modules.list.cache";
}

/** Download modules.list (with cache). Returns [text, error, fetched_ts] */
function contrib_modules_fetch($force = false)
{
	$cache = contrib_modules_cache_file();
	if (!$force && is_file($cache) && (time() - filemtime($cache) < CONTRIB_MODULES_CACHE_TTL))
		return [file_get_contents($cache), null, filemtime($cache)];

	$ch = curl_init(CONTRIB_MODULES_URL);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT => 20,
		CURLOPT_USERAGENT => "unrealircd-webpanel contrib_modules plugin",
	]);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err = curl_error($ch);
	curl_close($ch);

	if ($body === false || $code != 200 || !strlen($body))
	{
		$error = "Could not download module list (" . ($err ?: "HTTP $code") . ")";
		/* Fall back to a stale cache if we have one */
		if (is_file($cache))
			return [file_get_contents($cache), $error . " - showing cached copy.", filemtime($cache)];
		return [null, $error, 0];
	}
	@file_put_contents($cache, $body);
	return [$body, null, time()];
}

/** Tokenize the UnrealIRCd-style config text */
function contrib_modules_tokenize($text)
{
	$tokens = [];
	$len = strlen($text);
	$i = 0;
	while ($i < $len)
	{
		$c = $text[$i];
		if (ctype_space($c)) { $i++; continue; }
		if ($c == '/' && $i + 1 < $len && $text[$i+1] == '*')
		{
			$end = strpos($text, '*/', $i + 2);
			$i = ($end === false) ? $len : $end + 2;
			continue;
		}
		if (($c == '/' && $i + 1 < $len && $text[$i+1] == '/') || $c == '#')
		{
			$end = strpos($text, "\n", $i);
			$i = ($end === false) ? $len : $end + 1;
			continue;
		}
		if ($c == '{' || $c == '}' || $c == ';')
		{
			$tokens[] = [$c, $c];
			$i++;
			continue;
		}
		if ($c == '"')
		{
			$i++;
			$s = '';
			while ($i < $len && $text[$i] != '"')
			{
				if ($text[$i] == '\\' && $i + 1 < $len)
					$i++;
				$s .= $text[$i++];
			}
			$i++; /* closing quote */
			$tokens[] = ['str', $s];
			continue;
		}
		$s = '';
		while ($i < $len && !ctype_space($text[$i]) && strpos('{};"', $text[$i]) === false)
			$s .= $text[$i++];
		$tokens[] = ['word', $s];
	}
	return $tokens;
}

/** Parse a block body starting after '{'. Returns assoc array. */
function contrib_modules_parse_block(&$tokens, &$pos)
{
	$out = [];
	$n = count($tokens);
	while ($pos < $n)
	{
		$t = $tokens[$pos];
		if ($t[0] == '}') { $pos++; if ($pos < $n && $tokens[$pos][0] == ';') $pos++; return $out; }
		if ($t[0] == ';') { $pos++; continue; }

		$key = $t[1];
		$pos++;
		if ($pos < $n && $tokens[$pos][0] == '{')
		{
			/* list of strings, e.g. post-install-text { "a"; "b"; } */
			$pos++;
			$list = [];
			while ($pos < $n && $tokens[$pos][0] != '}')
			{
				if ($tokens[$pos][0] != ';')
					$list[] = $tokens[$pos][1];
				$pos++;
			}
			$pos++;
			if ($pos < $n && $tokens[$pos][0] == ';') $pos++;
			$out[$key] = $list;
		}
		else if ($pos < $n && ($tokens[$pos][0] == 'str' || $tokens[$pos][0] == 'word'))
		{
			$out[$key] = $tokens[$pos][1];
			$pos++;
			if ($pos < $n && $tokens[$pos][0] == ';') $pos++;
		}
		else
		{
			$out[$key] = true;
		}
	}
	return $out;
}

/** Parse modules.list into an array of modules */
function contrib_modules_parse($text)
{
	$tokens = contrib_modules_tokenize($text);
	$pos = 0;
	$n = count($tokens);
	$modules = [];
	while ($pos < $n)
	{
		if ($tokens[$pos][1] == 'module' && $pos + 2 < $n && $tokens[$pos+2][0] == '{')
		{
			$name = $tokens[$pos+1][1];
			$pos += 3;
			$mod = contrib_modules_parse_block($tokens, $pos);
			$mod['name'] = $name;
			$modules[] = $mod;
		}
		else
		{
			$pos++;
		}
	}
	return $modules;
}

/** Only allow http(s) links */
function contrib_modules_safe_url($url)
{
	return (is_string($url) && preg_match('#^https?://#i', $url)) ? $url : null;
}
