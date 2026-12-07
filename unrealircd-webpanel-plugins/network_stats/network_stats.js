/* Network Stats - charts, map and bars, drawn in SVG/HTML without any library. */
(function () {
	"use strict";
	var D = window.NS_DATA;
	if (!D) return;

	var NS = "http://www.w3.org/2000/svg";
	function el(tag, attrs, parent) {
		var e = document.createElementNS(NS, tag);
		for (var k in attrs) e.setAttribute(k, attrs[k]);
		if (parent) parent.appendChild(e);
		return e;
	}
	function pad(n) { return n < 10 ? "0" + n : "" + n; }
	function fmtTime(ts, withDate) {
		var d = new Date(ts * 1000);
		var t = pad(d.getHours()) + ":" + pad(d.getMinutes());
		return withDate ? pad(d.getDate()) + "/" + pad(d.getMonth() + 1) + " " + t : t;
	}
	function fmtDay(ts) {
		var d = new Date(ts * 1000);
		return pad(d.getDate()) + "/" + pad(d.getMonth() + 1);
	}
	function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]; }); }

	/* ---------------- Line chart ---------------- */

	function niceMax(v) {
		if (v <= 5) return 5;
		var p = Math.pow(10, Math.floor(Math.log10(v)));
		var steps = [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10];
		for (var i = 0; i < steps.length; i++) if (v <= steps[i] * p) return steps[i] * p;
		return 10 * p;
	}

	/* series: [{name, color, idx, area}], rows: [[ts, users, opers, channels, umax]] */
	function lineChart(box, rows, series, period) {
		box.innerHTML = "";
		if (!rows.length) {
			box.innerHTML = '<p class="text-muted p-3 mb-0">No data yet: the first snapshots appear within 5 minutes.</p>';
			return;
		}
		var W = Math.max(box.clientWidth, 320), H = 260, L = 44, R = 12, T = 12, B = 28;
		var svg = el("svg", { viewBox: "0 0 " + W + " " + H, width: "100%", height: H, class: "ns-chart" }, box);
		var t0 = rows[0][0], t1 = rows[rows.length - 1][0];
		if (t1 === t0) t1 = t0 + 300;
		var vmax = 0;
		rows.forEach(function (r) { series.forEach(function (s) { vmax = Math.max(vmax, r[s.idx]); }); });
		vmax = niceMax(vmax * 1.05);
		var x = function (t) { return L + (t - t0) / (t1 - t0) * (W - L - R); };
		var y = function (v) { return T + (1 - v / vmax) * (H - T - B); };

		/* grid and axes */
		for (var i = 0; i <= 4; i++) {
			var v = vmax * i / 4, yy = y(v);
			el("line", { x1: L, x2: W - R, y1: yy, y2: yy, class: "ns-grid" }, svg);
			el("text", { x: L - 6, y: yy + 4, "text-anchor": "end", class: "ns-axis" }, svg).textContent = Math.round(v);
		}
		var ticks = 6, long = period !== "d1";
		for (i = 0; i <= ticks; i++) {
			var tt = t0 + (t1 - t0) * i / ticks;
			el("text", { x: x(tt), y: H - 8, "text-anchor": i === 0 ? "start" : i === ticks ? "end" : "middle", class: "ns-axis" }, svg)
				.textContent = long ? fmtDay(tt) + (period === "d7" ? " " + fmtTime(tt).slice(0, 2) + "h" : "") : fmtTime(tt);
		}

		/* lines (gaps when snapshots are missing) */
		var step = rows.length > 1 ? Math.min.apply(null, rows.slice(1).map(function (r, i) { return r[0] - rows[i][0]; })) : 300;
		/* Split the rows where snapshots are missing */
		var segs = [], cur = [];
		rows.forEach(function (r, i) {
			if (i > 0 && r[0] - rows[i - 1][0] > step * 2.5) { segs.push(cur); cur = []; }
			cur.push(r);
		});
		segs.push(cur);
		series.forEach(function (s) {
			var line = "", area = "";
			segs.forEach(function (seg) {
				var d = "";
				seg.forEach(function (r, i) { d += (i ? "L" : "M") + x(r[0]).toFixed(1) + "," + y(r[s.idx]).toFixed(1); });
				line += d;
				if (s.area)
					area += d + "L" + x(seg[seg.length - 1][0]).toFixed(1) + "," + y(0) + "L" + x(seg[0][0]).toFixed(1) + "," + y(0) + "Z";
			});
			if (s.area)
				el("path", { d: area, fill: s.color, opacity: 0.12, stroke: "none" }, svg);
			el("path", { d: line, fill: "none", stroke: s.color, "stroke-width": s.width || 2, "stroke-dasharray": s.dash || "", "stroke-linejoin": "round" }, svg);
		});

		/* peak marker */
		var pk = rows.reduce(function (a, r) { return r[4] > a[4] ? r : a; }, rows[0]);
		el("circle", { cx: x(pk[0]), cy: y(pk[4]), r: 4, fill: "#dc3545" }, svg);
		var lbl = el("text", { x: x(pk[0]), y: Math.max(y(pk[4]) - 8, 12), "text-anchor": x(pk[0]) > W - 90 ? "end" : x(pk[0]) < L + 60 ? "start" : "middle", class: "ns-peak" }, svg);
		lbl.textContent = "peak " + pk[4] + " · " + fmtTime(pk[0], period !== "d1");

		/* hover */
		var cursor = el("line", { y1: T, y2: H - B, class: "ns-cursor", visibility: "hidden" }, svg);
		var tip = document.createElement("div");
		tip.className = "ns-tip";
		tip.hidden = true;
		box.appendChild(tip);
		svg.addEventListener("mousemove", function (ev) {
			var rect = svg.getBoundingClientRect();
			var px = (ev.clientX - rect.left) * W / rect.width;
			var t = t0 + (px - L) / (W - L - R) * (t1 - t0);
			var best = rows[0];
			rows.forEach(function (r) { if (Math.abs(r[0] - t) < Math.abs(best[0] - t)) best = r; });
			cursor.setAttribute("x1", x(best[0])); cursor.setAttribute("x2", x(best[0]));
			cursor.setAttribute("visibility", "visible");
			var html = "<b>" + fmtTime(best[0], period !== "d1") + "</b>";
			series.forEach(function (s) { html += '<br><span style="color:' + s.color + '">■</span> ' + esc(s.name) + ": " + best[s.idx]; });
			if (period !== "d1") html += "<br>max users: " + best[4];
			tip.innerHTML = html;
			tip.hidden = false;
			var left = (ev.clientX - rect.left) + 14;
			if (left > rect.width - 150) left -= 170;
			tip.style.left = left + "px";
			tip.style.top = "10px";
		});
		svg.addEventListener("mouseleave", function () { cursor.setAttribute("visibility", "hidden"); tip.hidden = true; });
	}

	var SERIES = [
		{ name: "Users", color: "#0d6efd", idx: 1, area: true, width: 2.2 },
		{ name: "Channels", color: "#20a35a", idx: 3, width: 1.6 },
		{ name: "Opers", color: "#e6a100", idx: 2, width: 1.6 }
	];
	var period = "d1";
	function drawActivity() {
		var box = document.getElementById("ns-chart");
		if (box && box.offsetParent !== null) lineChart(box, D.series[period] || [], SERIES, period);
	}
	document.querySelectorAll("[data-ns-period]").forEach(function (b) {
		b.addEventListener("click", function () {
			period = b.getAttribute("data-ns-period");
			document.querySelectorAll("[data-ns-period]").forEach(function (o) { o.classList.toggle("active", o === b); });
			drawActivity();
		});
	});

	/* ---------------- Bars ---------------- */

	function bars(box, items, opts) {
		opts = opts || {};
		box.innerHTML = "";
		if (!items.length) { box.innerHTML = '<p class="text-muted mb-0 small">Nothing to show.</p>'; return; }
		var total = opts.total || items.reduce(function (a, i) { return a + i[1]; }, 0);
		var max = Math.max.apply(null, items.map(function (i) { return i[1]; }));
		items.forEach(function (it) {
			var row = document.createElement("div");
			row.className = "ns-bar";
			var pct = total ? Math.round(it[1] * 1000 / total) / 10 : 0;
			row.innerHTML = '<div class="ns-bar-label" title="' + esc(it[0]) + '">' + (it[2] || esc(it[0])) + '</div>' +
				'<div class="ns-bar-track"><div class="ns-bar-fill" style="width:' + (max ? it[1] * 100 / max : 0) + '%;background:' + (opts.color || "#0d6efd") + '"></div></div>' +
				'<div class="ns-bar-val">' + it[1] + ' <span class="text-muted">' + pct + '%</span></div>';
			box.appendChild(row);
		});
	}
	function sorted(obj, limit) {
		var a = Object.keys(obj || {}).map(function (k) { return [k, obj[k]]; });
		a.sort(function (x, y) { return y[1] - x[1]; });
		return limit ? a.slice(0, limit) : a;
	}
	document.querySelectorAll("[data-ns-bars]").forEach(function (box) {
		var key = box.getAttribute("data-ns-bars");
		var items = sorted(D.bars[key], +(box.getAttribute("data-limit") || 0));
		bars(box, items, { color: box.getAttribute("data-color"), total: key === "groups" || key === "flags" ? D.kpi.users : 0 });
	});

	/* ---------------- Map ---------------- */

	var W = window.NS_WORLD;
	var mapSource = "live";
	var names = null;
	try { names = new Intl.DisplayNames(["en"], { type: "region" }); } catch (e) {}
	function countryName(cc) {
		if (W && W.paths[cc] && W.paths[cc].name) return W.paths[cc].name;
		try { if (names) return names.of(cc) || cc; } catch (e) {}
		return cc;
	}
	function flag(cc) {
		if (!/^[A-Z]{2}$/.test(cc)) return "";
		return String.fromCodePoint(0x1F1E6 + cc.charCodeAt(0) - 65, 0x1F1E6 + cc.charCodeAt(1) - 65) + " ";
	}
	function drawMap() {
		var box = document.getElementById("ns-map");
		var list = document.getElementById("ns-countries");
		if (!box || box.offsetParent === null) return;
		var data = (mapSource === "uh" ? D.countries24 : D.countries) || {};
		var max = Math.max.apply(null, [1].concat(Object.keys(data).map(function (k) { return data[k]; })));
		box.innerHTML = "";
		if (W) {
			var ins = W.insets[0];
			var svg = el("svg", { viewBox: "0 0 " + ins.width + " " + Math.round(ins.height), width: "100%", class: "ns-map-svg" }, box);
			var tip = document.createElement("div");
			tip.className = "ns-tip";
			tip.hidden = true;
			box.appendChild(tip);
			Object.keys(W.paths).forEach(function (cc) {
				var n = data[cc] || 0;
				var f = n ? Math.log(1 + n) / Math.log(1 + max) : 0;
				var color = n ? "hsl(214, 85%, " + (88 - f * 55).toFixed(0) + "%)" : "#e4e7eb";
				var p = el("path", { d: W.paths[cc].path, fill: color, class: "ns-country" }, svg);
				p.addEventListener("mousemove", function (ev) {
					var r = box.getBoundingClientRect();
					tip.innerHTML = flag(cc) + "<b>" + esc(countryName(cc)) + "</b><br>" + n + (mapSource === "uh" ? " IP(s) in 24 h" : " user(s) online");
					tip.hidden = false;
					tip.style.left = Math.min(ev.clientX - r.left + 12, r.width - 170) + "px";
					tip.style.top = (ev.clientY - r.top + 12) + "px";
				});
				p.addEventListener("mouseleave", function () { tip.hidden = true; });
			});
		} else {
			box.innerHTML = '<p class="text-muted">The map file could not be loaded; the list still works.</p>';
		}
		var items = sorted(data, 30).map(function (i) { return [i[0], i[1], flag(i[0]) + esc(countryName(i[0]))]; });
		bars(list, items, { color: "#3b7dd8" });
		var unknown = mapSource === "live" ? D.kpi.users - Object.keys(data).reduce(function (a, k) { return a + data[k]; }, 0) : 0;
		var note = document.getElementById("ns-map-note");
		if (note) note.textContent = unknown > 0 ? unknown + " user(s) without a known country (local or hidden IPs)." : "";
	}
	document.querySelectorAll("[data-ns-map]").forEach(function (b) {
		b.addEventListener("click", function () {
			mapSource = b.getAttribute("data-ns-map");
			document.querySelectorAll("[data-ns-map]").forEach(function (o) { o.classList.toggle("active", o === b); });
			drawMap();
		});
	});

	/* ---------------- Tabs and resize ---------------- */

	function redraw() { drawActivity(); drawMap(); }
	if (window.jQuery) jQuery('a[data-toggle="tab"]').on("shown.bs.tab", function (e) {
		redraw();
		try { localStorage.setItem("ns.tab", e.target.getAttribute("href")); } catch (x) {}
	});
	var rt;
	window.addEventListener("resize", function () { clearTimeout(rt); rt = setTimeout(redraw, 150); });
	try {
		var last = localStorage.getItem("ns.tab");
		if (last && window.jQuery && jQuery('a[href="' + last + '"]').length) jQuery('a[href="' + last + '"]').tab("show");
	} catch (x) {}
	redraw();

	/* Channel table sorting */
	document.querySelectorAll("table.ns-sortable th[data-sort]").forEach(function (th, idx) {
		th.style.cursor = "pointer";
		th.addEventListener("click", function () {
			var table = th.closest("table"), tbody = table.tBodies[0];
			var col = Array.prototype.indexOf.call(th.parentNode.children, th);
			var asc = th.getAttribute("data-dir") !== "asc";
			th.parentNode.querySelectorAll("th").forEach(function (o) { o.removeAttribute("data-dir"); });
			th.setAttribute("data-dir", asc ? "asc" : "desc");
			var rows = Array.prototype.slice.call(tbody.rows);
			rows.sort(function (a, b) {
				var va = a.cells[col].getAttribute("data-v"), vb = b.cells[col].getAttribute("data-v");
				var na = parseFloat(va), nb = parseFloat(vb);
				var c = (!isNaN(na) && !isNaN(nb)) ? na - nb : String(va).localeCompare(String(vb));
				return asc ? c : -c;
			});
			rows.forEach(function (r) { tbody.appendChild(r); });
		});
	});
})();
