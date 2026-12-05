<?php
require_once dirname(__DIR__, 2) . "/inc/common.php";
$title = "UnrealIRCd Documentation";
require_once dirname(__DIR__, 2) . "/inc/header.php";

$catalog = require __DIR__ . "/catalog.php";
$assets = get_config("base_url") . "plugins/unrealdocs/assets/";
$v = "1.1.4";
?>
<link rel="stylesheet" href="<?php echo htmlspecialchars($assets . "unrealdocs.css?v=" . $v); ?>">

<div id="ud-app" class="ud-app">
	<aside class="ud-side">
		<div class="ud-search">
			<i class="fas fa-search"></i>
			<input id="ud-filter" type="search" class="form-control form-control-sm"
			       data-i18n-ph="filter" placeholder="Filter / search…  ( / )" autocomplete="off">
		</div>
		<div id="ud-search-results" class="ud-search-results" hidden></div>

		<div id="ud-fav-block" class="ud-group ud-collapsible" data-gid="_favs" hidden>
			<button class="ud-group-title ud-toggle"><i class="fas fa-star"></i> <span data-i18n="favs">Favorites</span>
				<span class="ud-count" id="ud-fav-count"></span><i class="fas fa-chevron-down ud-chev"></i></button>
			<ul id="ud-fav-list" class="ud-list"></ul>
		</div>
		<div id="ud-recent-block" class="ud-group ud-collapsible" data-gid="_recent" hidden>
			<button class="ud-group-title ud-toggle"><i class="fas fa-history"></i> <span data-i18n="recent">Recent</span>
				<span class="ud-count" id="ud-recent-count"></span><i class="fas fa-chevron-down ud-chev"></i></button>
			<ul id="ud-recent-list" class="ud-list"></ul>
		</div>

		<nav id="ud-catalog"></nav>

		<div class="ud-group ud-ext">
			<div class="ud-group-title"><i class="fas fa-external-link-alt"></i> <span data-i18n="links">Useful links</span></div>
			<ul class="ud-list">
				<li><a target="_blank" rel="noopener" href="https://forums.unrealircd.org/" data-i18n="forums">Support forums</a></li>
				<li><a target="_blank" rel="noopener" href="https://bugs.unrealircd.org/" data-i18n="bugs">Bug tracker</a></li>
				<li><a target="_blank" rel="noopener" href="https://github.com/unrealircd/unrealircd">GitHub</a></li>
				<li><a target="_blank" rel="noopener" href="https://www.unrealircd.org/api/" data-i18n="doxygen">Module API (Doxygen)</a></li>
				<li><a target="_blank" rel="noopener" href="https://www.unrealircd.org/download/" data-i18n="download">Downloads</a></li>
			</ul>
		</div>
	</aside>

	<section class="ud-main">
		<div class="ud-toolbar">
			<button id="ud-back" class="btn btn-sm btn-outline-secondary" data-i18n-title="back"><i class="fas fa-arrow-left"></i></button>
			<button id="ud-fwd" class="btn btn-sm btn-outline-secondary" data-i18n-title="fwd"><i class="fas fa-arrow-right"></i></button>
			<div id="ud-crumb" class="ud-crumb"></div>
			<div class="btn-group btn-group-sm ud-mode" role="group">
				<button id="ud-mode-reader" class="btn btn-outline-primary" data-i18n-title="readerTitle">
					<i class="fas fa-book-open"></i> <span data-i18n="reader">Reader</span>
				</button>
				<button id="ud-mode-iframe" class="btn btn-outline-primary" data-i18n-title="siteTitle">
					<i class="fas fa-window-maximize"></i> <span data-i18n="site">Website</span>
				</button>
			</div>
			<button id="ud-fav" class="btn btn-sm btn-outline-warning"><i class="far fa-star"></i></button>
			<button id="ud-copy" class="btn btn-sm btn-outline-secondary" data-i18n-title="copy"><i class="fas fa-link"></i></button>
			<a id="ud-open" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" data-i18n-title="open">
				<i class="fas fa-external-link-alt"></i>
			</a>
			<div class="ud-lang">
				<i class="fas fa-globe"></i>
				<select id="ud-lang" class="form-select form-select-sm" data-i18n-title="lang"></select>
			</div>
		</div>

		<div class="ud-body">
			<article id="ud-reader" class="ud-reader"></article>
			<aside id="ud-toc" class="ud-toc" hidden></aside>
			<div id="ud-frame-wrap" class="ud-frame-wrap" hidden>
				<iframe id="ud-frame" title="UnrealIRCd documentation"
				        referrerpolicy="no-referrer"
				        sandbox="allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-forms"></iframe>
				<div id="ud-frame-hint" class="ud-frame-hint" hidden>
					<span data-i18n="frameHint"></span>
					<a id="ud-frame-hint-open" target="_blank" rel="noopener" href="#" data-i18n="openNewTab"></a>
					<span data-i18n="or"></span>
					<a href="#" id="ud-frame-hint-reader" data-i18n="backToReader"></a>.
				</div>
			</div>
		</div>
	</section>
</div>

<script>
	window.UNREALDOCS = {
		proxy: <?php echo json_encode(get_config("base_url") . "plugins/unrealdocs/proxy.php"); ?>,
		catalog: <?php echo json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>
	};
</script>
<script src="<?php echo htmlspecialchars($assets . "i18n.js?v=" . $v); ?>"></script>
<script src="<?php echo htmlspecialchars($assets . "unrealdocs.js?v=" . $v); ?>"></script>
<?php
require_once dirname(__DIR__, 2) . "/inc/footer.php";
