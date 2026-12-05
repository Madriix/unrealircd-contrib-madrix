<?php
/**
 * UnrealDocs — proxy côté serveur vers le wiki UnrealIRCd.
 *  - ?page=Nom_De_Page  -> {title, html, sections}  (HTML nettoyé)
 *  - ?search=texte      -> {results:[{title, snippet}]}
 * L'inclusion de common.php impose une session panel valide (sinon 403/redirect).
 */
require_once dirname(__DIR__, 2) . "/inc/common.php";

const UD_BASE   = "https://www.unrealircd.org";
const UD_API    = UD_BASE . "/docwiki/api.php";
const UD_INDEX  = UD_BASE . "/docwiki/index.php";
const UD_TTL    = 21600; // 6 h
const UD_UA     = "UnrealIRCd-webpanel-UnrealDocs/1.0";

header("Content-Type: application/json; charset=utf-8");
header("X-Content-Type-Options: nosniff");

function ud_out($data, int $code = 200)
{
	http_response_code($code);
	echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

function ud_valid_title(string $t): bool
{
	return $t !== "" && mb_strlen($t) <= 200
		&& preg_match('~^[\p{L}\p{N} _\-.()/:\'&,+!]+$~u', $t)
		&& !str_contains($t, '..');
}

function ud_cache_dir(): string
{
	$dir = sys_get_temp_dir() . "/unrealdocs-cache";
	if (!is_dir($dir))
		@mkdir($dir, 0700, true);
	return $dir;
}

function ud_http_get(string $url): ?string
{
	$cache = ud_cache_dir() . "/" . sha1($url) . ".cache";
	if (is_file($cache) && (time() - filemtime($cache)) < UD_TTL)
		return file_get_contents($cache);

	$ch = curl_init($url);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS => 3,
		CURLOPT_TIMEOUT => 12,
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_USERAGENT => UD_UA,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
	]);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);

	if ($body === false || $code < 200 || $code >= 300) {
		// En cas d'échec, servir une version périmée du cache si elle existe
		return is_file($cache) ? file_get_contents($cache) : null;
	}
	@file_put_contents($cache, $body, LOCK_EX);
	return $body;
}

/** Transforme un href du wiki en nom de page interne, ou null. */
function ud_wiki_target(string $href): ?string
{
	$href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, "UTF-8");
	$href = preg_replace('~^https?://(www\.)?unrealircd\.org~i', '', $href);
	if (preg_match('~^/docs/([^?#]+)(#.*)?$~', $href, $m))
		return rawurldecode($m[1]) . ($m[2] ?? "");
	if (preg_match('~^/docwiki/index\.php\?title=([^&#]+)(?:&[^#]*)?(#.*)?$~', $href, $m)
	    && !preg_match('~[?&]action=(edit|history|raw)~', $href))
		return rawurldecode(str_replace('+', ' ', $m[1])) . ($m[2] ?? "");
	return null;
}

function ud_abs_url(string $u): string
{
	if (str_starts_with($u, "//")) return "https:" . $u;
	if (str_starts_with($u, "/")) return UD_BASE . $u;
	return $u;
}

/** Nettoyage par liste blanche : pas de scripts, pas d'handlers, liens réécrits. */
function ud_sanitize(string $html): string
{
	if (!class_exists("DOMDocument")) {
		$allowed = "<p><a><h1><h2><h3><h4><h5><h6><ul><ol><li><dl><dt><dd><pre><code><tt><kbd><b><i><strong><em><u><s><br><hr><table><thead><tbody><tr><th><td><div><span><img><blockquote><sup><sub><small>";
		return strip_tags($html, $allowed);
	}

	$allowedTags = array_flip(["p","a","h1","h2","h3","h4","h5","h6","ul","ol","li","dl","dt","dd",
		"pre","code","tt","kbd","samp","var","b","i","strong","em","u","s","del","ins","br","hr",
		"table","thead","tbody","tfoot","tr","th","td","caption","colgroup","col","div","span","img",
		"blockquote","sup","sub","small","big","abbr","cite","q","mark","figure","figcaption","center","font"]);
	$dropWithContent = array_flip(["script","style","iframe","object","embed","form","input","button",
		"select","textarea","link","meta","noscript","svg","math","template","frame","frameset","base"]);
	$allowedAttrs = array_flip(["href","src","alt","title","id","class","colspan","rowspan","width",
		"height","align","valign","style","name","start","type","lang","dir"]);

	$doc = new DOMDocument();
	libxml_use_internal_errors(true);
	$doc->loadHTML('<?xml encoding="utf-8"?><div id="ud-root">' . $html . '</div>',
		LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
	libxml_clear_errors();

	$xp = new DOMXPath($doc);
	// 1) éléments dangereux supprimés avec leur contenu
	foreach (iterator_to_array($xp->query("//*")) as $el) {
		if (!$el->parentNode) continue;
		$tag = strtolower($el->nodeName);
		if (isset($dropWithContent[$tag])) { $el->parentNode->removeChild($el); continue; }
		if (!isset($allowedTags[$tag])) {
			// balise inconnue : on garde le contenu, on retire la balise
			while ($el->firstChild) $el->parentNode->insertBefore($el->firstChild, $el);
			$el->parentNode->removeChild($el);
		}
	}
	// 2) bloc "modifier" de MediaWiki
	foreach (iterator_to_array($xp->query("//*[contains(concat(' ',normalize-space(@class),' '),' mw-editsection ')]")) as $el)
		$el->parentNode?->removeChild($el);

	// 3) attributs
	foreach (iterator_to_array($xp->query("//*")) as $el) {
		foreach (iterator_to_array($el->attributes) as $attr) {
			$n = strtolower($attr->name);
			$v = $attr->value;
			if (!isset($allowedAttrs[$n])) { $el->removeAttribute($attr->name); continue; }
			if ($n === "style" && preg_match('~url\s*\(|expression|@import|behavior~i', $v))
				$el->removeAttribute($attr->name);
		}
		$tag = strtolower($el->nodeName);
		if ($tag === "a" && $el->hasAttribute("href")) {
			$href = trim($el->getAttribute("href"));
			if (str_starts_with($href, "#")) {
				$el->setAttribute("data-anchor", substr($href, 1));
			} elseif (($t = ud_wiki_target($href)) !== null) {
				$el->setAttribute("data-wiki", $t);
				$el->setAttribute("href", "#" . $t);
			} elseif (preg_match('~^(https?|ircs?|mailto):~i', $href) || str_starts_with($href, "/")) {
				$el->setAttribute("href", ud_abs_url($href));
				$el->setAttribute("target", "_blank");
				$el->setAttribute("rel", "noopener noreferrer");
			} else {
				$el->removeAttribute("href");
			}
		}
		if ($tag === "img") {
			$src = trim($el->getAttribute("src"));
			if (preg_match('~^(https?:)?//|^/~i', $src)) $el->setAttribute("src", ud_abs_url($src));
			else $el->parentNode?->removeChild($el);
			$el->setAttribute("loading", "lazy");
		}
	}

	$root = $doc->getElementById("ud-root");
	$out = "";
	foreach ($root?->childNodes ?? [] as $child)
		$out .= $doc->saveHTML($child);
	return $out;
}

/* ---------------------------------------------------------------- */

if (isset($_GET["search"])) {
	$q = trim((string)$_GET["search"]);
	if ($q === "" || mb_strlen($q) > 100)
		ud_out(["results" => []]);
	$url = UD_API . "?" . http_build_query([
		"action" => "query", "list" => "search", "srsearch" => $q, "srlimit" => 20,
		"srprop" => "snippet", "format" => "json", "formatversion" => 2,
	]);
	$raw = ud_http_get($url);
	$json = $raw ? json_decode($raw, true) : null;
	if (!is_array($json) || !isset($json["query"]["search"]))
		ud_out(["error" => "search_unavailable", "fallback" => UD_INDEX . "?" . http_build_query(["search" => $q, "title" => "Special:Search"])], 502);
	$res = [];
	foreach ($json["query"]["search"] as $r)
		$res[] = ["title" => $r["title"], "snippet" => strip_tags($r["snippet"] ?? "")];
	ud_out(["results" => $res]);
}

$page = trim((string)($_GET["page"] ?? ""));
if (!ud_valid_title($page))
	ud_out(["error" => "invalid_title"], 400);

$title = null; $html = null; $sections = [];

// 1) API MediaWiki
$raw = ud_http_get(UD_API . "?" . http_build_query([
	"action" => "parse", "page" => $page, "prop" => "text|sections|displaytitle",
	"redirects" => 1, "disableeditsection" => 1, "disabletoc" => 1,
	"format" => "json", "formatversion" => 2,
]));
$json = $raw ? json_decode($raw, true) : null;
if (is_array($json) && isset($json["parse"]["text"])) {
	$title = $json["parse"]["title"];
	$html = $json["parse"]["text"];
	foreach ($json["parse"]["sections"] ?? [] as $s)
		$sections[] = ["level" => (int)$s["toclevel"], "line" => strip_tags($s["line"]), "anchor" => $s["anchor"]];
} elseif (is_array($json) && isset($json["error"])) {
	ud_out(["error" => "not_found", "code" => $json["error"]["code"] ?? ""], 404);
} else {
	// 2) Repli : index.php?action=render (HTML brut du contenu)
	$html = ud_http_get(UD_INDEX . "?" . http_build_query(["title" => $page, "action" => "render"]));
	$title = str_replace("_", " ", $page);
	if ($html === null)
		ud_out(["error" => "unreachable"], 502);
}

ud_out([
	"title" => $title,
	"page" => $page,
	"url" => UD_BASE . "/docs/" . str_replace(["%2F", "%3A"], ["/", ":"], rawurlencode(str_replace(" ", "_", $title))),
	"sections" => $sections,
	"html" => ud_sanitize($html),
]);
