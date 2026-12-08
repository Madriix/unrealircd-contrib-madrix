<?php
/* Spamfilter Tester - matching engine.
 * Follows UnrealIRCd 6 (src/match.c and src/modules/tkl.c):
 *  - "simple": wildcard match on the WHOLE text, case-insensitive, '?' = one byte,
 *    '_' in the pattern also matches a space.
 *  - "regex": PCRE2, case-insensitive, UTF-8 without UCP (set::spamfilter::utf8 yes, the default).
 *  - Control codes (colors, bold...) are stripped before matching, except for the 'u' target.
 *  - Filters whose actions are all "soft-..." are skipped for logged-in users.
 */

class SFT
{
	const TARGETS = [
		"c" => "Channel message",
		"p" => "Private message",
		"n" => "Private notice",
		"N" => "Channel notice",
		"P" => "Part reason",
		"q" => "Quit reason",
		"a" => "Away message",
		"t" => "Topic",
		"d" => "DCC filename",
		"T" => "Message tag (name=value)",
		"u" => "User (nick!user@host:realname)",
		"R" => "Raw IRC line",
	];

	/** Port of match_simple() */
	static function match_simple(string $mask, string $name) : bool
	{
		$m = 0; $n = 0; $ma = -1; $na = 0;
		$ml = strlen($mask); $nl = strlen($name);
		$lc = fn($c) => ($c >= "A" && $c <= "Z") ? chr(ord($c) + 32) : $c;
		while (true)
		{
			if ($m < $ml && $mask[$m] === "*")
			{
				while ($m < $ml && $mask[$m] === "*")
					$m++;
				$ma = $m;
				$na = $n;
			}
			if ($m >= $ml)
			{
				if ($n >= $nl)
					return true;
				if ($ma < 0)
					return false;
				for ($m--; $m > 0 && $mask[$m] === "?"; $m--)
					;
				if ($mask[$m] === "*")
					return true;
				$m = $ma;
				$n = ++$na;
			}
			else if ($n >= $nl)
			{
				while ($m < $ml && $mask[$m] === "*")
					$m++;
				return $m >= $ml;
			}
			if ($m < $ml && $n < $nl)
			{
				$mc = $mask[$m]; $nc = $name[$n];
				if ($lc($mc) !== $lc($nc) && !($mc === "_" && $nc === " ") && $mc !== "?")
				{
					if ($ma < 0)
						return false;
					$m = $ma;
					$n = ++$na;
				}
				else
				{
					$m++;
					$n++;
				}
			}
		}
	}

	/** Build the PHP regex for an UnrealIRCd regex (caseless, UTF-8 without UCP) */
	static function php_regex(string $pattern) : string
	{
		return "\x01(*UTF)".$pattern."\x01i";
	}

	/** Compile check. Returns NULL when fine, or the error */
	static function regex_error(string $pattern) : ?string
	{
		$err = NULL;
		set_error_handler(function($no, $str) use (&$err) { $err = preg_replace('/^preg_match\(\): /', '', $str); return true; });
		$r = preg_match(self::php_regex($pattern), "");
		restore_error_handler();
		if ($r === false && !$err)
			$err = preg_last_error_msg();
		/* Offsets count the "(*UTF)" we add in front */
		if ($err)
			$err = preg_replace_callback('/at offset (\d+)/', fn($m) => "at offset ".max(0, (int)$m[1] - 6), $err);
		return $err;
	}

	/** Does a pattern match a text? Returns true / false, or a string with an error */
	static function match(string $type, string $pattern, string $text)
	{
		if ($type === "simple")
			return self::match_simple($pattern, $text);
		$r = @preg_match(self::php_regex($pattern), $text);
		if ($r === false)
			return preg_last_error_msg();
		return $r === 1;
	}

	/** Port of StripControlCodes() */
	static function strip_codes(string $s) : string
	{
		$s = preg_replace('/\x03(\d{1,2}(,\d{1,2})?)?/', '', $s);
		$s = preg_replace('/\x04([0-9a-fA-F]{6}(,[0-9a-fA-F]{6})?)?/', '', $s);
		return preg_replace('/[\x02\x0F\x11\x16\x1D\x1E\x1F]/', '', $s);
	}

	/** The text a filter sees for a target */
	static function input(string $target, string $text) : string
	{
		return $target === "u" ? $text : self::strip_codes($text);
	}

	static function user_string(string $nick, string $ident, string $host, string $realname) : string
	{
		return "$nick!$ident@$host:$realname";
	}

	/** Actions of a filter as a list */
	static function actions($f) : array
	{
		$a = $f->ban_action ?? "";
		if (is_array($a))
			return array_map("strval", $a);
		return array_values(array_filter(array_map("trim", explode(",", (string)$a))));
	}

	static function only_soft(array $actions) : bool
	{
		if (!$actions)
			return false;
		foreach ($actions as $a)
			if (!str_starts_with($a, "soft-"))
				return false;
		return true;
	}

	/** All existing spamfilters, from the server */
	static function filters($rpc) : array
	{
		$list = $rpc->spamfilter()->getAll();
		if (is_object($list) && isset($list->list))
			$list = $list->list;
		return is_array($list) ? $list : [];
	}

	/** Test a text against the existing filters.
	 * Returns [matches, others]: matches for $target, and filters that would match on other targets. */
	static function test_existing(array $filters, string $target, string $text, bool $logged_in) : array
	{
		$matches = [];
		$others = [];
		foreach ($filters as $f)
		{
			$pattern = (string)($f->name ?? "");
			if ($pattern === "" || str_starts_with($pattern, '$RULE:'))
				continue; /* rule-only filter: cannot be tested here */
			$targets = (string)($f->spamfilter_targets ?? "");
			$type = (string)($f->match_type ?? "simple");
			$on_target = str_contains($targets, $target);
			$in = self::input($on_target ? $target : "c", $text);
			$r = self::match($type, $pattern, $in);
			if ($r !== true && !is_string($r))
				continue;
			$row = ["f" => $f, "error" => is_string($r) ? $r : NULL, "notes" => []];
			if ($logged_in && self::only_soft(self::actions($f)))
				$row["notes"][] = "not applied: the user is logged in and the action is soft";
			if (!empty($f->except))
				$row["notes"][] = "has an 'except' rule that this page cannot check";
			if ($on_target)
				$matches[] = $row;
			else
				$others[] = $row;
		}
		return [$matches, $others];
	}

	/* ---------- Checks for a new filter ---------- */

	/** Normal chat lines that a filter should usually not catch */
	const NORMAL_LINES = [
		"salut", "slt", "bonjour tout le monde", "bonsoir à tous", "coucou", "re", "ça va ?", "ça va et toi ?",
		"asv ?", "28 h paris", "19 f lyon", "qqn de marseille ?", "je suis nouveau ici", "quelqu'un veut parler ?",
		"lol", "mdr", "ptdr", "haha", "oui", "non", "ok", "d'accord", "merci", "de rien", "bonne nuit", "à demain",
		"tu fais quoi ce soir ?", "je regarde un film", "il fait beau aujourd'hui", "j'aime bien la musique",
		"t'habites où ?", "tu as quel âge ?", "je travaille demain matin", "je suis étudiant",
		"regarde ça https://www.youtube.com/watch?v=dQw4w9WgXcQ", "https://fr.wikipedia.org/wiki/Internet_Relay_Chat",
		"mon pseudo c'est julien", "comment on rejoint un salon ?", "c'est quoi la commande pour changer de pseudo ?",
		"je reviens dans 5 minutes", "désolé j'étais absent", "😂😂😂", "❤️", "bisous", "à plus",
		"hello everyone", "how are you?", "where are you from?", "nice to meet you", "good night",
		"what's up", "brb", "I'm new here", "anyone from belgium?", "j'ai 25 ans", "je viens de bruxelles",
	];

	/** Strings that make bad regexes slow (catastrophic backtracking) */
	static function slow_inputs() : array
	{
		return [
			str_repeat("a", 3000),
			str_repeat("a ", 1500),
			str_repeat("ab", 1500)."!",
			str_repeat("0123456789", 300),
			str_repeat("http://", 400),
			str_repeat("é", 1500),
		];
	}

	/** Warnings about a new pattern */
	static function warnings(string $type, string $pattern) : array
	{
		$w = [];
		if ($type === "simple")
		{
			if (!str_contains($pattern, "*") && !str_contains($pattern, "?"))
				$w[] = "A 'simple' filter must match the WHOLE text. Without '*' it only catches a message that is exactly \"$pattern\". You probably want *$pattern*.";
			if (preg_match('/^\*+$/', $pattern))
				$w[] = "This pattern matches everything.";
			if (str_contains($pattern, "_"))
				$w[] = "In a 'simple' filter, '_' also matches a space.";
			$core = str_replace(["*", "?"], "", $pattern);
			if ($core !== "" && mb_strlen($core) < 4)
				$w[] = "Very short pattern: it may catch normal words.";
		}
		else
		{
			if (self::match("regex", $pattern, "") === true)
				$w[] = "This regex matches an empty text, so it matches every message.";
			if (preg_match('/^\.\*|\.\*$/', $pattern))
				$w[] = "Leading or trailing .* is not needed: a regex already matches anywhere in the text.";
			if (preg_match('/\((?:[^()\\\\]|\\\\.)*[+*](?:[^()\\\\]|\\\\.)*\)[+*{]/', $pattern))
				$w[] = "Nested repetition like (a+)+ or (.*)* can be very slow on some texts.";
			if (preg_match('/\\\\[wWbB]/', $pattern))
				$w[] = "\\w and \\b only know unaccented letters in UnrealIRCd (no UCP): é, à, ç... count as non-word characters.";
			$core = preg_replace('/\\\\.|[\[\](){}.*+?^$|]/', '', $pattern);
			if (mb_strlen($core) < 4)
				$w[] = "Very short pattern: it may catch normal words.";
		}
		return $w;
	}

	/** Longest time (ms) the pattern needs on difficult texts, and any error */
	static function speed(string $type, string $pattern) : array
	{
		$max = 0.0;
		$err = NULL;
		foreach (self::slow_inputs() as $s)
		{
			$t = hrtime(true);
			$r = self::match($type, $pattern, $s);
			$ms = (hrtime(true) - $t) / 1e6;
			$max = max($max, $ms);
			if (is_string($r))
				$err = $r;
		}
		return [$max, $err];
	}

	/** Existing filters with the same or a very close pattern */
	static function duplicates(array $filters, string $type, string $pattern) : array
	{
		$out = [];
		$p = mb_strtolower(trim($pattern, "*"));
		foreach ($filters as $f)
		{
			$fp = mb_strtolower(trim((string)($f->name ?? ""), "*"));
			if ($fp === "" || $p === "")
				continue;
			if ($fp === $p)
				$out[] = [$f, (string)($f->name ?? "") === $pattern && (string)($f->match_type ?? "") === $type ? "this filter" : "same pattern"];
			else if (mb_strlen($p) >= 4 && str_contains($fp, $p))
				$out[] = [$f, "contains your pattern"];
			else if (mb_strlen($fp) >= 4 && str_contains($p, $fp))
				$out[] = [$f, "is part of your pattern"];
		}
		return $out;
	}

	/** Text of a spamfilter hit, from the message of a SPAMFILTER_MATCH log event */
	static function text_from_hit(string $msg) : ?string
	{
		if (preg_match("/\\[cmd: [A-Z]+ [^:]*: '(.*)'\\] \\[reason:/s", $msg, $m))
			return $m[1];
		return NULL;
	}

	/** The User History plugin's archive, if it is installed with SQL */
	static function archive_available() : bool
	{
		return class_exists("UH") && UH::use_sql();
	}

	/** Recent connections from the archive, as nick!ident@host:realname */
	static function archive_users(int $limit) : array
	{
		$st = UH::db()->prepare("SELECT nick, ident, host, realname, ip, MAX(ts) AS ts FROM ".UH::table()." WHERE sub = 'connect' AND ev LIKE '%CONNECT' AND nick <> '' GROUP BY nick, ident, host, realname, ip ORDER BY ts DESC LIMIT ".(int)$limit);
		$st->execute();
		return $st->fetchAll();
	}

	/** Recent spam texts caught by spamfilters, from the archive */
	static function archive_spam(int $limit) : array
	{
		$st = UH::db()->prepare("SELECT msg, nick, mask, ts FROM ".UH::table()." WHERE ev = 'SPAMFILTER_MATCH' ORDER BY ts DESC LIMIT ".(int)$limit);
		$st->execute();
		$out = [];
		foreach ($st->fetchAll() as $r)
		{
			$t = self::text_from_hit((string)$r["msg"]);
			if ($t !== NULL)
				$out[] = ["text" => $t, "nick" => $r["nick"], "filter" => $r["mask"], "ts" => (int)$r["ts"]];
		}
		return $out;
	}
}
