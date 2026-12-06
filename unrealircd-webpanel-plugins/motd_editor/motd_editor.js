/* MOTD Editor - editor, color palette and preview of IRC codes.
 * In the textarea, each IRC code is shown as its Unicode
 * "Control Picture" (U+2400 + code): ␂ bold, ␃ color, ␏ reset...
 */
(function () {
	"use strict";

	const CODES = [0x02, 0x03, 0x04, 0x0F, 0x11, 0x16, 0x1D, 0x1E, 0x1F];
	const P = (c) => String.fromCharCode(0x2400 + c); // code => symbol
	const B = P(0x02), C = P(0x03), H = P(0x04), O = P(0x0F), M = P(0x11),
	      R = P(0x16), I = P(0x1D), S = P(0x1E), U = P(0x1F);
	const PIC_RE = new RegExp("[" + CODES.map(P).join("") + "]", "g");
	const RAW_RE = /[\x02\x03\x04\x0F\x11\x16\x1D\x1E\x1F]/g;
	const MAX_BYTES = 400; // above this the line may be cut off (IRC 512-byte limit)

	/* The 99 IRC colors (0-15 classic, 16-98 extended) */
	const COLORS = [
		"#ffffff","#000000","#00007f","#009300","#ff0000","#7f0000","#9c009c","#fc7f00",
		"#ffff00","#00fc00","#009393","#00ffff","#0000fc","#ff00ff","#7f7f7f","#d2d2d2",
		"#470000","#472100","#474700","#324700","#004700","#00472c","#004747","#002747","#000047","#2e0047","#470047","#47002a",
		"#740000","#743a00","#747400","#517400","#007400","#007449","#007474","#004074","#000074","#4b0074","#740074","#740045",
		"#b50000","#b56300","#b5b500","#7db500","#00b500","#00b571","#00b5b5","#0063b5","#0000b5","#7500b5","#b500b5","#b5006b",
		"#ff0000","#ff8c00","#ffff00","#b2ff00","#00ff00","#00ffa0","#00ffff","#008cff","#0000ff","#a500ff","#ff00ff","#ff0098",
		"#ff5959","#ffb459","#ffff71","#cfff60","#6fff6f","#65ffc9","#6dffff","#59b4ff","#5959ff","#c459ff","#ff66ff","#ff59bc",
		"#ff9c9c","#ffd39c","#ffff9c","#e2ff9c","#9cff9c","#9cffdb","#9cffff","#9cd3ff","#9c9cff","#dc9cff","#ff9cff","#ff94d3",
		"#000000","#131313","#282828","#363636","#4d4d4d","#656565","#818181","#9f9f9f","#bcbcbc","#e2e2e2","#ffffff"
	];

	const $ = (id) => document.getElementById(id);
	const ta = $("motd-text");
	const preview = $("motd-preview");
	if (!ta || !preview) return;

	const store = {
		get(k, d) { try { const v = localStorage.getItem("motd_editor." + k); return v === null ? d : v; } catch (e) { return d; } },
		set(k, v) { try { localStorage.setItem("motd_editor." + k, v); } catch (e) {} }
	};

	const toPics = (s) => s.replace(RAW_RE, (ch) => P(ch.charCodeAt(0)));
	const toRaw = (s) => s.replace(PIC_RE, (ch) => String.fromCharCode(ch.charCodeAt(0) - 0x2400));
	const esc = (s) => s.replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
	const bytes = (s) => new TextEncoder().encode(s).length;

	function textColor(hex) {
		const n = parseInt(hex.slice(1), 16);
		const l = 0.299 * (n >> 16) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255);
		return l > 140 ? "#000" : "#fff";
	}

	/* ---------- Preview ---------- */

	function colorOf(n) {
		if (n === null || n === 99 || n === undefined) return null;
		return COLORS[n] || null;
	}

	function renderLine(line) {
		const st = { b: false, i: false, u: false, s: false, m: false, r: false, fg: null, bg: null };
		let out = "", buf = "";

		function flush() {
			if (!buf) return;
			let fg = st.fg, bg = st.bg;
			if (st.r) { const f = fg; fg = bg || "var(--motd-bg)"; bg = f || "var(--motd-fg)"; }
			const css = [];
			if (fg) css.push("color:" + fg);
			if (bg) css.push("background:" + bg);
			if (st.b) css.push("font-weight:bold");
			if (st.i) css.push("font-style:italic");
			const deco = [];
			if (st.u) deco.push("underline");
			if (st.s) deco.push("line-through");
			if (deco.length) css.push("text-decoration:" + deco.join(" "));
			out += css.length || st.m
				? '<span' + (st.m ? ' class="mono"' : '') + (css.length ? ' style="' + css.join(";") + '"' : '') + '>' + esc(buf) + "</span>"
				: esc(buf);
			buf = "";
		}

		for (let i = 0; i < line.length; i++) {
			const ch = line[i];
			if (ch === B) { flush(); st.b = !st.b; }
			else if (ch === I) { flush(); st.i = !st.i; }
			else if (ch === U) { flush(); st.u = !st.u; }
			else if (ch === S) { flush(); st.s = !st.s; }
			else if (ch === M) { flush(); st.m = !st.m; }
			else if (ch === R) { flush(); st.r = !st.r; }
			else if (ch === O) { flush(); Object.assign(st, { b: false, i: false, u: false, s: false, m: false, r: false, fg: null, bg: null }); }
			else if (ch === C) {
				flush();
				const m = /^(\d{1,2})(?:,(\d{1,2}))?/.exec(line.slice(i + 1));
				if (!m) { st.fg = st.bg = null; }
				else {
					st.fg = colorOf(+m[1]);
					if (m[2] !== undefined) st.bg = colorOf(+m[2]);
					i += m[0].length;
				}
			}
			else if (ch === H) {
				flush();
				const m = /^([0-9a-fA-F]{6})(?:,([0-9a-fA-F]{6}))?/.exec(line.slice(i + 1));
				if (!m) { st.fg = st.bg = null; }
				else {
					st.fg = "#" + m[1];
					if (m[2] !== undefined) st.bg = "#" + m[2];
					i += m[0].length;
				}
			}
			else buf += ch;
		}
		flush();
		return out;
	}

	let prefix = store.get("prefix", "0") === "1";
	let theme = store.get("theme", "dark");

	function update() {
		const lines = ta.value.split("\n");
		const warn = [];
		let maxb = 0;
		const html = lines.map((l, n) => {
			const b = bytes(toRaw(l));
			maxb = Math.max(maxb, b);
			const long = b > MAX_BYTES;
			if (long) warn.push(n + 1);
			const body = renderLine(l) || "&nbsp;";
			return (prefix ? '<span class="pfx">- </span>' : "") + (long ? '<span class="toolong">' + body + "</span>" : body);
		});
		preview.innerHTML = html.join("\n");
		const empty = ta.value.trim() === "";
		$("motd-stats").textContent = empty ? "Empty" : lines.length + " line(s) · longest line: " + maxb + " bytes";
		$("motd-warnings").textContent = warn.length
			? "Line(s) " + warn.slice(0, 15).join(", ") + (warn.length > 15 ? "…" : "") + ": more than " + MAX_BYTES + " bytes, they may be cut off."
			: "";
	}

	function applyView() {
		preview.classList.toggle("dark", theme === "dark");
		preview.classList.toggle("light", theme !== "dark");
		preview.style.setProperty("--motd-fg", theme === "dark" ? "#d4d4d4" : "#111111");
		preview.style.setProperty("--motd-bg", theme === "dark" ? "#1e1f22" : "#ffffff");
		$("motd-prefix").classList.toggle("active", prefix);
		update();
	}

	/* ---------- Editing ---------- */

	let dirty = false;
	let submitting = false;
	const markDirty = () => { dirty = true; };

	function insert(text, selectInside) {
		ta.focus();
		const start = ta.selectionStart;
		if (!document.execCommand || !document.execCommand("insertText", false, text))
			ta.setRangeText(text, ta.selectionStart, ta.selectionEnd, "end");
		if (selectInside) ta.setSelectionRange(start + selectInside[0], start + selectInside[1]);
		markDirty();
		update();
	}

	function wrap(open, close) {
		const s = ta.selectionStart, e = ta.selectionEnd;
		const sel = ta.value.slice(s, e);
		if (sel) insert(open + sel + close, [open.length, open.length + sel.length]);
		else insert(open);
	}

	function toggleCode(code) {
		const ch = P(code);
		if (code === 0x0F) insert(ch);
		else wrap(ch, ch);
	}

	document.querySelectorAll(".motd-toolbar [data-code]").forEach((btn) => {
		btn.addEventListener("click", () => toggleCode(parseInt(btn.dataset.code, 10)));
	});

	/* Codes pasted from an IRC client: make them visible */
	ta.addEventListener("input", () => {
		if (RAW_RE.test(ta.value)) {
			RAW_RE.lastIndex = 0;
			const pos = ta.selectionStart;
			ta.value = toPics(ta.value);
			ta.setSelectionRange(pos, pos);
		}
		markDirty();
		update();
	});

	ta.addEventListener("keydown", (ev) => {
		if (!(ev.ctrlKey || ev.metaKey) || ev.altKey || ev.shiftKey) return;
		const map = { b: 0x02, i: 0x1D, u: 0x1F, r: 0x16, o: 0x0F };
		const k = ev.key.toLowerCase();
		if (map[k] !== undefined) { ev.preventDefault(); toggleCode(map[k]); }
		else if (k === "k") { ev.preventDefault(); openPalette(); }
	});

	/* ---------- Palette ---------- */

	const pal = $("motd-palette");
	const sw = $("motd-swatches");
	let fg = null, bg = null;

	COLORS.forEach((hex, n) => {
		if (n === 16 || (n > 16 && (n - 16) % 12 === 0)) { const d = document.createElement("div"); d.className = "sep"; sw.appendChild(d); }
		const d = document.createElement("div");
		d.className = "sw";
		d.style.background = hex;
		d.style.color = textColor(hex);
		d.textContent = String(n).padStart(2, "0");
		d.title = "Color " + n + " (" + hex + ")";
		d.dataset.n = n;
		sw.appendChild(d);
	});

	function showPick() {
		const show = (el, n) => {
			el.textContent = n === null ? "—" : String(n).padStart(2, "0");
			el.style.background = n === null ? "" : COLORS[n];
			el.style.color = n === null ? "" : textColor(COLORS[n]);
		};
		show($("motd-fg"), fg);
		show($("motd-bg"), bg);
		sw.querySelectorAll(".sw").forEach((d) => {
			d.classList.toggle("sel-fg", +d.dataset.n === fg);
			d.classList.toggle("sel-bg", +d.dataset.n === bg);
		});
	}

	function pick(ev, asBg) {
		const d = ev.target.closest(".sw");
		if (!d) return;
		ev.preventDefault();
		const n = +d.dataset.n;
		if (asBg) bg = (bg === n ? null : n);
		else fg = n;
		showPick();
	}
	sw.addEventListener("click", (ev) => pick(ev, ev.shiftKey));
	sw.addEventListener("contextmenu", (ev) => { ev.stopPropagation(); pick(ev, true); });

	function openPalette() { pal.hidden = false; showPick(); }
	$("motd-color-btn").addEventListener("click", () => { pal.hidden ? openPalette() : (pal.hidden = true); });
	$("motd-color-cancel").addEventListener("click", () => { pal.hidden = true; ta.focus(); });
	$("motd-color-insert").addEventListener("click", () => {
		if (fg === null && bg === null) { pal.hidden = true; insert(C); return; } // a lone ␃ ends the color
		const f = fg === null ? 99 : fg; // 99 = the client's default color
		const code = C + String(f).padStart(2, "0") + (bg !== null ? "," + String(bg).padStart(2, "0") : "");
		pal.hidden = true;
		wrap(code, C);
	});

	/* ---------- Tools ---------- */

	const STRIP_RE = new RegExp(C + "(\\d{1,2}(,\\d{1,2})?)?|" + H + "([0-9a-fA-F]{6}(,[0-9a-fA-F]{6})?)?|[" + [B, O, M, R, I, S, U].join("") + "]", "g");

	$("motd-strip").addEventListener("click", () => {
		let s = ta.selectionStart, e = ta.selectionEnd;
		if (s === e) { s = 0; e = ta.value.length; ta.setSelectionRange(s, e); }
		insert(ta.value.slice(s, e).replace(STRIP_RE, ""));
	});

	$("motd-import").addEventListener("click", () => $("motd-file").click());
	$("motd-file").addEventListener("change", (ev) => {
		const file = ev.target.files[0];
		if (!file) return;
		file.arrayBuffer().then((buf) => {
			let text;
			try { text = new TextDecoder("utf-8", { fatal: true }).decode(buf); }
			catch (e) { text = new TextDecoder("windows-1252").decode(buf); }
			text = toPics(text.replace(/\r\n?/g, "\n").replace(/\n+$/, ""));
			ta.focus();
			ta.setSelectionRange(0, ta.value.length);
			insert(text);
			ev.target.value = "";
		});
	});

	$("motd-export").addEventListener("click", () => {
		const blob = new Blob([toRaw(ta.value) + "\n"], { type: "text/plain;charset=utf-8" });
		const a = document.createElement("a");
		a.href = URL.createObjectURL(blob);
		a.download = typeof MOTD_FILENAME === "string" ? MOTD_FILENAME : "ircd.motd";
		document.body.appendChild(a);
		a.click();
		setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 0);
	});

	$("motd-theme").addEventListener("click", () => { theme = theme === "dark" ? "light" : "dark"; store.set("theme", theme); applyView(); });
	$("motd-prefix").addEventListener("click", () => { prefix = !prefix; store.set("prefix", prefix ? "1" : "0"); applyView(); });

	document.querySelectorAll(".motd-load").forEach((btn) => {
		btn.addEventListener("click", () => {
			const v = (typeof MOTD_HISTORY !== "undefined") ? MOTD_HISTORY[+btn.dataset.idx] : null;
			if (typeof v !== "string") return;
			ta.focus();
			ta.setSelectionRange(0, ta.value.length);
			insert(v);
			ta.setSelectionRange(0, 0);
			ta.scrollTop = 0;
			window.scrollTo({ top: ta.getBoundingClientRect().top + window.scrollY - 120, behavior: "smooth" });
		});
	});

	const all = $("motd-rehash-all");
	if (all) all.addEventListener("click", () => document.querySelectorAll(".motd-rehash").forEach((c) => { c.checked = true; }));

	const copy = $("motd-copy-conf");
	if (copy) copy.addEventListener("click", () => {
		const txt = $("motd-conf").textContent;
		const done = () => { copy.textContent = "Copied ✓"; setTimeout(() => { copy.textContent = "Copy"; }, 1500); };
		if (navigator.clipboard) navigator.clipboard.writeText(txt).then(done, () => {});
	});

	$("motd-form").addEventListener("submit", () => { submitting = true; });
	window.addEventListener("beforeunload", (ev) => {
		if (dirty && !submitting) { ev.preventDefault(); ev.returnValue = ""; }
	});

	applyView();
})();
