<?php
/* The search language. Examples:
 *   security_group = known-users
 *   user.security_group = known-users
 *   user.geoip.country_code in (DZ, MA) and not user.account
 *   channel.num_users >= 10 or channel.topic ~ welcome
 */
if (!defined('UPATH'))
	die("Access denied");

class RqError extends Exception {}

/** What can be searched: name => [method, parameters, default columns] */
function rq_sources() : array
{
	return [
		"user" => ["user.list", ["object_detail_level" => 4], ["name", "ip", "hostname", "account", "geoip.country_code", "reputation"]],
		"channel" => ["channel.list", ["object_detail_level" => 3], ["name", "num_users", "modes", "topic"]],
		"server" => ["server.list", null, ["name", "server.info", "server.num_users", "server.uplink", "server.features.software"]],
		"module" => ["server.module_list", null, ["name", "version", "author", "description"]],
		"security_group" => ["security_group.list", null, ["name", "priority", "public", "builtin", "num_connected_users", "connected_users"]],
		"server_ban" => ["server_ban.list", null, ["type_string", "name", "reason", "set_by", "set_at_string", "duration_string"]],
		"server_ban_exception" => ["server_ban_exception.list", null, ["name", "exception_types", "reason", "set_by", "set_at_string", "duration_string"]],
		"spamfilter" => ["spamfilter.list", null, ["match_type", "name", "spamfilter_targets", "ban_action", "reason", "hits"]],
		"name_ban" => ["name_ban.list", null, ["name", "reason", "set_by", "set_at_string", "duration_string"]],
		"whowas" => ["whowas.get", null, ["name", "event", "logoff_time", "ip", "hostname", "account"]],
		"log" => ["log.list", null, ["timestamp", "level", "subsystem", "event_id", "msg"]],
		"stats" => ["stats.get", null, ["user.total", "channel.total", "server.total", "server_ban.total"]],
		"connthrottle" => ["connthrottle.status", null, ["enabled", "state"]],
		"rpc" => ["rpc.info", null, ["name", "module", "version"]],
	];
}

/** Compare names loosely: security-group, security_groups and Security-Groups are the same */
function rq_norm(string $s) : string
{
	return rtrim(str_replace('-', '_', strtolower($s)), 's');
}

class RqParser
{
	private string $s;
	private int $i = 0;
	private int $depth = 0;
	public array $paths = [];

	function __construct(string $s)
	{
		$this->s = $s;
	}

	public function parse() : ?array
	{
		$this->ws();
		if ($this->i >= strlen($this->s))
			return null;
		$e = $this->p_or();
		$this->ws();
		if ($this->i < strlen($this->s))
			$this->fail("Unexpected text");
		return $e;
	}

	private function fail(string $msg)
	{
		$rest = mb_strcut(substr($this->s, $this->i), 0, 40);
		throw new RqError($msg.($rest === '' ? " at the end of the search" : " at: ".$rest));
	}

	private function ws()
	{
		$this->i += strspn($this->s, " \t\r\n", $this->i);
	}

	private function take(string $regex) : ?array
	{
		$this->ws();
		if (preg_match('/\G(?:'.$regex.')/i', $this->s, $m, 0, $this->i))
		{
			$this->i += strlen($m[0]);
			return $m;
		}
		return null;
	}

	private function p_or() : array
	{
		$l = [$this->p_and()];
		while ($this->take('\|\||or(?=[\s(!])'))
			$l[] = $this->p_and();
		return count($l) == 1 ? $l[0] : ["or", $l];
	}

	private function p_and() : array
	{
		$l = [$this->p_not()];
		while ($this->take('&&|and(?=[\s(!])'))
			$l[] = $this->p_not();
		return count($l) == 1 ? $l[0] : ["and", $l];
	}

	private function p_not() : array
	{
		if ($this->depth > 40)
			$this->fail("Too many nested conditions");
		if ($this->take('!|not(?=[\s(])'))
		{
			$this->depth++;
			$e = $this->p_not();
			$this->depth--;
			return ["not", $e];
		}
		if ($this->take('\('))
		{
			$this->depth++;
			$e = $this->p_or();
			if (!$this->take('\)'))
				$this->fail("Missing )");
			$this->depth--;
			return $e;
		}
		return $this->p_cond();
	}

	private function p_cond() : array
	{
		$m = $this->take('[a-z_][a-z0-9_\-]*(?:\.[a-z0-9_\-]+)*');
		if (!$m)
			$this->fail("Expected a field name, such as user.account,");
		$path = $m[0];
		$this->paths[] = $path;
		$idx = count($this->paths) - 1;

		if ($this->take('in(?=\s*\()'))
		{
			$this->take('\(');
			$values = [];
			do {
				$values[] = $this->value(true);
			} while ($this->take(','));
			if (!$this->take('\)'))
				$this->fail("Missing )");
			return ["cmp", $idx, "in", $values];
		}
		if (($m = $this->take('!=|!~|>=|<=|==|=|~|>|<|:')))
		{
			$op = ($m[0] == '==' || $m[0] == ':') ? '=' : $m[0];
			return ["cmp", $idx, $op, [$this->value(false)]];
		}
		/* No operator. End of the condition: does the field exist? Otherwise it is a value: "user.account Bob" */
		$this->ws();
		if ($this->i >= strlen($this->s) || preg_match('/\G(?:\)|&&|\|\||(?:and|or)(?=[\s(!]))/i', $this->s, $m, 0, $this->i))
			return ["has", $idx];
		return ["cmp", $idx, "=", [$this->value(false)]];
	}

	/** A value: quoted, or everything up to and/or/&&/||, a closing ) or (in lists) a comma */
	private function value(bool $in_list) : string
	{
		$this->ws();
		$c = $this->s[$this->i] ?? '';
		if ($c === '"' || $c === "'")
		{
			$out = '';
			for ($j = $this->i + 1; $j < strlen($this->s) && $this->s[$j] !== $c; $j++)
			{
				if ($this->s[$j] === '\\' && in_array($this->s[$j + 1] ?? '', [$c, '\\'], true))
					$j++;
				$out .= $this->s[$j];
			}
			if ($j >= strlen($this->s))
				$this->fail("Missing closing quote");
			$this->i = $j + 1;
			return $out;
		}
		$start = $this->i;
		$open = 0;
		while ($this->i < strlen($this->s))
		{
			$c = $this->s[$this->i];
			if ($c === '(')
				$open++;
			else if ($c === ')')
			{
				if ($open > 0)
					$open--;
				else if ($in_list || $this->depth > 0)
					break;
			}
			else if ($c === ',' && $in_list && !$open)
				break;
			else if (preg_match('/\G\s+(?:&&|\|\||(?:and|or)(?=[\s(!]))/i', $this->s, $m, 0, $this->i))
				break;
			$this->i++;
		}
		$v = trim(substr($this->s, $start, $this->i - $start));
		if ($v === '')
			$this->fail('Expected a value (use "" for an empty value)');
		return $v;
	}
}

class RqSearch
{
	public string $source;
	public array $paths = [];	/* every field in the search, as a list of normalized names */
	public array $labels = [];	/* the same, for display */
	private ?array $ast;
	private array $seen = [];

	/* Short names for fields of users */
	const ALIASES = [
		"nick" => "name", "country" => "geoip.country_code", "ident" => "username",
		"host" => "hostname", "gecos" => "realname", "uid" => "id",
	];
	/* UnrealIRCd leaves these out when they are false */
	const BOOLEANS = ["set_in_config", "builtin", "public", "identified", "webirc", "websocket", "tls",
	                  "exclude_identified", "exclude_webirc", "exclude_websocket", "exclude_tls"];

	/** @param callable $extra_source  Given a name, returns the method to list such objects, or null */
	function __construct(string $q, callable $extra_source)
	{
		if (strlen($q) > 2000)
			throw new RqError("This search is too long");
		$parser = new RqParser($q);
		$this->ast = $parser->parse();
		if (!$parser->paths)
			throw new RqError("Type a search, such as: security_group = known-users");

		$known = [];
		foreach (rq_sources() as $name => $x)
			$known[rq_norm($name)] = $name;
		$source = null;
		$split = [];
		foreach ($parser->paths as $p)
		{
			$segs = explode('.', $p);
			$n = rq_norm($segs[0]);
			$t = $known[$n] ?? null;
			if (!$t && count($segs) > 1 && $n !== 'geoip' && $n !== 'tl' && $extra_source($segs[0]))
				$t = strtolower($segs[0]);
			if ($t)
			{
				if ($source && $source !== $t)
					throw new RqError("One search can only look at one kind of object, but this one has both \"$source\" and \"$t\"");
				$source = $t;
				array_shift($segs);
			}
			$split[] = $segs;
		}
		$this->source = $source ?? "user";
		foreach ($split as $segs)
		{
			$label = implode('.', $segs);
			if (count($segs) == 1 && in_array($this->source, ["user", "whowas"]))
				$label = self::ALIASES[strtolower($segs[0])] ?? $label;
			$this->labels[] = $label;
			$this->paths[] = self::split($label);
		}
	}

	public static function split(string $path) : array
	{
		return $path === '' ? [] : array_map('rq_norm', explode('.', $path));
	}

	/** Follow a path, going through lists */
	private static function follow($node, array $segs) : array
	{
		if (is_array($node))
		{
			$out = [];
			foreach ($node as $x)
				array_push($out, ...self::follow($x, $segs));
			return $out;
		}
		if (!$segs)
			return [$node];
		if (!is_object($node))
			return [];
		$n = array_shift($segs);
		foreach ($node as $k => $v)
			if (rq_norm((string)$k) === $n)
				return self::follow($v, $segs);
		return [];
	}

	private static function follow_deep($node, array $segs) : array
	{
		$out = self::follow($node, $segs);
		if ($out || !(is_object($node) || is_array($node)))
			return $out;
		foreach ($node as $v)
			if (is_object($v) || is_array($v))
				array_push($out, ...self::follow_deep($v, $segs));
		return $out;
	}

	/** All values of a field: first as an exact path, then inside "user" or "server", then anywhere */
	public static function values($obj, array $segs) : array
	{
		if (!$segs)
			$segs = ["name"];
		$out = self::follow($obj, $segs);
		foreach (["user", "server"] as $sub)
			if (!$out && isset($obj->$sub) && is_object($obj->$sub))
				$out = self::follow($obj->$sub, $segs);
		return $out ?: self::follow_deep($obj, $segs);
	}

	public static function text($v) : string
	{
		if (is_bool($v))
			return $v ? "yes" : "no";
		if (is_object($v) && isset($v->name) && is_scalar($v->name))
			return (string)$v->name;
		if (is_object($v) || is_array($v))
			return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		return (string)$v;
	}

	public function match($obj) : bool
	{
		return $this->ast === null || $this->ev($this->ast, $obj);
	}

	private function ev(array $e, $obj) : bool
	{
		switch ($e[0])
		{
			case "or":
				$r = false;
				foreach ($e[1] as $x)
					$r = $this->ev($x, $obj) || $r; /* no shortcut, so all fields get registered as seen */
				return $r;
			case "and":
				$r = true;
				foreach ($e[1] as $x)
					$r = $this->ev($x, $obj) && $r;
				return $r;
			case "not":
				return !$this->ev($e[1], $obj);
		}
		$i = $e[1];
		$values = self::values($obj, $this->paths[$i]);
		if ($values)
			$this->seen[$i] = true;
		if ($e[0] == "has")
		{
			/* Only the type, like "user": everything */
			if (!$this->paths[$i])
				return true;
			foreach ($values as $v)
				if ($v !== null && $v !== '' && $v !== false)
					return true;
			return false;
		}
		[, , $op, $wanted] = $e;
		if ($op == "!=" || $op == "!~")
			return !self::any($values, $op == "!=" ? "=" : "~", $wanted, $this->paths[$i]);
		return self::any($values, $op, $wanted, $this->paths[$i]);
	}

	private static function any(array $values, string $op, array $wanted, array $path) : bool
	{
		if (!$values && ($op == "=" || $op == "in") && in_array(end($path), array_map('rq_norm', self::BOOLEANS), true))
			$values = [false];
		foreach ($wanted as $w)
		{
			if (!$values && $op == "=" && $w === '')
				return true;
			foreach ($values as $v)
				if (self::compare($v, $op, $w))
					return true;
		}
		return false;
	}

	private static function compare($v, string $op, string $w) : bool
	{
		if ($op == "=" || $op == "in")
		{
			if (is_bool($v))
				return $v === in_array(strtolower($w), ["yes", "true", "1", "on"], true)
				    && in_array(strtolower($w), ["yes", "true", "1", "on", "no", "false", "0", "off"], true);
			if ((is_int($v) || is_float($v)) && is_numeric($w))
				return $v == $w;
			$s = mb_strtolower(self::text($v));
			$w = mb_strtolower($w);
			if ($s === $w)
				return true;
			if (strpbrk($w, '*?') === false)
				return false;
			return self::wildcard($w, $s);
		}
		if ($op == "~")
			return mb_stripos(self::text($v), $w) !== false;

		/* < <= > >= */
		if (is_string($v) && preg_match('/^\d{4}-\d\d-\d\dT/', $v))
		{
			$a = strtotime($v);
			$b = self::moment($w);
			if ($b === null)
				throw new RqError("\"$w\" is not a date. Use 2026-12-31, \"2026-12-31 18:00\" (UTC), or -2h for two hours ago");
		} else {
			if (!is_numeric($v))
				return false;
			if (!is_numeric($w))
				throw new RqError("\"$w\" is not a number");
			$a = $v + 0;
			$b = $w + 0;
		}
		return match($op) { "<" => $a < $b, "<=" => $a <= $b, ">" => $a > $b, ">=" => $a >= $b };
	}

	private static function moment(string $w) : ?int
	{
		if (preg_match('/^-(\d{1,6})([smhdw])$/i', $w, $m))
			return time() - (int)$m[1] * ["s" => 1, "m" => 60, "h" => 3600, "d" => 86400, "w" => 604800][strtolower($m[2])];
		if (!preg_match('/^\d{4}-\d\d-\d\d/', $w))
			return null;
		try {
			return (new DateTime($w, new DateTimeZone("UTC")))->getTimestamp();
		} catch (Exception $e) {
			return null;
		}
	}

	/** Match with * and ?, without a regex, so it can never become very slow */
	private static function wildcard(string $mask, string $s) : bool
	{
		$mask = mb_str_split($mask);
		$s = mb_str_split($s);
		$m = $i = 0;
		$star = -1;
		$back = 0;
		while ($i < count($s))
		{
			if ($m < count($mask) && $mask[$m] === '*')
			{
				$star = $m++;
				$back = $i;
			}
			else if ($m < count($mask) && ($mask[$m] === '?' || $mask[$m] === $s[$i]))
			{
				$m++;
				$i++;
			}
			else if ($star >= 0)
			{
				$m = $star + 1;
				$i = ++$back;
			}
			else
				return false;
		}
		while ($m < count($mask) && $mask[$m] === '*')
			$m++;
		return $m === count($mask);
	}

	/** Fields in the search which none of the objects have */
	public function unseen() : array
	{
		$out = [];
		foreach ($this->paths as $i => $p)
			if ($p && empty($this->seen[$i]))
				$out[] = $this->labels[$i];
		return array_values(array_unique($out));
	}
}

/** List all fields of these objects, with the values that occur */
function rq_fields(array $objects, int $max_values = 300) : array
{
	$fields = [];
	$walk = function ($node, string $path) use (&$walk, &$fields)
	{
		if (is_array($node))
		{
			foreach ($node as $x)
				$walk($x, $path);
		}
		else if (is_object($node))
		{
			foreach ($node as $k => $v)
				$walk($v, $path === '' ? (string)$k : "$path.$k");
		}
		else if ($path !== '' && $node !== null)
			$fields[$path][mb_substr(RqSearch::text($node), 0, 100)] = ($fields[$path][mb_substr(RqSearch::text($node), 0, 100)] ?? 0) + 1;
	};
	$walk($objects, '');
	$out = [];
	foreach ($fields as $path => $values)
	{
		arsort($values);
		/* user.user.account can be written as user.account */
		$short = preg_replace('/^(user|server)\.(?=.)/', '', $path);
		$out[$short] = array_map('strval', array_slice(array_keys($values), 0, $max_values));
	}
	ksort($out);
	return $out;
}
