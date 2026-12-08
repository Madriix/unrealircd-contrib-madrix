<?php

require_once __DIR__."/lib.php";

/** Permission to use the Spamfilter Tester */
define('PERMISSION_SPAMFILTER_TESTER', 'spamfilter_tester');

class spamfilter_tester
{
	public $name = "Spamfilter Tester";
	public $author = "Madrix";
	public $version = "1.1";
	public $description = "Test messages and users against the existing spamfilters, and try a new filter (false positives, speed, real data) before adding it. Read only.";
	public $email = "armyndev@outlook.com";

	function __construct()
	{
		Hook::func(HOOKTYPE_NAVBAR, 'spamfilter_tester::add_navbar');
		Hook::func(HOOKTYPE_USER_PERMISSION_LIST, 'spamfilter_tester::permission_list');
		Hook::func(HOOKTYPE_FOOTER, 'spamfilter_tester::spamfilter_page_buttons');
	}

	/** On the panel's Spamfilter page, add a "Test" button next to each mask */
	public static function spamfilter_page_buttons(&$arr)
	{
		if (!str_ends_with(str_replace("\\", "/", $_SERVER['SCRIPT_FILENAME'] ?? ""), "server-bans/spamfilter.php"))
			return;
		if (!current_user_can(PERMISSION_SPAMFILTER_TESTER))
			return;
		$url = get_config("base_url")."plugins/spamfilter_tester/";
		?>
<script>
(function () {
	var base = <?php echo js_value($url); ?>;
	function dec(b) {
		try { return new TextDecoder().decode(Uint8Array.from(atob(b), function (c) { return c.charCodeAt(0); })); }
		catch (e) { return null; }
	}
	function run() {
		document.querySelectorAll('input[name="sf[]"]').forEach(function (cb) {
			var tr = cb.closest("tr");
			if (!tr || tr.querySelector(".sft-test-btn")) return;
			var p = cb.value.split(",").map(dec);
			if (!p[0] || p[1] === null) return;
			var q = "?tab=new&type=" + encodeURIComponent(p[1]) + "&pattern=" + encodeURIComponent(p[0]);
			(p[2] || "").split("").forEach(function (t) { q += "&targets[]=" + encodeURIComponent(t); });
			var a = document.createElement("a");
			a.href = base + q;
			a.className = "btn btn-sm btn-outline-secondary py-0 px-1 ml-2 sft-test-btn";
			a.style.fontSize = "11px";
			a.textContent = "Test";
			a.title = "Check this filter in the Spamfilter Tester";
			var cell = tr.children[2] || tr.lastElementChild;
			cell.appendChild(a);
		});
	}
	if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", run); else run();
})();
</script>
		<?php
	}

	public static function add_navbar(&$pages)
	{
		if (current_user_can(PERMISSION_SPAMFILTER_TESTER))
			$pages["Tools"]["Spamfilter Tester"] = ["script" => "plugins/spamfilter_tester/index.php"];
	}

	public static function permission_list(&$list)
	{
		$list["Can use the Spamfilter Tester"] = PERMISSION_SPAMFILTER_TESTER;
	}
}
