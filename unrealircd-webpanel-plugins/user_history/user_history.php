<?php

require_once __DIR__."/lib.php";

/** Permission to view user histories and write notes */
define('PERMISSION_USER_HISTORY', 'user_history');

class user_history
{
	public $name = "User History";
	public $author = "Madrix";
	public $version = "1.4";
	public $description = "Moderation profile for a nick, IP or account: online status, WHOWAS, matching bans, archived sanctions and connections, linked identities and notes.";
	public $email = "armyndev@outlook.com";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'user_history::add_navbar');
		Hook::func(HOOKTYPE_USER_PERMISSION_LIST, 'user_history::permission_list');
		Hook::func(HOOKTYPE_FOOTER, 'user_history::auto_harvest');
		Hook::func(HOOKTYPE_FOOTER, 'user_history::spamfilter_page_hits');
	}

	/** On the panel's Spamfilter page, show which filters caught people (from the archive) */
	public static function spamfilter_page_hits(&$arr)
	{
		if (!str_ends_with(str_replace("\\", "/", $_SERVER['SCRIPT_FILENAME'] ?? ""), "server-bans/spamfilter.php"))
			return;
		if (!current_user_can(PERMISSION_USER_HISTORY))
			return;
		try {
			[$hits, $since] = UH::hits_per_spamfilter();
		} catch (Throwable $e) {
			return;
		}
		$url = get_config("base_url")."plugins/user_history/";
		?>
<style>
.uh-sf-hits { display: inline-block; margin-left: 6px; padding: 0 6px; border-radius: 9px; font-size: 11px; background: #dc3545; color: #fff !important; white-space: nowrap; text-decoration: none !important; }
.uh-sf-hits:hover { background: #b02a37; }
.uh-sf-only tr.uh-sf-nohit { display: none; }
</style>
<script>
(function () {
	var hits = <?php echo js_value((object)$hits); ?>;
	var uh = <?php echo js_value($url); ?>;
	var since = <?php echo js_value($since ? date("Y-m-d H:i", $since) : ""); ?>;
	function dec(b) {
		try { return new TextDecoder().decode(Uint8Array.from(atob(b), function (c) { return c.charCodeAt(0); })); }
		catch (e) { return null; }
	}
	function run() {
		var boxes = document.querySelectorAll('input[name="sf[]"]');
		if (!boxes.length) return;
		var table = boxes[0].closest("table");
		var n = 0;
		boxes.forEach(function (cb) {
			var tr = cb.closest("tr");
			if (!tr || tr.querySelector(".uh-sf-hits")) return;
			var pattern = dec(cb.value.split(",")[0]);
			var h = pattern !== null ? hits[pattern] : null;
			if (!h) { tr.classList.add("uh-sf-nohit"); return; }
			n++;
			var b = document.createElement(h[3] ? "a" : "span");
			b.className = "uh-sf-hits";
			b.textContent = h[0] + " hit" + (h[0] > 1 ? "s" : "") + " · " + h[1] + (h[1] > 1 ? " people" : " person");
			b.title = "User History archive. Last hit: " + new Date(h[2] * 1000).toLocaleString() + (h[3] ? " - click to see who" : "");
			if (h[3]) b.href = uh + "?type=banid&q=" + encodeURIComponent(h[3]);
			(tr.children[2] || tr.lastElementChild).appendChild(b);
		});
		if (table && !document.getElementById("uh-sf-summary"))
		{
			var div = document.createElement("div");
			div.id = "uh-sf-summary";
			div.className = "alert alert-info py-2 d-flex flex-wrap align-items-center";
			div.innerHTML = '<span class="mr-3"></span><div class="custom-control custom-checkbox"><input type="checkbox" class="custom-control-input" id="uh-sf-only"><label class="custom-control-label" for="uh-sf-only">Only show filters that caught someone</label></div>';
			div.firstChild.textContent = "User History: " + n + " of " + boxes.length + " filters caught people" + (since ? " since " + since : "") + ".";
			table.parentNode.insertBefore(div, table);
			document.getElementById("uh-sf-only").addEventListener("change", function () {
				table.classList.toggle("uh-sf-only", this.checked);
			});
		}
	}
	if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", run); else run();
})();
</script>
		<?php
	}

	public static function add_navbar(&$pages)
	{
		if (current_user_can(PERMISSION_USER_HISTORY))
			$pages["Tools"]["User History"] = ["script" => "plugins/user_history/index.php"];
	}

	public static function permission_list(&$list)
	{
		$list["Can view User History and write moderation notes"] = PERMISSION_USER_HISTORY;
	}

	/** While someone uses the panel, archive the server log every few minutes.
	 * (UnrealIRCd only keeps its last 1000 log events in memory.) */
	public static function auto_harvest(&$arr)
	{
		GLOBAL $rpc;
		if (!$rpc || !is_object($rpc) || !method_exists($rpc, "log"))
			return;
		$s = UH::state();
		if (($s["last_harvest"] ?? 0) > time() - UH::AUTO_HARVEST_EVERY)
			return;
		UH::harvest($rpc);
	}
}
