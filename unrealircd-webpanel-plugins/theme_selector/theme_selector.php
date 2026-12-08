<?php
/**
 * Theme Selector — UnrealIRCd Admin Panel plugin
 *
 * Lets an admin pick a panel-wide theme from General Settings.
 * Every theme is a folder in plugins/theme_selector/themes/<slug>/ containing:
 *   - theme.css   (required) the stylesheet, loaded after the panel's own CSS
 *   - theme.json  (optional) {"name", "author", "description", "preview": ["#hex", ...]}
 * Drop a new folder in themes/ and it shows up automatically.
 */

class theme_selector
{
	public $name = "Theme Selector";
	public $author = "Madrix";
	public $version = "1.0";
	public $description = "Choose a visual theme for the admin panel (General Settings).";
	public $email = "";

	const SETTING = "theme_selector_theme";

	function __construct()
	{
		Hook::func(HOOKTYPE_HEADER, 'theme_selector::header');
		Hook::func(HOOKTYPE_GENERAL_SETTINGS, 'theme_selector::settings_card');
		Hook::func(HOOKTYPE_GENERAL_SETTINGS_POST, 'theme_selector::settings_save');
	}

	/** Returns [slug => meta] for every valid theme folder. */
	public static function themes()
	{
		static $cache = null;
		if ($cache !== null)
			return $cache;

		$cache = [];
		foreach (glob(__DIR__ . "/themes/*/theme.css") as $css)
		{
			$dir = dirname($css);
			$slug = basename($dir);
			if (!preg_match('/^[A-Za-z0-9_-]+$/', $slug))
				continue;

			$meta = [];
			if (is_file("$dir/theme.json"))
			{
				$json = json_decode(file_get_contents("$dir/theme.json"), true);
				if (is_array($json))
					$meta = $json;
			}
			$cache[$slug] = [
				"name"        => isset($meta["name"]) ? (string)$meta["name"] : ucwords(str_replace(['-', '_'], ' ', $slug)),
				"author"      => isset($meta["author"]) ? (string)$meta["author"] : "",
				"description" => isset($meta["description"]) ? (string)$meta["description"] : "",
				"preview"     => (isset($meta["preview"]) && is_array($meta["preview"])) ? $meta["preview"] : [],
				"mtime"       => filemtime($css),
			];
		}
		ksort($cache);
		return $cache;
	}

	/** Slug of the active theme, or null for the panel default. */
	public static function current()
	{
		$t = get_config(self::SETTING);
		$themes = self::themes();
		return (is_string($t) && isset($themes[$t])) ? $t : null;
	}

	private static function css_url($slug)
	{
		$themes = self::themes();
		return get_config("base_url") . "plugins/theme_selector/themes/" . rawurlencode($slug)
			. "/theme.css?v=" . (int)$themes[$slug]["mtime"];
	}

	/** HOOKTYPE_HEADER — load the active theme after the panel's own CSS. */
	public static function header(&$unused)
	{
		$cur = self::current();
		/* The header is sent before General Settings saves the form, so honour a just-submitted choice. */
		if (isset($_POST["submit"], $_POST["ts_theme"]) && is_string($_POST["ts_theme"])
			&& current_user_can(PERMISSION_MANAGE_USERS))
		{
			$p = $_POST["ts_theme"];
			if ($p === "" || isset(self::themes()[$p]))
				$cur = ($p === "") ? null : $p;
		}
		$href = $cur ? self::css_url($cur) : "";
		echo '<link id="theme-selector-css" rel="stylesheet"' . ($href ? ' href="' . h($href) . '"' : ' disabled') . ">\n";
	}

	/** HOOKTYPE_GENERAL_SETTINGS — the picker card. */
	public static function settings_card(&$unused)
	{
		$canEdit = current_user_can(PERMISSION_MANAGE_USERS);
		$cur = self::current();
		$themes = self::themes();
		$options = ["" => ["name" => "Default", "description" => "Original panel look", "preview" => ["#343a40", "#ffffff", "#007bff"], "author" => ""]] + $themes;
		?>
<style>
.ts-grid { display:flex; flex-wrap:wrap; gap:12px; margin-top:8px; }
.ts-option { cursor:pointer; margin:0; }
.ts-option input { position:absolute; opacity:0; pointer-events:none; }
.ts-tile { width:180px; padding:10px 12px; border-radius:12px; border:2px solid rgba(128,128,128,.3); transition:border-color .2s, transform .15s, box-shadow .2s; }
.ts-option:hover .ts-tile { transform:translateY(-2px); }
.ts-option input:checked + .ts-tile { border-color:#22e3ff; box-shadow:0 0 0 3px rgba(34,227,255,.25); }
.ts-option input:disabled + .ts-tile { opacity:.6; cursor:not-allowed; }
.ts-swatch { display:flex; height:34px; border-radius:8px; overflow:hidden; margin-bottom:8px; }
.ts-swatch span { flex:1; }
.ts-name { font-weight:600; }
.ts-desc { font-size:.78rem; opacity:.75; line-height:1.25; }
</style>
<div class="card m-1" style="padding:5px 20px 12px;max-width:fit-content">
	<h6>Panel Theme</h6>
	<i>Applies to every user of the panel. Click a theme to preview it, then Save.</i>
	<div class="ts-grid">
	<?php foreach ($options as $slug => $t):
		$slug = (string)$slug;
		$checked = ($slug === (string)$cur) ? " checked" : "";
		$colors = $t["preview"] ?: ["#888"];
		$href = $slug === "" ? "" : self::css_url($slug);
	?>
		<label class="ts-option">
			<input type="radio" name="ts_theme" value="<?php echo h($slug); ?>" data-href="<?php echo h($href); ?>"<?php echo $checked; echo $canEdit ? "" : " disabled"; ?>>
			<div class="ts-tile">
				<div class="ts-swatch"><?php foreach ($colors as $c) echo '<span style="background:' . h(preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) ? $c : '#888') . '"></span>'; ?></div>
				<div class="ts-name"><?php echo h($t["name"]); ?></div>
				<div class="ts-desc"><?php echo h($t["description"]); ?><?php if (!empty($t["author"])) echo "<br>by " . h($t["author"]); ?></div>
			</div>
		</label>
	<?php endforeach; ?>
	</div>
</div>
<script>
document.querySelectorAll('input[name="ts_theme"]').forEach(function (r) {
	r.addEventListener('change', function () {
		var l = document.getElementById('theme-selector-css');
		if (!l) return;
		var href = r.getAttribute('data-href');
		if (href) { l.disabled = false; l.href = href; }
		else { l.disabled = true; l.removeAttribute('href'); }
	});
});
</script>
		<?php
	}

	/** HOOKTYPE_GENERAL_SETTINGS_POST — save the choice (only reached when the user can edit settings). */
	public static function settings_save(&$post)
	{
		global $config;
		if (!isset($post["ts_theme"]) || !is_string($post["ts_theme"]))
			return;

		$val = $post["ts_theme"];
		if ($val !== "" && !isset(self::themes()[$val]))
		{
			Message::Fail("Unknown theme: " . h($val));
			return;
		}
		if ($val === (string)self::current())
			return;

		$config[self::SETTING] = $val;
		write_config(self::SETTING);
		$name = $val === "" ? "Default" : self::themes()[$val]["name"];
		Message::Success("Panel theme set to " . h($name) . ". Reload the page if it doesn't apply right away.");
	}
}
