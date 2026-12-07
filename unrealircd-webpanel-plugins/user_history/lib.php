<?php
/* User History - storage, archiving of log events, and matching helpers. */

class UH
{
	/** Log subsystems kept in the archive */
	const SUBSYSTEMS = ["connect", "tkl", "kill", "nick", "glineattempt", "blacklist", "flood",
	                    "antirandom", "antimixedutf8", "chgcmds", "sacmds", "svscmds", "connthrottle"];

	/** Events shown as sanctions / moderation */
	const SANCTION_SUBSYSTEMS = ["tkl", "kill", "glineattempt", "blacklist", "flood", "antirandom",
	                             "antimixedutf8", "chgcmds", "sacmds", "svscmds", "connthrottle"];

	const GUARD = "<?php http_response_code(404); exit; ?>\n";

	/** A ban or spamfilter ID, like GFQ6ZPH6QHV, ZNCFKJ1RQ95 or SPAMJB6Y7B5 */
	const BANID_RE = '/^[A-Z][A-Z0-9]{7,19}$/';
	/** An ID quoted in a text: "Ban ID: X", "[id: X]", "spamfilter-id: X" */
	const BANID_IN_TEXT = '/(Ban ID: |\[id: |spamfilter-id: )([A-Z][A-Z0-9]{7,19})\b/';

	static function is_banid(string $s) : bool
	{
		return (bool)preg_match(self::BANID_RE, $s) && preg_match('/[0-9]/', $s);
	}

	/** How often the panel archives the server log on its own (seconds) */
	const AUTO_HARVEST_EVERY = 120;

	/* ---------------- Small files (state, notes) ---------------- */

	static function read_json(string $name) : array
	{
		$raw = @file_get_contents(UPATH."/data/$name.php");
		if ($raw === false)
			return [];
		if (str_starts_with($raw, self::GUARD))
			$raw = substr($raw, strlen(self::GUARD));
		$d = json_decode($raw, true);
		return is_array($d) ? $d : [];
	}

	static function write_json(string $name, array $data) : bool
	{
		$file = UPATH."/data/$name.php";
		$tmp = UPATH."/data/$name.tmp.".bin2hex(random_bytes(6)).".php";
		$json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($json === false || @file_put_contents($tmp, self::GUARD.$json, LOCK_EX) === false)
			return false;
		if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
		if (function_exists('opcache_invalidate'))
			@opcache_invalidate($file, true);
		return true;
	}

	static function state() : array
	{
		$s = self::read_json("user_history_state");
		$changed = false;
		if (empty($s["token"])) { $s["token"] = bin2hex(random_bytes(20)); $changed = true; }
		$s["retention_connect"] = (int)($s["retention_connect"] ?? 90);
		$s["retention_sanction"] = (int)($s["retention_sanction"] ?? 730);
		if ($changed)
			self::write_json("user_history_state", $s);
		return $s;
	}

	/* ---------------- Event storage ---------------- */

	static function use_sql() : bool
	{
		return function_exists('sqlnew') && get_config("mysql::host");
	}

	static function table() : string
	{
		return get_config("mysql::table_prefix")."user_history";
	}

	private static $conn = null;
	static function db()
	{
		if (self::$conn)
			return self::$conn;
		self::$conn = sqlnew();
		self::$conn->query("CREATE TABLE IF NOT EXISTS ".self::table()." (
			id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
			hash CHAR(40) NOT NULL,
			ts INT UNSIGNED NOT NULL,
			server VARCHAR(100) NOT NULL DEFAULT '',
			sub VARCHAR(32) NOT NULL DEFAULT '',
			ev VARCHAR(64) NOT NULL DEFAULT '',
			nick VARCHAR(64) NOT NULL DEFAULT '',
			ident VARCHAR(64) NOT NULL DEFAULT '',
			host VARCHAR(255) NOT NULL DEFAULT '',
			ip VARCHAR(64) NOT NULL DEFAULT '',
			account VARCHAR(64) NOT NULL DEFAULT '',
			realname VARCHAR(255) NOT NULL DEFAULT '',
			country CHAR(2) NOT NULL DEFAULT '',
			asn VARCHAR(16) NOT NULL DEFAULT '',
			mask VARCHAR(255) NOT NULL DEFAULT '',
			banid VARCHAR(32) NOT NULL DEFAULT '',
			actor VARCHAR(255) NOT NULL DEFAULT '',
			reason VARCHAR(500) NOT NULL DEFAULT '',
			extra VARCHAR(255) NOT NULL DEFAULT '',
			msg TEXT,
			PRIMARY KEY (id),
			UNIQUE KEY hash (hash),
			KEY ts (ts),
			KEY nick (nick),
			KEY ip (ip),
			KEY account (account),
			KEY subev (sub, ev),
			KEY mask (mask(64)),
			KEY banid (banid)
		) DEFAULT CHARSET=utf8mb4");
		/* Tables made by version 1.0-1.2 have no banid column yet */
		try {
			self::$conn->query("SELECT banid FROM ".self::table()." LIMIT 1");
		} catch (Throwable $e) {
			self::$conn->query("ALTER TABLE ".self::table()." ADD COLUMN banid VARCHAR(32) NOT NULL DEFAULT ''");
			try { self::$conn->query("ALTER TABLE ".self::table()." ADD INDEX banid (banid)"); } catch (Throwable $e2) { }
		}
		return self::$conn;
	}

	static function file() : string
	{
		return UPATH."/data/user_history_events.php";
	}

	const COLS = ["hash", "ts", "server", "sub", "ev", "nick", "ident", "host", "ip", "account",
	              "realname", "country", "asn", "mask", "banid", "actor", "reason", "extra", "msg"];

	/** Turn a JSON log event from UnrealIRCd into a row (or NULL to skip it) */
	static function parse($e) : ?array
	{
		$e = json_decode(json_encode($e), true);
		if (!is_array($e) || empty($e["subsystem"]) || empty($e["event_id"]))
			return NULL;
		$sub = (string)$e["subsystem"];
		$ev = (string)$e["event_id"];
		if (!in_array($sub, self::SUBSYSTEMS, true) && stripos($ev, "KILL") === false)
			return NULL;

		$c = $e["client"] ?? [];
		$t = $e["tkl"] ?? [];
		$msg = (string)($e["msg"] ?? "");
		$r = [
			"ts" => strtotime((string)($e["timestamp"] ?? "now")) ?: time(),
			"server" => (string)($e["log_source"] ?? ""),
			"sub" => $sub,
			"ev" => $ev,
			"nick" => (string)($c["name"] ?? ""),
			"ident" => (string)($c["user"]["username"] ?? ""),
			"host" => (string)($c["hostname"] ?? ""),
			"ip" => (string)($c["ip"] ?? ""),
			"account" => (string)($c["user"]["account"] ?? ""),
			"realname" => (string)($c["user"]["realname"] ?? ""),
			"country" => (string)($c["geoip"]["country_code"] ?? ""),
			"asn" => (string)($c["geoip"]["asn"] ?? ""),
			"mask" => (string)($t["name"] ?? ""),
			"banid" => (string)(($t["id"] ?? "") ?: (($e["id"] ?? "") ?: ($e["spamfilter_id"] ?? ""))),
			"actor" => (string)($e["removed_by"] ?? ($t["set_by"] ?? "")),
			"reason" => (string)($t["reason"] ?? ""),
			"extra" => "",
			"msg" => $msg,
		];
		$extra = [];
		if (!empty($t["type_string"])) $extra[] = $t["type_string"];
		if (!empty($t["ban_action"]))  $extra[] = "action: ".(is_array($t["ban_action"]) ? implode(",", $t["ban_action"]) : $t["ban_action"]);
		/* A spamfilter hit is triggered by the user: set_by is only who created the filter */
		if ($ev === "SPAMFILTER_MATCH")
			$r["actor"] = "";
		if (!empty($t["duration_string"]) && $ev === "TKL_ADD") $extra[] = $t["duration_string"];
		if (!empty($e["new_nick"]))     $extra[] = "→ ".$e["new_nick"];
		if (!empty($e["blacklist"]["name"])) $extra[] = "blacklist: ".$e["blacklist"]["name"];
		$r["extra"] = implode(" · ", $extra);

		/* No client object: find the nick or IP in the message */
		if ($r["ip"] === "" && preg_match('/\[(\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f]*:[0-9a-f:]+)\]/i', $msg, $m))
			$r["ip"] = $m[1];
		if ($r["ip"] === "" && preg_match('/(?:from|of|ip) (\d{1,3}(?:\.\d{1,3}){3})\b/i', $msg, $m))
			$r["ip"] = $m[1];
		/* Ban ID quoted in the message (refused connections...) */
		if ($r["banid"] === "" && preg_match(self::BANID_IN_TEXT, $msg, $m))
			$r["banid"] = $m[2];
		/* "[by: X]" and "[reason: Y]" in the message */
		if ($r["actor"] === "" && preg_match('/\[by: ([^\]]+)\]/', $msg, $m))
			$r["actor"] = $m[1];
		if ($r["reason"] === "" && preg_match('/\[reason: ([^\]]*)\]/', $msg, $m))
			$r["reason"] = $m[1];
		/* Disconnect: "Client exiting: nick (user@host) [ip] (reason)" */
		if ($ev === "LOCAL_CLIENT_DISCONNECT" || $ev === "REMOTE_CLIENT_DISCONNECT")
			if (preg_match('/\]\s*\((.*)\)\s*$/s', $msg, $m))
				$r["reason"] = $m[1];
		/* Kills: "... by Killer (reason)" */
		if (stripos($ev, "KILL") !== false)
		{
			if (preg_match('/\bby:? ([^\s\]\)]+)\s*\((.*)\)\s*$/is', $msg, $m))
			{
				if ($r["actor"] === "") $r["actor"] = $m[1];
				if ($r["reason"] === "") $r["reason"] = $m[2];
			}
			else if ($r["actor"] === "" && preg_match('/\b(?:by|from)[: ]+([^\s\]\)]+)/i', $msg, $m))
				$r["actor"] = $m[1];
		}

		$len = ["banid" => 32, "server" => 100, "sub" => 32, "ev" => 64, "nick" => 64, "ident" => 64, "ip" => 64,
		        "account" => 64, "country" => 2, "asn" => 16, "reason" => 500, "msg" => 2000];
		foreach ($r as $k => $v)
			if (is_string($v))
				$r[$k] = mb_substr($v, 0, $len[$k] ?? 255);
		$r["hash"] = sha1(($e["timestamp"] ?? "")."|".$r["server"]."|".$ev."|".$msg);
		return $r;
	}

	static function is_sanction(array $r) : bool
	{
		return in_array($r["sub"], self::SANCTION_SUBSYSTEMS, true)
		    || stripos($r["ev"], "KILL") !== false
		    || $r["ev"] === "FORCED_NICK_CHANGE"
		    || stripos($r["ev"], "QLINE") !== false;
	}

	/** Fetch the server's log buffer and archive new events. Returns the number added. */
	static function harvest($rpc) : int
	{
		/* Lock file: a .php file with the guard line, so the panel's
		 * security check (only .php files in data/) stays happy. */
		if (is_file(UPATH."/data/user_history.lock"))
			@unlink(UPATH."/data/user_history.lock"); /* left by version 1.0 */
		$lock = @fopen(UPATH."/data/user_history_lock.php", "c+");
		if ($lock && !flock($lock, LOCK_EX | LOCK_NB))
		{
			fclose($lock);
			return 0; /* another request is already doing it */
		}
		if ($lock && fstat($lock)["size"] == 0)
		{
			fwrite($lock, self::GUARD);
			fflush($lock);
		}

		$added = 0;
		try {
			$list = $rpc->log()->getAll(["all", "!debug"]);
			if (!is_array($list))
				return 0;
			$rows = [];
			foreach ($list as $e)
			{
				$r = self::parse($e);
				if ($r)
					$rows[] = $r;
			}
			$added = self::store($rows);

			$s = self::state();
			$s["last_harvest"] = time();
			$s["last_added"] = $added;
			if (($s["last_cleanup"] ?? 0) < time() - 86400)
			{
				self::cleanup($s);
				$s["last_cleanup"] = time();
			}
			self::write_json("user_history_state", $s);
		} catch (Throwable $ex) {
			/* nothing: the page still works with live data */
		} finally {
			if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
		}
		return $added;
	}

	private static function store(array $rows) : int
	{
		if (empty($rows))
			return 0;
		if (self::use_sql())
		{
			$db = self::db();
			$cols = implode(",", self::COLS);
			$ph = "(".implode(",", array_fill(0, count(self::COLS), "?")).")";
			$added = 0;
			foreach (array_chunk($rows, 200) as $chunk)
			{
				$args = [];
				foreach ($chunk as $r)
					foreach (self::COLS as $c)
						$args[] = $r[$c];
				$st = $db->prepare("INSERT IGNORE INTO ".self::table()." ($cols) VALUES ".implode(",", array_fill(0, count($chunk), $ph)));
				$st->execute($args);
				$added += $st->rowCount();
			}
			return $added;
		}

		/* File storage (no SQL database): sanctions and nick changes only, connections would be too many */
		$s = self::state();
		$seen = array_flip($s["recent_hashes"] ?? []);
		$out = "";
		$added = 0;
		foreach ($rows as $r)
		{
			if ($r["sub"] === "connect" || isset($seen[$r["hash"]]))
				continue;
			$seen[$r["hash"]] = 1;
			$out .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
			$added++;
		}
		if ($out !== "")
		{
			if (!is_file(self::file()))
				$out = self::GUARD.$out;
			@file_put_contents(self::file(), $out, FILE_APPEND | LOCK_EX);
		}
		$s["recent_hashes"] = array_slice(array_keys($seen), -3000);
		self::write_json("user_history_state", $s);
		return $added;
	}

	private static function cleanup(array $s)
	{
		if (!self::use_sql())
			return;
		$db = self::db();
		$st = $db->prepare("DELETE FROM ".self::table()." WHERE sub = 'connect' AND ts < ?");
		$st->execute([time() - max(1, $s["retention_connect"]) * 86400]);
		$st = $db->prepare("DELETE FROM ".self::table()." WHERE sub <> 'connect' AND ts < ?");
		$st->execute([time() - max(1, $s["retention_sanction"]) * 86400]);
	}

	/** Archive statistics */
	static function stats() : array
	{
		try {
			if (self::use_sql())
			{
				$r = self::db()->query("SELECT COUNT(*) AS n, MIN(ts) AS oldest FROM ".self::table())->fetch();
				return ["count" => (int)$r["n"], "oldest" => (int)$r["oldest"]];
			}
			$n = 0; $oldest = 0;
			foreach (self::file_rows() as $r) { $n++; if (!$oldest) $oldest = $r["ts"]; }
			return ["count" => $n, "oldest" => $oldest];
		} catch (Throwable $e) {
			return ["count" => 0, "oldest" => 0, "error" => $e->getMessage()];
		}
	}

	private static function file_rows() : Generator
	{
		$fh = @fopen(self::file(), "r");
		if (!$fh)
			return;
		while (($line = fgets($fh)) !== false)
		{
			if ($line[0] !== "{")
				continue;
			$r = json_decode($line, true);
			if (is_array($r))
				yield $r;
		}
		fclose($fh);
	}

	/* ---------------- Searching ---------------- */

	/** Events about a target.
	 * $t: what the events must be about (["nick"=>, "ip"=>, "account"=>]).
	 * $ctx: what ban masks are checked against (["nick", "account", "ips"=>[], "hosts"=>[]]). */
	static function events(array $t, array $ctx, int $limit = 3000) : array
	{
		$out = [];
		if (self::use_sql())
		{
			$db = self::db();
			$where = [];
			$args = [];
			foreach (["nick", "ip", "account"] as $k)
				if (!empty($t[$k])) { $where[] = "$k = ?"; $args[] = $t[$k]; }
			if ($where)
			{
				$st = $db->prepare("SELECT * FROM ".self::table()." WHERE ".implode(" OR ", $where)." ORDER BY ts DESC, id DESC LIMIT ".(int)$limit);
				$st->execute($args);
				$out = $st->fetchAll();
			}
			/* Bans whose mask covers the target (CIDR, wildcards, Q-lines, ~account:) */
			$like = [];
			$largs = [];
			foreach (array_unique(array_map([self::class, "ip_prefix"], $ctx["ips"] ?? [])) as $p)
			{
				$like[] = "mask LIKE ?";
				$largs[] = "%".$p."%";
			}
			foreach ($ctx["hosts"] ?? [] as $h)
				if ($h && !filter_var($h, FILTER_VALIDATE_IP) && substr_count($h, ".") >= 1)
				{
					$parts = explode(".", $h);
					$like[] = "mask LIKE ?";
					$largs[] = "%.".implode(".", array_slice($parts, -2));
				}
			if (!empty($ctx["idents"]))
				$like[] = "mask LIKE '%@*'"; /* ident bans: user part checked below */
			if (!empty($ctx["nick"]))
			{
				$like[] = "(mask NOT LIKE '%@%' AND mask NOT LIKE '~%')";
			}
			if (!empty($ctx["account"]))
			{
				$like[] = "mask LIKE '~a%:%'";
			}
			if ($like)
			{
				$st = $db->prepare("SELECT * FROM ".self::table()." WHERE sub = 'tkl' AND ev IN ('TKL_ADD','TKL_DEL','TKL_EXPIRE') AND (".implode(" OR ", $like).") ORDER BY ts DESC LIMIT 5000");
				$st->execute($largs);
				foreach ($st->fetchAll() as $r)
					if (self::mask_matches($r["mask"], $ctx))
						$out[] = $r;
			}
		} else {
			foreach (self::file_rows() as $r)
			{
				$hit = (!empty($t["nick"]) && strcasecmp($r["nick"], $t["nick"]) == 0)
				    || (!empty($t["ip"]) && $r["ip"] === $t["ip"])
				    || (!empty($t["account"]) && strcasecmp($r["account"], $t["account"]) == 0)
				    || ($r["sub"] === "tkl" && $r["mask"] !== "" && self::mask_matches($r["mask"], $ctx));
				if ($hit)
					$out[] = $r;
			}
		}
		/* Unique, newest first */
		$u = [];
		foreach ($out as $r)
			$u[$r["hash"]] = $r;
		$u = array_values($u);
		usort($u, fn($a, $b) => $b["ts"] <=> $a["ts"]);
		return $u;
	}

	/** Archived events about a ban or spamfilter ID, newest first */
	static function events_by_banid(string $id, int $limit = 2000) : array
	{
		$out = [];
		if (self::use_sql())
		{
			$like = "%".addcslashes($id, "%_\\")."%";
			$st = self::db()->prepare("SELECT * FROM ".self::table()." WHERE banid = ? OR reason LIKE ? OR msg LIKE ? ORDER BY ts DESC, id DESC LIMIT ".(int)$limit);
			$st->execute([$id, $like, $like]);
			$out = $st->fetchAll();
		}
		else
		{
			foreach (self::file_rows() as $r)
				if (($r["banid"] ?? "") === $id || str_contains((string)$r["reason"], $id) || str_contains((string)$r["msg"], $id))
					$out[] = $r;
			$out = array_reverse($out);
		}
		return $out;
	}

	/** First part of an IP, to pre-filter ban masks in SQL */
	static function ip_prefix(string $ip) : string
	{
		if (str_contains($ip, ":"))
			return explode(":", $ip)[0].":";
		return explode(".", $ip)[0].".";
	}

	/* ---------------- Mask matching ---------------- */

	static function wild(string $mask, string $s) : bool
	{
		if ($s === "")
			return false;
		$re = '/^'.str_replace(['\*', '\?'], ['.*', '.'], preg_quote($mask, '/')).'$/i';
		return (bool)preg_match($re, $s);
	}

	static function cidr(string $ip, string $cidr) : bool
	{
		[$net, $bits] = array_pad(explode("/", $cidr, 2), 2, NULL);
		$a = @inet_pton($ip);
		$b = @inet_pton($net);
		if ($a === false || $b === false || strlen($a) !== strlen($b) || !is_numeric($bits))
			return false;
		$bits = (int)$bits;
		$bytes = intdiv($bits, 8);
		if (substr($a, 0, $bytes) !== substr($b, 0, $bytes))
			return false;
		$rem = $bits % 8;
		if ($rem === 0)
			return true;
		$m = chr((0xFF << (8 - $rem)) & 0xFF);
		return (($a[$bytes] & $m) === ($b[$bytes] & $m));
	}

	/** Does a ban mask (as UnrealIRCd shows it) cover the target? */
	static function mask_matches(string $mask, array $t) : bool
	{
		$mask = ltrim($mask, "%"); /* soft bans */
		if ($mask === "")
			return false;
		if ($mask[0] === "~")
		{
			if (preg_match('/^~(?:a|account):(.+)$/i', $mask, $m))
				return !empty($t["account"]) && self::wild($m[1], $t["account"]);
			return false;
		}
		if (!str_contains($mask, "@"))
			return !empty($t["nick"]) && self::wild($mask, $t["nick"]); /* Q-line / name ban */

		$at = strrpos($mask, "@");
		$user = substr($mask, 0, $at);
		$host = substr($mask, $at + 1);
		/* "ident@host" bans: the ident part must match one of the target's idents */
		if ($user !== "*" && $user !== "")
		{
			$ok = false;
			foreach ($t["idents"] ?? [] as $id)
				if (self::wild($user, $id)) { $ok = true; break; }
			if (!$ok)
				return false;
			if ($host === "*")
				return true;
		}
		$ips = $t["ips"] ?? (empty($t["ip"]) ? [] : [$t["ip"]]);
		foreach ($ips as $ip)
		{
			if (str_contains($host, "/") ? self::cidr($ip, $host) : self::wild($host, $ip))
				return true;
		}
		if (str_contains($host, "/"))
			return false;
		foreach ($t["hosts"] ?? [] as $h)
			if (self::wild($host, $h))
				return true;
		return false;
	}

	/** What the archive knows around a target: for each column, value => [count, last seen].
	 * $t: column filters (["nick"=>] or ["ip"=>] or ["account"=>]) */
	static function known(array $t) : array
	{
		$cols = ["nick", "ident", "ip", "host", "account", "realname", "country", "asn"];
		$out = array_fill_keys($cols, []);
		$key = array_key_first(array_filter($t));
		if (!$key || !in_array($key, ["nick", "ip", "account"], true))
			return $out;
		try {
			if (self::use_sql())
			{
				$db = self::db();
				foreach ($cols as $c)
				{
					if ($c === $key)
						continue;
					$st = $db->prepare("SELECT $c AS v, COUNT(*) AS n, MAX(ts) AS last FROM ".self::table()." WHERE $key = ? AND $c <> '' GROUP BY $c ORDER BY last DESC LIMIT 50");
					$st->execute([$t[$key]]);
					foreach ($st->fetchAll() as $r)
						$out[$c][$r["v"]] = [(int)$r["n"], (int)$r["last"]];
				}
				return $out;
			}
			foreach (self::file_rows() as $r)
			{
				if (strcasecmp((string)$r[$key], (string)$t[$key]) != 0)
					continue;
				foreach ($cols as $c)
				{
					if ($c === $key || ($r[$c] ?? "") === "")
						continue;
					$o = $out[$c][$r[$c]] ?? [0, 0];
					$out[$c][$r[$c]] = [$o[0] + 1, max($o[1], (int)$r["ts"])];
				}
			}
		} catch (Throwable $e) { }
		return $out;
	}

	/** Spamfilter hits in the archive, per filter pattern:
	 * pattern => [hits, people, last ts, spamfilter ID]. Plus the time of the oldest hit. */
	static function hits_per_spamfilter() : array
	{
		$out = [];
		$oldest = 0;
		if (self::use_sql())
		{
			$st = self::db()->prepare("SELECT mask, COUNT(*) AS n, COUNT(DISTINCT CASE WHEN ip <> '' THEN ip ELSE nick END) AS people, MAX(ts) AS last, MIN(ts) AS first, MAX(banid) AS id FROM ".self::table()." WHERE sub = 'tkl' AND ev = 'SPAMFILTER_MATCH' AND mask <> '' GROUP BY mask");
			$st->execute();
			foreach ($st->fetchAll() as $r)
			{
				$out[$r["mask"]] = [(int)$r["n"], (int)$r["people"], (int)$r["last"], (string)$r["id"]];
				if (!$oldest || (int)$r["first"] < $oldest)
					$oldest = (int)$r["first"];
			}
			return [$out, $oldest];
		}
		$people = [];
		foreach (self::file_rows() as $r)
		{
			if (($r["ev"] ?? "") !== "SPAMFILTER_MATCH" || ($r["mask"] ?? "") === "")
				continue;
			$m = $r["mask"];
			$o = $out[$m] ?? [0, 0, 0, ""];
			$who = $r["ip"] !== "" ? $r["ip"] : $r["nick"];
			$people[$m][$who] = 1;
			$out[$m] = [$o[0] + 1, count($people[$m]), max($o[2], (int)$r["ts"]), ($r["banid"] ?? "") ?: $o[3]];
			if (!$oldest || (int)$r["ts"] < $oldest)
				$oldest = (int)$r["ts"];
		}
		return [$out, $oldest];
	}

	/* ---------------- Notes ---------------- */

	static function notes(string $type, string $value) : array
	{
		$all = self::read_json("user_history_notes");
		return $all[$type][mb_strtolower($value)] ?? [];
	}

	static function add_note(string $type, string $value, string $text, string $by) : bool
	{
		$all = self::read_json("user_history_notes");
		$all[$type][mb_strtolower($value)][] = [
			"id" => bin2hex(random_bytes(8)),
			"ts" => time(),
			"by" => $by,
			"text" => mb_substr($text, 0, 2000),
		];
		return self::write_json("user_history_notes", $all);
	}

	static function delete_note(string $type, string $value, string $id) : bool
	{
		$all = self::read_json("user_history_notes");
		$key = mb_strtolower($value);
		if (empty($all[$type][$key]))
			return false;
		$all[$type][$key] = array_values(array_filter($all[$type][$key], fn($n) => $n["id"] !== $id));
		if (empty($all[$type][$key]))
			unset($all[$type][$key]);
		return self::write_json("user_history_notes", $all);
	}
}
