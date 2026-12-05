/* UnrealDocs — fast navigation in the UnrealIRCd documentation */
(function () {
	"use strict";
	const CFG = window.UNREALDOCS;
	const I = window.UNREALDOCS_I18N;
	const t = (k, ...a) => I.t(k, ...a);
	const SITE = "https://www.unrealircd.org/docs/";
	const $ = (id) => document.getElementById(id);
	const LS = {
		get(k, d) { try { const v = localStorage.getItem("unrealdocs." + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
		set(k, v) { try { localStorage.setItem("unrealdocs." + k, JSON.stringify(v)); } catch (e) {} }
	};

	const state = {
		page: null, anchor: null,
		mode: LS.get("mode", "reader"),
		lang: LS.get("lang", "en"),
		favs: LS.get("favs", []),
		recent: LS.get("recent", []),
		back: [], fwd: []
	};
	const memo = new Map(); // client-side cache of loaded pages

	/* ---------- helpers ---------- */
	const norm = (t) => String(t || "").trim().replace(/ /g, "_");
	const label = (t) => {
		for (const g of CFG.catalog) if (g.pages[t]) return I.page(t, g.pages[t]);
		return t.replace(/_/g, " ");
	};
	const siteUrl = (t, a) => SITE + encodeURIComponent(norm(t))
		.replace(/%2F/g, "/").replace(/%3A/g, ":").replace(/%27/g, "'").replace(/%28/g, "(").replace(/%29/g, ")")
		+ (a ? "#" + encodeURIComponent(a) : "");
	const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
	const splitTarget = (t) => { const i = t.indexOf("#"); return i < 0 ? [t, null] : [t.slice(0, i), decodeURIComponent(t.slice(i + 1))]; };

	/* ---------- sidebar ---------- */
	function renderCatalog() {
		const open = Object.assign({ start: true, config: true }, LS.get("open", {}));
		const html = CFG.catalog.map((g) => `
			<div class="ud-group ${open[g.id] ? "open" : ""}" data-gid="${esc(g.id)}">
				<button class="ud-group-title ud-toggle"><i class="fas ${esc(g.icon)}"></i> ${esc(I.group(g.id, g.title))}
					<span class="ud-count">${Object.keys(g.pages).length}</span><i class="fas fa-chevron-down ud-chev"></i></button>
				<ul class="ud-list">${Object.entries(g.pages).map(([p, l]) =>
					`<li><a href="#${esc(p)}" data-wiki="${esc(p)}" data-search="${esc((I.page(p, l) + " " + l + " " + p.replace(/_/g, " ")).toLowerCase())}">${esc(I.page(p, l))}</a></li>`).join("")}
				</ul>
			</div>`).join("");
		$("ud-catalog").innerHTML = html;
		if ($("ud-filter").value) onFilter();
	}
	document.querySelector("#ud-app .ud-side").addEventListener("click", (e) => {
		const b = e.target.closest(".ud-toggle");
		if (!b) return;
		const g = b.parentElement; g.classList.toggle("open");
		const o = LS.get("open", {}); o[g.dataset.gid] = g.classList.contains("open"); LS.set("open", o);
	});

	/* ---------- language ---------- */
	function applyStatic() {
		document.querySelectorAll("#ud-app [data-i18n]").forEach((el) => { el.textContent = t(el.dataset.i18n); });
		document.querySelectorAll("#ud-app [data-i18n-ph]").forEach((el) => { el.placeholder = t(el.dataset.i18nPh); });
		document.querySelectorAll("#ud-app [data-i18n-title]").forEach((el) => { el.title = t(el.dataset.i18nTitle); });
	}
	function setLang(l) {
		I.setLang(l); state.lang = I.lang; LS.set("lang", I.lang);
		$("ud-lang").value = I.lang;
		document.getElementById("ud-app").setAttribute("lang", I.lang);
		applyStatic(); renderCatalog(); renderFavs(); renderRecent();
		if (state.page) show();
	}
	$("ud-lang").innerHTML = I.LANGS.map((l) => `<option value="${l}">${l.toUpperCase()} — ${esc(I.NAMES[l])}</option>`).join("");
	$("ud-lang").addEventListener("change", (e) => setLang(e.target.value));
	const errMsg = (err) => (err && err.error && t("err_" + err.error) !== "err_" + err.error) ? t("err_" + err.error) : t("loadError");

	function renderMini(listId, blockId, items) {
		const block = $(blockId);
		block.hidden = items.length === 0;
		// Favorites open by default, Recent closed by default; user choice is remembered
		const o = LS.get("open", {});
		const gid = block.dataset.gid;
		block.classList.toggle("open", gid in o ? !!o[gid] : gid === "_favs");
		$(listId.replace("-list", "-count")).textContent = items.length;
		$(listId).innerHTML = items.map((p) =>
			`<li><a href="#${esc(p)}" data-wiki="${esc(p)}">${esc(label(p))}</a></li>`).join("");
	}
	const renderFavs = () => renderMini("ud-fav-list", "ud-fav-block", state.favs);
	const renderRecent = () => renderMini("ud-recent-list", "ud-recent-block", state.recent.slice(0, 8));

	function markActive() {
		document.querySelectorAll(".ud-side a[data-wiki]").forEach((a) =>
			a.classList.toggle("active", norm(a.dataset.wiki) === norm(state.page)));
		const isFav = state.favs.includes(norm(state.page));
		$("ud-fav").innerHTML = `<i class="${isFav ? "fas" : "far"} fa-star"></i>`;
		$("ud-fav").title = isFav ? t("favRemove") : t("favAdd");
	}

	/* ---------- filter + wiki search ---------- */
	let searchTimer = null;
	function onFilter() {
		const q = $("ud-filter").value.trim().toLowerCase();
		document.querySelectorAll("#ud-catalog .ud-group").forEach((g) => {
			let n = 0;
			g.querySelectorAll("li").forEach((li) => {
				const ok = !q || li.firstElementChild.dataset.search.includes(q);
				li.hidden = !ok; if (ok) n++;
			});
			g.hidden = n === 0;
			g.classList.toggle("filtering", !!q);
		});
		clearTimeout(searchTimer);
		const box = $("ud-search-results");
		if (q.length < 3) { box.hidden = true; box.innerHTML = ""; return; }
		searchTimer = setTimeout(() => wikiSearch(q), 350);
	}

	async function wikiSearch(q) {
		const box = $("ud-search-results");
		box.hidden = false;
		box.innerHTML = `<div class="ud-muted"><i class="fas fa-spinner fa-spin"></i> ${esc(t("searching"))}</div>`;
		try {
			const r = await fetch(CFG.proxy + "?search=" + encodeURIComponent(q), { credentials: "same-origin" });
			const j = await r.json();
			if (!r.ok) throw j;
			if (!j.results.length) { box.innerHTML = `<div class="ud-muted">${esc(t("noResults"))}</div>`; return; }
			box.innerHTML = `<div class="ud-group-title"><i class="fas fa-globe"></i> Wiki</div><ul class="ud-list">` +
				j.results.map((x) => `<li><a href="#${esc(norm(x.title))}" data-wiki="${esc(norm(x.title))}">${esc(x.title)}
					<small>${esc(x.snippet).slice(0, 110)}</small></a></li>`).join("") + "</ul>";
		} catch (err) {
			const fb = (err && err.fallback) || ("https://www.unrealircd.org/docwiki/index.php?title=Special:Search&search=" + encodeURIComponent(q));
			box.innerHTML = `<div class="ud-muted">${esc(t("searchDown"))} <a target="_blank" rel="noopener" href="${esc(fb)}">${esc(t("searchSite"))}</a></div>`;
		}
	}

	/* ---------- display ---------- */
	async function loadReader(page, anchor) {
		const art = $("ud-reader");
		const key = norm(page);
		$("ud-toc").hidden = true;
		if (!memo.has(key)) art.innerHTML = `<div class="ud-loading"><i class="fas fa-spinner fa-spin"></i> ${esc(t("loading", label(page)))}</div>`;
		try {
			let j = memo.get(key);
			if (!j) {
				const r = await fetch(CFG.proxy + "?page=" + encodeURIComponent(key), { credentials: "same-origin" });
				j = await r.json();
				if (!r.ok) throw j;
				memo.set(key, j);
			}
			if (norm(state.page) !== key) return; // user navigated away meanwhile
			const note = t("enOnly");
			art.innerHTML = `<h2 class="ud-title">${esc(j.title)}</h2>` +
				(note ? `<div class="ud-en-note"><i class="fas fa-info-circle"></i> ${esc(note)}</div>` : "") + j.html;
			renderToc(j.sections);
			$("ud-crumb").textContent = label(page);
			if (anchor) scrollToAnchor(anchor); else art.scrollTop = 0;
		} catch (err) {
			art.innerHTML = `<div class="alert alert-warning">
				${esc(errMsg(err))} —
				<a target="_blank" rel="noopener" href="${esc(siteUrl(page, anchor))}">${esc(t("openSiteLc"))}</a>
				${esc(t("or"))} <a href="#" data-action="iframe">${esc(t("showIframe"))}</a>.</div>`;
		}
	}

	function renderToc(sections) {
		const toc = $("ud-toc");
		if (!sections || sections.length < 3) { toc.hidden = true; return; }
		toc.innerHTML = `<div class="ud-group-title">${esc(t("onPage"))}</div>` + sections.map((s) =>
			`<a href="#" data-anchor="${esc(s.anchor)}" class="lvl${Math.min(s.level, 3)}">${esc(s.line)}</a>`).join("");
		toc.hidden = false;
	}

	function scrollToAnchor(a) {
		const art = $("ud-reader");
		let el = null;
		try { el = art.querySelector("#" + CSS.escape(a)); } catch (e) {}
		if (!el) el = art.querySelector(`[name="${CSS.escape(a)}"]`);
		if (el) el.scrollIntoView({ behavior: "smooth", block: "start" });
	}

	let frameTimer = null;
	function loadIframe(page, anchor) {
		const url = siteUrl(page, anchor);
		const f = $("ud-frame");
		$("ud-frame-hint").hidden = true;
		$("ud-frame-hint-open").href = url;
		clearTimeout(frameTimer);
		frameTimer = setTimeout(() => { $("ud-frame-hint").hidden = false; }, 6000);
		f.onload = () => clearTimeout(frameTimer);
		if (f.src !== url) f.src = url;
		$("ud-crumb").textContent = label(page);
	}

	function applyMode() {
		const reader = state.mode === "reader";
		$("ud-reader").hidden = !reader;
		$("ud-frame-wrap").hidden = reader;
		if (!reader) $("ud-toc").hidden = true;
		$("ud-mode-reader").classList.toggle("active", reader);
		$("ud-mode-iframe").classList.toggle("active", !reader);
	}

	function show() {
		const { page, anchor } = state;
		$("ud-open").href = siteUrl(page, anchor);
		applyMode();
		if (state.mode === "reader") loadReader(page, anchor); else loadIframe(page, anchor);
		markActive();
		$("ud-back").disabled = !state.back.length;
		$("ud-fwd").disabled = !state.fwd.length;
	}

	function go(target, opts = {}) {
		let [page, anchor] = splitTarget(target);
		page = norm(page);
		if (!page) return;
		if (state.page && !opts.history) {
			if (norm(state.page) === page && anchor) { state.anchor = anchor; if (state.mode === "reader") scrollToAnchor(anchor); else loadIframe(page, anchor); return; }
			state.back.push(state.page + (state.anchor ? "#" + state.anchor : ""));
			state.fwd = [];
		}
		state.page = page; state.anchor = anchor;
		state.recent = [page, ...state.recent.filter((p) => p !== page)].slice(0, 15);
		LS.set("recent", state.recent); LS.set("last", page);
		renderRecent();
		const h = "#" + page + (anchor ? "#" + anchor : "");
		if (location.hash !== h) history.replaceState(null, "", h);
		show();
	}

	/* ---------- events ---------- */
	document.addEventListener("click", (e) => {
		const a = e.target.closest("#ud-app a, #ud-app [data-action]");
		if (!a) return;
		if (a.dataset.action === "iframe") { e.preventDefault(); setMode("iframe"); return; }
		if (a.dataset.wiki) { e.preventDefault(); go(a.dataset.wiki); return; }
		if (a.dataset.anchor !== undefined && a.closest("#ud-reader, #ud-toc")) { e.preventDefault(); state.anchor = a.dataset.anchor; scrollToAnchor(a.dataset.anchor); }
	});

	function setMode(m) { state.mode = m; LS.set("mode", m); show(); }
	$("ud-mode-reader").onclick = () => setMode("reader");
	$("ud-mode-iframe").onclick = () => setMode("iframe");
	$("ud-frame-hint-reader").onclick = (e) => { e.preventDefault(); setMode("reader"); };

	$("ud-back").onclick = () => { if (!state.back.length) return; state.fwd.push(state.page + (state.anchor ? "#" + state.anchor : "")); go(state.back.pop(), { history: true }); };
	$("ud-fwd").onclick = () => { if (!state.fwd.length) return; state.back.push(state.page + (state.anchor ? "#" + state.anchor : "")); go(state.fwd.pop(), { history: true }); };

	$("ud-fav").onclick = () => {
		const p = norm(state.page);
		state.favs = state.favs.includes(p) ? state.favs.filter((x) => x !== p) : [...state.favs, p];
		LS.set("favs", state.favs); renderFavs(); markActive();
	};
	$("ud-copy").onclick = async () => {
		const url = siteUrl(state.page, state.anchor);
		try { await navigator.clipboard.writeText(url); $("ud-copy").innerHTML = '<i class="fas fa-check"></i>'; }
		catch (e) { prompt(t("linkPrompt"), url); }
		setTimeout(() => { $("ud-copy").innerHTML = '<i class="fas fa-link"></i>'; }, 1200);
	};

	$("ud-filter").addEventListener("input", onFilter);
	$("ud-filter").addEventListener("keydown", (e) => {
		if (e.key === "Enter") {
			const first = document.querySelector("#ud-catalog li:not([hidden]) a, #ud-search-results a[data-wiki]");
			if (first) go(first.dataset.wiki);
		} else if (e.key === "Escape") { e.target.value = ""; onFilter(); e.target.blur(); }
	});
	document.addEventListener("keydown", (e) => {
		const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName);
		if (e.key === "/" && !typing) { e.preventDefault(); $("ud-filter").focus(); }
		if (e.altKey && e.key === "ArrowLeft") $("ud-back").click();
		if (e.altKey && e.key === "ArrowRight") $("ud-fwd").click();
	});
	window.addEventListener("hashchange", () => {
		const t = decodeURIComponent(location.hash.slice(1));
		const cur = state.page + (state.anchor ? "#" + state.anchor : "");
		if (t && t !== cur) go(t);
	});

	/* ---------- fit to viewport (no scrolling below the fold) ---------- */
	const app = $("ud-app");
	let fitRaf = 0;
	// height of fixed/sticky bars pinned to the bottom of the screen (the panel footer is "fixed-bottom")
	function bottomInset() {
		let inset = 0;
		document.querySelectorAll("body *").forEach((el) => {
			if (app.contains(el) || el.contains(app)) return;
			const cs = getComputedStyle(el);
			if (cs.position !== "fixed" && cs.position !== "sticky") return;
			if (cs.display === "none" || cs.visibility === "hidden") return;
			const r = el.getBoundingClientRect();
			if (r.height > 0 && r.width > window.innerWidth / 2 && r.bottom >= window.innerHeight - 1 && r.top > window.innerHeight / 2)
				inset = Math.max(inset, window.innerHeight - r.top);
		});
		return inset;
	}
	function fit() {
		cancelAnimationFrame(fitRaf);
		fitRaf = requestAnimationFrame(() => {
			const mobile = window.matchMedia("(max-width: 768px)").matches;
			// no page scrollbar on this page (desktop): only the sidebar and the doc scroll
			document.documentElement.classList.toggle("ud-noscroll", !mobile);
			if (mobile) { app.style.height = ""; return; }
			if (window.scrollY) window.scrollTo(0, 0);
			const top = app.getBoundingClientRect().top + window.scrollY;
			app.style.height = Math.max(320, Math.floor(window.innerHeight - top - bottomInset())) + "px";
		});
	}
	window.addEventListener("resize", fit);
	window.addEventListener("load", fit);
	if (window.ResizeObserver) {
		// navbar wrapping, alerts appearing above the plugin, etc.
		const prev = app.previousElementSibling || app.parentElement;
		new ResizeObserver(fit).observe(document.body);
		if (prev) new ResizeObserver(fit).observe(prev);
	}
	fit();

	/* ---------- start ---------- */
	setLang(state.lang);
	go(decodeURIComponent(location.hash.slice(1)) || LS.get("last", "Main_Page"));
})();
