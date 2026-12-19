/* RPC Query. Everything that comes from the server is added as text, never as HTML. */
(function () {
	'use strict';
	var $id = function (id) { return document.getElementById(id); };
	var last = null;		/* last search result */
	var sort = { col: -1, dir: 1 };
	var fields = {};		/* source => fields, for the builder */
	var methods = {};
	var last_call = null;
	var search_nr = 0;

	/* JSONFormatter makes links of strings starting with "http". These can be written by any IRC user: never do that. */
	Object.defineProperty(JSONFormatter.prototype, 'isUrl', { get: function () { return false; }, configurable: true });

	function el(tag, text, cls) {
		var e = document.createElement(tag);
		if (text !== undefined && text !== null)
			e.textContent = text;
		if (cls)
			e.className = cls;
		return e;
	}

	function show_json(box, data, depth) {
		var c = (getComputedStyle(box).color.match(/[\d.]+/g) || [0, 0, 0]).map(Number);
		var light_text = (c[0] * 299 + c[1] * 587 + c[2] * 114) / 1000 > 140;
		box.replaceChildren(new JSONFormatter(data, depth, { theme: light_text ? 'dark' : '' }).render());
	}

	function request(data) {
		return fetch(BASE_URL + 'plugins/rpc_query/ajax.php', {
			method: 'POST',
			headers: { 'X-RPC-Query': '1' },
			body: new URLSearchParams(data)
		}).then(function (r) {
			return r.text();
		}).then(function (text) {
			var j;
			try {
				j = JSON.parse(text);
			} catch (e) {
				if (text.indexOf('login') !== -1)
					throw new Error('Your session has expired. Reload the page and log in again.');
				throw new Error('The panel gave an invalid answer. Check the PHP error log of the web server.');
			}
			if (j.error)
				throw new Error(j.error);
			return j;
		});
	}

	function status(box, text, is_error) {
		box.textContent = text;
		box.classList.toggle('rq-error', !!is_error);
	}

	function copy(text, button) {
		var label = button.dataset.label || (button.dataset.label = button.textContent);
		var done = function (msg) {
			button.textContent = msg;
			setTimeout(function () { button.textContent = label; }, 1500);
		};
		if (!navigator.clipboard)
			return done('Needs HTTPS');
		navigator.clipboard.writeText(text).then(function () { done('Copied'); }, function () { done('Could not copy'); });
	}

	function download(name, type, text) {
		var a = el('a');
		a.href = URL.createObjectURL(new Blob([text], { type: type }));
		a.download = name;
		document.body.appendChild(a);
		a.click();
		a.remove();
		setTimeout(function () { URL.revokeObjectURL(a.href); }, 10000);
	}

	/* ---- Search ---- */

	function search() {
		var q = $id('rq_q').value.trim();
		if (!q)
			return $id('rq_q').focus();
		/* In the # part: it can be bookmarked, but is not sent to the web server (and its logs) */
		history.replaceState(null, '', '#q=' + encodeURIComponent(q));
		var nr = ++search_nr;
		$id('rq_table').hidden = $id('rq_tools').hidden = true;
		status($id('rq_status'), 'Searching...');
		request({ action: 'search', q: q }).then(function (r) {
			if (nr !== search_nr)
				return;
			last = r;
			sort = { col: -1, dir: 1 };
			var t = r.count + ' of ' + r.total + ' (' + r.source + ')';
			if (r.rows.length < r.count)
				t += '. Only the first ' + r.rows.length + ' are shown: make the search more specific to see the others.';
			if (r.unseen.length)
				t += '\nNo ' + r.source + ' has this field right now: ' + r.unseen.join(', ') + '. Check the name if you expected results.';
			status($id('rq_status'), t);
			draw();
		}).catch(function (e) {
			if (nr === search_nr)
				status($id('rq_status'), e.message, true);
		});
	}

	function draw() {
		var head = el('tr');
		last.columns.forEach(function (c, i) {
			var th = el('th', c + (sort.col === i ? (sort.dir > 0 ? ' ▲' : ' ▼') : ''));
			th.addEventListener('click', function () {
				sort = { col: i, dir: sort.col === i ? -sort.dir : 1 };
				last.rows.sort(function (a, b) {
					return sort.dir * a.cells[i].localeCompare(b.cells[i], undefined, { numeric: true, sensitivity: 'base' });
				});
				draw();
			});
			head.appendChild(th);
		});
		$id('rq_table').tHead.replaceChildren(head);
		var body = document.createDocumentFragment();
		last.rows.forEach(function (row) {
			var tr = el('tr');
			tr.tabIndex = 0;
			row.cells.forEach(function (c) {
				var td = el('td', c);
				td.title = c;
				tr.appendChild(td);
			});
			tr.addEventListener('click', function () { view(row.data); });
			tr.addEventListener('keydown', function (e) { if (e.key === 'Enter') view(row.data); });
			body.appendChild(tr);
		});
		$id('rq_table').tBodies[0].replaceChildren(body);
		$id('rq_table').hidden = $id('rq_tools').hidden = !last.rows.length;
	}

	function flatten(obj, path, out) {
		Object.keys(obj).forEach(function (k) {
			var v = obj[k], p = path ? path + '.' + k : k;
			if (Array.isArray(v))
				out.push([p, v.map(function (x) {
					if (x === null || typeof x !== 'object')
						return String(x);
					if (x.name === undefined)
						return JSON.stringify(x);
					return x.name + (x.level ? ' (' + x.level + ')' : '');
				}).join(', ') || '-']);
			else if (v !== null && typeof v === 'object')
				flatten(v, p, out);
			else
				out.push([p, v === true ? 'yes' : v === false ? 'no' : (v === null || v === '') ? '-' : String(v)]);
		});
		return out;
	}

	function view(data) {
		var name = data.name !== undefined ? String(data.name) : '';
		$id('rq_view_title').textContent = last.source + (name ? ': ' + name : '');
		var tbody = $id('rq_view_info').querySelector('tbody');
		tbody.replaceChildren();
		flatten(data, '', []).forEach(function (r) {
			var tr = el('tr');
			tr.appendChild(el('td', r[0]));
			tr.appendChild(el('td', r[1], 'tdwrap'));
			tbody.appendChild(tr);
		});
		var pages = { user: 'users/details.php?nick=', channel: 'channels/details.php?chan=', server: 'servers/details.php?server=' };
		var link = $id('rq_view_link');
		link.hidden = !(pages[last.source] && name);
		if (!link.hidden)
			link.href = BASE_URL + pages[last.source] + encodeURIComponent(last.source === 'server' && data.id ? data.id : name);
		$('#rq_view a[href="#rq_view_info"]').tab('show');
		$('#rq_view').modal('show');
		show_json($id('rq_view_json'), data, 99);
	}

	$id('rq_form').addEventListener('submit', function (e) { e.preventDefault(); search(); });
	document.querySelectorAll('.rq-example').forEach(function (a) {
		a.addEventListener('click', function (e) {
			e.preventDefault();
			$id('rq_q').value = a.textContent;
			search();
		});
	});
	$id('rq_copy').addEventListener('click', function () {
		copy(last.rows.map(function (r) { return r.data.name !== undefined ? r.data.name : r.cells[0]; }).join('\n'), this);
	});
	$id('rq_csv').addEventListener('click', function () {
		var cell = function (s) {
			/* Do not let a spreadsheet run a nick or realname as a formula */
			if (/^[=+\-@\t\r]/.test(s) && isNaN(s))
				s = "'" + s;
			return '"' + s.replace(/"/g, '""') + '"';
		};
		var lines = [last.columns].concat(last.rows.map(function (r) { return r.cells; }));
		download(last.source + '.csv', 'text/csv;charset=utf-8', '\ufeff' + lines.map(function (l) { return l.map(cell).join(','); }).join('\r\n'));
	});
	$id('rq_json').addEventListener('click', function () {
		download(last.source + '.json', 'application/json', JSON.stringify(last.rows.map(function (r) { return r.data; }), null, 2));
	});

	/* ---- Builder: suggestions come from the live data ---- */

	function fill(list, values) {
		list.replaceChildren.apply(list, values.map(function (v) { var o = el('option'); o.value = v; return o; }));
	}
	function load_fields() {
		var s = $id('rq_source').value;
		if (!fields[s]) {
			fields[s] = {};
			request({ action: 'fields', source: s }).then(function (r) {
				fields[s] = r.fields;
				show_fields();
			}).catch(function () { delete fields[s]; /* only suggestions: the form works without */ });
		}
		show_fields();
	}
	function show_fields() {
		var f = fields[$id('rq_source').value] || {};
		fill($id('rq_fields'), Object.keys(f));
		fill($id('rq_values'), f[$id('rq_field').value] || []);
	}
	$id('rq_source').addEventListener('change', function () { $id('rq_field').value = $id('rq_value').value = ''; load_fields(); });
	$id('rq_field').addEventListener('focus', load_fields);
	$id('rq_field').addEventListener('input', show_fields);
	$id('rq_op').addEventListener('change', function () { $id('rq_value').disabled = this.value === 'has' || this.value === 'not'; });

	function add() {
		var f = $id('rq_field').value.trim(), op = $id('rq_op').value, v = $id('rq_value').value.trim();
		if (!f)
			return $id('rq_field').focus();
		var path = $id('rq_source').value + '.' + f, c;
		if (op === 'has')
			c = path;
		else if (op === 'not')
			c = 'not ' + path;
		else {
			/* Quote when the value could be read as something else */
			if (v === '' || /^["']|[()]|&&|\|\||\s(and|or)\s/i.test(v))
				v = '"' + v.replace(/(["\\])/g, '\\$1') + '"';
			c = path + ' ' + op + ' ' + v;
		}
		var q = $id('rq_q');
		q.value = q.value.trim() ? q.value.trim() + ' and ' + c : c;
		$id('rq_value').value = '';
		q.focus();
	}
	$id('rq_add').addEventListener('click', add);
	$id('rq_value').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); add(); } });

	/* ---- RPC call ---- */

	var CUSTOM = '__custom__';
	var HISTORY = 'rq_custom_history';

	/* Recent custom commands. Only in this browser: it may be unavailable or empty. */
	function history_get() {
		try { return JSON.parse(localStorage.getItem(HISTORY)) || []; } catch (e) { return []; }
	}
	function history_add(method, params) {
		var text = JSON.stringify(params);
		var h = history_get().filter(function (x) { return !(x.method === method && JSON.stringify(x.params) === text); });
		h.unshift({ method: method, params: params });
		try { localStorage.setItem(HISTORY, JSON.stringify(h.slice(0, 20))); } catch (e) { }
		show_history();
	}
	function show_history() {
		var sel = $id('rq_custom_recent'), first = el('option', history_get().length ? 'Choose a recent command' : 'No recent command yet');
		first.value = '';
		sel.replaceChildren(first);
		history_get().forEach(function (x, i) {
			var t = x.method + ' ' + JSON.stringify(x.params);
			var o = el('option', t.length > 90 ? t.slice(0, 90) + '...' : t);
			o.value = i;
			sel.appendChild(o);
		});
	}
	$id('rq_custom_recent').addEventListener('change', function () {
		var x = history_get()[this.value];
		if (x) {
			$id('rq_custom_method').value = x.method;
			$id('rq_custom_params').value = Object.keys(x.params).length ? JSON.stringify(x.params, null, 2) : '';
		}
		this.value = '';
	});

	/* Same rule as the server (rq_method_policy), so the confirmation is asked before, not refused after */
	function method_info(name) {
		return methods[name] || {
			name: name, known: false, available: true, blocked: null, allowed: true,
			write: !/\.(list|get|info|status|[a-z]+_list)$/.test(name)
		};
	}

	function get_custom() {
		var name = $id('rq_custom_method').value.trim(), text = $id('rq_custom_params').value.trim(), params = {};
		if (text) {
			try { params = JSON.parse(text); } catch (e) { throw new Error('The parameters are not valid JSON: ' + e.message); }
			if (params === null || typeof params !== 'object' || Array.isArray(params))
				throw new Error('The parameters must be a JSON object, like {"nick": "Bob"}');
			/* A whole JSON-RPC request was pasted */
			if (typeof params.method === 'string' && (params.jsonrpc !== undefined || params.params !== undefined || !name)) {
				name = params.method;
				params = params.params === undefined || params.params === null ? {} : params.params;
				if (typeof params !== 'object' || Array.isArray(params))
					throw new Error('"params" must be a JSON object');
				$id('rq_custom_method').value = name;
				$id('rq_custom_params').value = Object.keys(params).length ? JSON.stringify(params, null, 2) : '';
			}
		}
		if (!name)
			throw new Error('Type the name of a method, like user.get');
		if (!/^[a-z0-9_]+(\.[a-z0-9_]+)+$/.test(name))
			throw new Error('"' + name + '" is not a method name. It looks like category.action, for example user.get');
		var m = method_info(name);
		if (!m.available)
			throw new Error('The server does not have ' + name + '. The module may not be loaded, or UnrealIRCd is too old.');
		if (m.blocked)
			throw new Error(name + ' cannot be used here. ' + m.blocked);
		if (!m.allowed)
			throw new Error('Your panel account does not have the permission for ' + name + '.');
		return [m, params];
	}

	var methods_loaded = false;
	function load_methods() {
		if (methods_loaded)
			return;
		methods_loaded = true;
		request({ action: 'methods' }).then(function (r) {
			var sel = $id('rq_method'), groups = {};
			var first = el('option', 'Choose a method');
			first.value = '';
			var custom = el('option', 'Custom command (any method, JSON parameters)');
			custom.value = CUSTOM;
			sel.replaceChildren(first, custom);
			fill($id('rq_method_list'), r.methods.map(function (m) { return m.name; }));
			r.methods.forEach(function (m) {
				methods[m.name] = m;
				var g = m.name.split('.')[0];
				if (!groups[g]) {
					groups[g] = el('optgroup');
					groups[g].label = g;
					sel.appendChild(groups[g]);
				}
				var note = !m.available ? ' (not on this server)' : m.blocked ? ' (not usable here)' : !m.allowed ? ' (no permission)' : m.write ? ' (makes changes)' : '';
				var o = el('option', m.name + note);
				o.value = m.name;
				groups[g].appendChild(o);
			});
			status($id('rq_call_status'), r.warning || '', !!r.warning);
		}).catch(function (e) {
			methods_loaded = false;
			status($id('rq_call_status'), e.message, true);
		});
	}

	function pick_method() {
		var is_custom = $id('rq_method').value === CUSTOM;
		var m = is_custom ? null : methods[$id('rq_method').value], box = $id('rq_params');
		$id('rq_custom').hidden = !is_custom;
		$id('rq_extra_box').hidden = is_custom;
		box.replaceChildren();
		$id('rq_extra').value = '';
		status($id('rq_call_status'), '');
		$id('rq_result').replaceChildren();
		$id('rq_result_copy').hidden = true;
		$id('rq_run').disabled = is_custom ? false : (!m || !m.available || !!m.blocked || !m.allowed);
		if (is_custom) {
			show_history();
			$id('rq_method_note').textContent = 'Commands that change something still ask for a confirmation, and need the permission in the panel.';
			$id('rq_custom_method').focus();
			return;
		}
		$id('rq_extra_box').open = !!m && !m.known;
		var note = '';
		if (m) {
			if (!m.available) note = 'The server does not have this method. The module may not be loaded, or UnrealIRCd is too old.';
			else if (m.blocked) note = m.blocked;
			else if (!m.allowed) note = 'Your panel account does not have the permission for this.';
			else if (!m.known) note = 'This plugin does not know the parameters of this method yet. Write them as JSON, see the UnrealIRCd documentation.';
			else if (!m.params.length) note = 'No parameters.';
			m.params.forEach(function (p) {
				var row = el('div', null, 'rq-param'), id = 'rq_p_' + p.name;
				var label = el('label', p.name + (p.required ? ' *' : ''), 'rq-mono'), input;
				label.htmlFor = id;
				if (p.type === 'bool') {
					input = el('select');
					[['', p.required ? '' : 'default'], ['true', 'yes'], ['false', 'no']].forEach(function (x) {
						var o = el('option', x[1]);
						o.value = x[0];
						input.appendChild(o);
					});
				} else if (p.type === 'list') {
					input = el('textarea');
					input.rows = 2;
				} else {
					input = el('input');
					input.type = p.type === 'int' ? 'number' : 'text';
					input.autocomplete = 'off';
				}
				input.id = id;
				input.className = 'form-control';
				input.required = p.required && p.type !== 'string?';
				row.appendChild(label);
				row.appendChild(input);
				if (p.hint)
					row.appendChild(el('small', p.hint));
				box.appendChild(row);
			});
		}
		$id('rq_method_note').textContent = note;
	}

	function get_params(m) {
		var out = {};
		m.params.forEach(function (p) {
			var v = $id('rq_p_' + p.name).value;
			if (p.type === 'list')
				v = v.split('\n').map(function (x) { return x.trim(); }).filter(Boolean);
			if (p.type !== 'string?' && !v.length)
				return;
			out[p.name] = p.type === 'int' ? parseInt(v, 10) : p.type === 'bool' ? v === 'true' : v;
		});
		var extra = $id('rq_extra').value.trim();
		if (extra) {
			var j;
			try { j = JSON.parse(extra); } catch (e) { throw new Error('The extra parameters are not valid JSON: ' + e.message); }
			if (j === null || typeof j !== 'object' || Array.isArray(j))
				throw new Error('The extra parameters must be a JSON object, like {"name": "value"}');
			Object.assign(out, j);
		}
		return out;
	}

	function call(method, params, confirmed) {
		status($id('rq_call_status'), 'Calling ' + method + '...');
		$id('rq_result').replaceChildren();
		$id('rq_result_copy').hidden = true;
		$id('rq_run').disabled = true;
		request({ action: 'call', method: method, params: JSON.stringify(params), confirm: confirmed ? '1' : '' }).then(function (r) {
			last_call = r.result;
			if ($id('rq_method').value === CUSTOM)
				history_add(method, params);
			var n = r.result && Array.isArray(r.result.list) ? ', ' + r.result.list.length + ' items' : '';
			status($id('rq_call_status'), method + ': OK (' + r.msec + ' ms' + n + ')');
			$id('rq_result_copy').hidden = false;
			if (r.result !== null && typeof r.result === 'object')
				show_json($id('rq_result'), r.result, n ? 2 : 4);
			else
				$id('rq_result').textContent = JSON.stringify(r.result);
		}).catch(function (e) {
			status($id('rq_call_status'), e.message, true);
		}).then(function () { $id('rq_run').disabled = false; $id('rq_method').disabled = false; });
		$id('rq_method').disabled = true;
	}

	var pending = null;
	$id('rq_call_form').addEventListener('submit', function (e) {
		e.preventDefault();
		var m = methods[$id('rq_method').value], params;
		var is_custom = $id('rq_method').value === CUSTOM;
		if ((!m && !is_custom) || $id('rq_run').disabled)
			return;
		try {
			if (is_custom) {
				var c = get_custom();
				m = c[0];
				params = c[1];
			} else
				params = get_params(m);
		} catch (err) {
			return status($id('rq_call_status'), err.message, true);
		}
		if (!m.write)
			return call(m.name, params, false);
		status($id('rq_call_status'), '');
		$id('rq_result').replaceChildren();
		$id('rq_result_copy').hidden = true;
		pending = [m.name, params];
		$id('rq_confirm_text').textContent = m.name + '\n' + JSON.stringify(params, null, 2);
		$('#rq_confirm').modal('show');
	});
	$id('rq_confirm_ok').addEventListener('click', function () {
		$('#rq_confirm').modal('hide');
		if (pending)
			call(pending[0], pending[1], true);
		pending = null;
	});
	$id('rq_method').addEventListener('change', pick_method);
	$id('rq_custom_params').addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
			e.preventDefault();
			$id('rq_call_form').requestSubmit();
		}
	});
	$('#rq_tab_call').on('shown.bs.tab', load_methods);
	$id('rq_result_copy').addEventListener('click', function () { copy(JSON.stringify(last_call, null, 2), this); });

	/* ---- Start ---- */

	function from_hash() {
		var m = location.hash.match(/^#q=(.*)$/);
		if (!m)
			return;
		try { $id('rq_q').value = decodeURIComponent(m[1]); } catch (e) { return; }
		search();
	}
	window.addEventListener('hashchange', from_hash);
	$id('rq_q').focus();
	from_hash();
})();
