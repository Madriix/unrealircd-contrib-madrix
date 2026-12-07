<?php
/* Network Stats - collecting snapshots, reading history, and live analysis. */

class NS
{
	const GUARD = "<?php http_response_code(404); exit; ?>\n";

	/** Seconds between two snapshots */
	const INTERVAL = 300;

	/** Days kept */
	const KEEP_SNAPSHOTS = 400;
	const KEEP_CHANNELS = 90;

	/* ---------------- State file (token, last run) ---------------- */

	static function state() : array
	{
		$s = [];
		$raw = @file_get_contents(UPATH."/data/network_stats_state.php");
		if ($raw !== false)
		{
			if (str_starts_with($raw, self::GUARD))
				$raw = substr($raw, strlen(self::GUARD));
			$s = json_decode($raw, true) ?: [];
		}
		if (empty($s["token"]))
		{
			$s["token"] = bin2hex(random_bytes(20));
			self::save_state($s);
		}
		return $s;
	}

	static function save_state(array $s) : bool
	{
		$file = UPATH."/data/network_stats_state.php";
		$tmp = UPATH."/data/network_stats_state.tmp.".bin2hex(random_bytes(6)).".php";
		if (@file_put_contents($tmp, self::GUARD.json_encode($s), LOCK_EX) === false)
			return false;
		if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
		if (function_exists('opcache_invalidate'))
			@opcache_invalidate($file, true);
		return true;
	}

	/* ---------------- Database ---------------- */

	static function has_sql() : bool
	{
		return function_exists('sqlnew') && get_config("mysql::host");
	}

	static function t(string $name) : string
	{
		return get_config("mysql::table_prefix")."ns_".$name;
	}

	private static $conn = NULL;
	static function db()
	{
		if (self::$conn)
			return self::$conn;
		$db = sqlnew();
		$db->query("CREATE TABLE IF NOT EXISTS ".self::t("snapshots")." (
			ts INT UNSIGNED NOT NULL,
			users INT UNSIGNED NOT NULL DEFAULT 0,
			opers INT UNSIGNED NOT NULL DEFAULT 0,
			channels INT UNSIGNED NOT NULL DEFAULT 0,
			servers INT UNSIGNED NOT NULL DEFAULT 0,
			services INT UNSIGNED NOT NULL DEFAULT 0,
			tls INT UNSIGNED NOT NULL DEFAULT 0,
			websocket INT UNSIGNED NOT NULL DEFAULT 0,
			webirc INT UNSIGNED NOT NULL DEFAULT 0,
			identified INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (ts)
		)");
		$db->query("CREATE TABLE IF NOT EXISTS ".self::t("channels")." (
			ts INT UNSIGNED NOT NULL,
			name VARCHAR(64) NOT NULL,
			users INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (ts, name),
			KEY name_ts (name, ts)
		) DEFAULT CHARSET=utf8mb4");
		return self::$conn = $db;
	}

	/* ---------------- Live data ---------------- */

	private static $live = NULL;

	/** Everything we need from the server, read once per request */
	static function live($rpc) : array
	{
		if (self::$live)
			return self::$live;

		$ulined = [];
		$servers = 0;
		foreach ((array)$rpc->server()->getAll() as $s)
		{
			if (!empty($s->server->ulined))
				$ulined[$s->name] = true;
			else
				$servers++;
		}

		$users = [];
		$services = [];
		foreach ((array)$rpc->user()->getAll(2) as $u)
		{
			if (isset($ulined[$u->user->servername ?? ""]))
			{
				$services[strtolower($u->name)] = true;
				continue;
			}
			$users[] = $u;
		}

		$channels = [];
		foreach ((array)$rpc->channel()->getAll(3) as $c)
		{
			$real = 0;
			if (isset($c->members) && is_array($c->members))
			{
				foreach ($c->members as $m)
					if (!isset($services[strtolower($m->name ?? "")]))
						$real++;
			}
			else
				$real = (int)($c->num_users ?? 0);
			$modes = explode(" ", (string)($c->modes ?? ""))[0];
			$channels[] = [
				"name" => (string)$c->name,
				"users" => (int)($c->num_users ?? 0),
				"real" => $real,
				"modes" => $modes,
				"topic" => (string)($c->topic ?? ""),
				"created" => strtotime((string)($c->creation_time ?? "")) ?: 0,
			];
		}

		return self::$live = ["users" => $users, "channels" => $channels, "servers" => $servers, "services" => count($services)];
	}

	static function groups($u) : array
	{
		$g = $u->user->{"security-groups"} ?? [];
		return is_array($g) ? array_map("strval", $g) : [];
	}

	static function is_oper($u) : bool
	{
		return !empty($u->user->operlogin) || str_contains((string)($u->user->modes ?? ""), "o");
	}

	static function is_websocket($u) : bool
	{
		return in_array("websocket-users", self::groups($u), true) || !empty($u->websocket);
	}

	static function is_webirc($u) : bool
	{
		return in_array("webirc-users", self::groups($u), true) || !empty($u->webirc);
	}

	static function is_tls($u) : bool
	{
		return !empty($u->tls) || in_array("tls-users", self::groups($u), true);
	}

	/* ---------------- Snapshots ---------------- */

	/** Take a snapshot if the last one is old enough. Returns true if one was taken. */
	static function collect($rpc, bool $force = false) : bool
	{
		if (!self::has_sql())
			return false;
		$lock = @fopen(UPATH."/data/network_stats_lock.php", "c+");
		if ($lock && !flock($lock, LOCK_EX | LOCK_NB))
		{
			fclose($lock);
			return false;
		}
		if ($lock && fstat($lock)["size"] == 0)
			fwrite($lock, self::GUARD);
		try {
			$s = self::state();
			$now = time();
			if (!$force && ($s["last_collect"] ?? 0) > $now - self::INTERVAL + 15)
				return false;
			/* Snapshots are aligned on 5 minutes */
			$ts = $now - ($now % self::INTERVAL);

			$live = self::live($rpc);
			$row = ["users" => count($live["users"]), "opers" => 0, "tls" => 0, "websocket" => 0, "webirc" => 0, "identified" => 0];
			foreach ($live["users"] as $u)
			{
				if (self::is_oper($u)) $row["opers"]++;
				if (self::is_tls($u)) $row["tls"]++;
				if (self::is_websocket($u)) $row["websocket"]++;
				if (self::is_webirc($u)) $row["webirc"]++;
				if (!empty($u->user->account)) $row["identified"]++;
			}
			$db = self::db();
			$db->prepare("REPLACE INTO ".self::t("snapshots")." (ts, users, opers, channels, servers, services, tls, websocket, webirc, identified) VALUES (?,?,?,?,?,?,?,?,?,?)")
			   ->execute([$ts, $row["users"], $row["opers"], count($live["channels"]), $live["servers"], $live["services"],
			              $row["tls"], $row["websocket"], $row["webirc"], $row["identified"]]);
			$args = [];
			foreach ($live["channels"] as $c)
			{
				array_push($args, $ts, mb_substr($c["name"], 0, 64), $c["real"]);
			}
			foreach (array_chunk($args, 600) as $chunk)
				$db->prepare("REPLACE INTO ".self::t("channels")." (ts, name, users) VALUES ".implode(",", array_fill(0, count($chunk) / 3, "(?,?,?)")))
				   ->execute($chunk);

			$s["last_collect"] = $now;
			if (($s["last_cleanup"] ?? 0) < $now - 86400)
			{
				$db->prepare("DELETE FROM ".self::t("snapshots")." WHERE ts < ?")->execute([$now - self::KEEP_SNAPSHOTS * 86400]);
				$db->prepare("DELETE FROM ".self::t("channels")." WHERE ts < ?")->execute([$now - self::KEEP_CHANNELS * 86400]);
				$s["last_cleanup"] = $now;
			}
			self::save_state($s);
			return true;
		} catch (Throwable $e) {
			return false; /* never break the panel because of statistics */
		} finally {
			if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
		}
	}

	/* ---------------- History ---------------- */

	/** Curve for a period: [[ts, users, opers, channels, users_max], ...] */
	static function series(int $seconds, int $bucket) : array
	{
		$from = time() - $seconds;
		if ($bucket <= self::INTERVAL)
		{
			$st = self::db()->prepare("SELECT ts, users, opers, channels, users AS umax FROM ".self::t("snapshots")." WHERE ts >= ? ORDER BY ts");
			$st->execute([$from]);
		}
		else
		{
			$st = self::db()->prepare("SELECT (ts - ts % $bucket) AS ts, ROUND(AVG(users)) AS users, ROUND(AVG(opers)) AS opers, ROUND(AVG(channels)) AS channels, MAX(users) AS umax FROM ".self::t("snapshots")." WHERE ts >= ? GROUP BY (ts - ts % $bucket) ORDER BY 1");
			$st->execute([$from]);
		}
		$out = [];
		foreach ($st->fetchAll() as $r)
			$out[] = [(int)$r["ts"], (int)$r["users"], (int)$r["opers"], (int)$r["channels"], (int)$r["umax"]];
		return $out;
	}

	/** Highest number of users since $from: [users, ts] */
	static function peak(int $from) : array
	{
		$st = self::db()->prepare("SELECT users, ts FROM ".self::t("snapshots")." WHERE ts >= ? ORDER BY users DESC, ts DESC LIMIT 1");
		$st->execute([$from]);
		$r = $st->fetch();
		return $r ? [(int)$r["users"], (int)$r["ts"]] : [0, 0];
	}

	static function first_snapshot() : int
	{
		$r = self::db()->query("SELECT MIN(ts) AS t, COUNT(*) AS n FROM ".self::t("snapshots"))->fetch();
		return (int)($r["t"] ?? 0);
	}

	/** Per-channel history: name => [avg24, avgPrev (days 2-8), peak7, first, last] */
	static function channel_history() : array
	{
		$now = time();
		$st = self::db()->prepare("SELECT name,
			AVG(CASE WHEN ts >= ? THEN users END) AS avg24,
			AVG(CASE WHEN ts < ? AND ts >= ? THEN users END) AS avgprev,
			MAX(CASE WHEN ts >= ? THEN users END) AS peak7,
			MIN(ts) AS first, MAX(ts) AS last
			FROM ".self::t("channels")." WHERE ts >= ? GROUP BY name");
		$st->execute([$now - 86400, $now - 86400, $now - 8 * 86400, $now - 7 * 86400, $now - 30 * 86400]);
		$out = [];
		foreach ($st->fetchAll() as $r)
			$out[$r["name"]] = [
				$r["avg24"] === NULL ? NULL : (float)$r["avg24"],
				$r["avgprev"] === NULL ? NULL : (float)$r["avgprev"],
				(int)$r["peak7"], (int)$r["first"], (int)$r["last"],
			];
		return $out;
	}

	/** Last snapshot time */
	static function last_snapshot() : int
	{
		$r = self::db()->query("SELECT MAX(ts) AS t FROM ".self::t("snapshots"))->fetch();
		return (int)($r["t"] ?? 0);
	}

	/** Countries of connections in the last 24 h, from the User History archive */
	static function uh_countries() : ?array
	{
		if (!class_exists("UH") || !UH::use_sql())
			return NULL;
		try {
			$st = UH::db()->prepare("SELECT country, COUNT(DISTINCT ip) AS n FROM ".UH::table()." WHERE sub = 'connect' AND ev LIKE '%CLIENT_CONNECT' AND ts >= ? AND country <> '' GROUP BY country");
			$st->execute([time() - 86400]);
			$out = [];
			foreach ($st->fetchAll() as $r)
				$out[strtoupper($r["country"])] = (int)$r["n"];
			return $out;
		} catch (Throwable $e) {
			return NULL;
		}
	}
}
