<?php
require_once "../../inc/common.php";
require_once "../../inc/header.php";
require_once __DIR__ . "/query.php";
$rq_base = get_config("base_url");
$rq_ver = (new rpc_query())->version ?? '1';
?>
<link rel="stylesheet" href="<?php echo h($rq_base); ?>plugins/rpc_query/rpc_query.css?v=<?php echo h($rq_ver); ?>">

<div id="rq">
	<h2>RPC Query</h2>
	<p class="rq-muted">Search the live data of the IRC network, or call a JSON-RPC method of the server.</p>

	<ul class="nav nav-tabs" role="tablist">
		<li class="nav-item"><a class="nav-link active" id="rq_tab_search" href="#rq_search" data-toggle="tab" role="tab">Search</a></li>
		<li class="nav-item"><a class="nav-link" id="rq_tab_call" href="#rq_call" data-toggle="tab" role="tab">RPC call</a></li>
	</ul>

	<div class="tab-content">
	<div class="tab-pane show active" id="rq_search" role="tabpanel">
		<form id="rq_form" class="rq-line">
			<input type="text" id="rq_q" class="form-control rq-mono" aria-label="Search" placeholder="security_group = known-users" spellcheck="false" autocomplete="off" autocapitalize="off" maxlength="2000">
			<button type="submit" class="btn btn-primary">Search</button>
		</form>

		<div class="rq-line rq-builder">
			<select id="rq_source" class="form-control" aria-label="Kind of object">
<?php
			foreach (array_keys(rq_sources()) as $s)
				echo "\t\t\t\t<option value=\"".h($s)."\">".h($s)."</option>\n";
?>
			</select>
			<input type="text" id="rq_field" class="form-control rq-mono" list="rq_fields" aria-label="Field" placeholder="field" autocomplete="off" spellcheck="false">
			<datalist id="rq_fields"></datalist>
			<select id="rq_op" class="form-control" aria-label="Comparison">
				<option value="=">= is</option>
				<option value="!=">!= is not</option>
				<option value="~">~ contains</option>
				<option value="!~">!~ does not contain</option>
				<option value="&gt;">&gt; more than</option>
				<option value="&lt;">&lt; less than</option>
				<option value="has">is set</option>
				<option value="not">is not set</option>
			</select>
			<input type="text" id="rq_value" class="form-control rq-mono" list="rq_values" aria-label="Value" placeholder="value" autocomplete="off" spellcheck="false">
			<datalist id="rq_values"></datalist>
			<button type="button" class="btn btn-secondary" id="rq_add">Add to search</button>
		</div>

		<details class="rq-help">
			<summary>Examples and syntax</summary>
			<div id="rq_examples">
<?php
			foreach ([
				'security_group = known-users',
				'security_group.num_connected_users > 0',
				'user.security_group = known-users',
				'user.country in (DZ, MA, TN) and not user.account',
				'user.channels = #help and user.reputation < 30',
				'user.ip = 192.0.2.*',
				'user.connected_since > -10m',
				'channel.num_users >= 10',
				'server_ban.reason ~ spam',
				'spamfilter.hits > 0',
				'security_group.rule ~ reputation',
				'whowas.name = Guest*',
				'log.level = error',
				'stats',
			] as $x)
				echo "\t\t\t\t<a href=\"#\" class=\"rq-example\">".h($x)."</a>\n";
?>
			</div>
			<table class="rq-syntax">
				<tr><td><code>=</code> <code>!=</code></td><td>Is, is not. Case does not matter. <code>*</code> and <code>?</code> are wildcards.</td></tr>
				<tr><td><code>~</code> <code>!~</code></td><td>Contains, does not contain.</td></tr>
				<tr><td><code>&lt;</code> <code>&lt;=</code> <code>&gt;</code> <code>&gt;=</code></td><td>Numbers and dates: <code>30</code>, <code>2026-12-31</code> (UTC), <code>-2h</code> (two hours ago).</td></tr>
				<tr><td><code>in (a, b)</code></td><td>Is one of these.</td></tr>
				<tr><td><code>and</code> <code>or</code> <code>not</code> <code>( )</code></td><td>Combine conditions.</td></tr>
				<tr><td>Field alone</td><td><code>user.account</code>: the field is set. <code>not user.account</code>: it is not.</td></tr>
				<tr><td>Quotes</td><td>Only needed if the value has the word <code>and</code> or <code>or</code> in it.</td></tr>
			</table>
		</details>

		<div id="rq_status" class="rq-status" role="status"></div>
		<div id="rq_tools" class="rq-line" hidden>
			<button type="button" class="btn btn-sm btn-secondary" id="rq_copy">Copy names</button>
			<button type="button" class="btn btn-sm btn-secondary" id="rq_csv">Download CSV</button>
			<button type="button" class="btn btn-sm btn-secondary" id="rq_json">Download JSON</button>
		</div>
		<div class="rq-scroll"><table id="rq_table" class="table table-sm table-hover" hidden><thead></thead><tbody></tbody></table></div>
	</div>

	<div class="tab-pane" id="rq_call" role="tabpanel">
		<div class="rq-line">
			<select id="rq_method" class="form-control rq-mono" aria-label="Method"><option value="">Loading...</option></select>
		</div>
		<div id="rq_method_note" class="rq-muted"></div>
		<form id="rq_call_form">
			<div id="rq_custom" hidden>
				<div class="rq-param">
					<label for="rq_custom_recent" class="rq-mono">recent</label>
					<select id="rq_custom_recent" class="form-control rq-mono"><option value="">-</option></select>
				</div>
				<div class="rq-param">
					<label for="rq_custom_method" class="rq-mono">method *</label>
					<input type="text" id="rq_custom_method" class="form-control rq-mono" list="rq_method_list" placeholder="user.get" autocomplete="off" spellcheck="false">
					<small>Any method of the server, even one this plugin does not know.</small>
				</div>
				<datalist id="rq_method_list"></datalist>
				<div class="rq-param">
					<label for="rq_custom_params" class="rq-mono">params</label>
					<textarea id="rq_custom_params" class="form-control rq-mono" rows="6" spellcheck="false" placeholder='{"nick": "Bob", "object_detail_level": 4}'></textarea>
					<small>A JSON object, or empty. You can also paste a whole request: {"method": "user.get", "params": {...}}</small>
				</div>
			</div>
			<div id="rq_params"></div>
			<details id="rq_extra_box">
				<summary>More parameters, as JSON</summary>
				<textarea id="rq_extra" class="form-control rq-mono" rows="4" spellcheck="false" placeholder='{"name": "value"}'></textarea>
			</details>
			<button type="submit" class="btn btn-primary" id="rq_run" disabled>Call</button>
			<button type="button" class="btn btn-secondary" id="rq_result_copy" hidden>Copy result</button>
		</form>
		<div id="rq_call_status" class="rq-status" role="status"></div>
		<div id="rq_result" class="rq-json"></div>
	</div>
	</div>
</div>

<div class="modal" id="rq_view" tabindex="-1" role="dialog" aria-labelledby="rq_view_title" aria-hidden="true">
	<div class="modal-dialog modal-xl" role="document"><div class="modal-content">
		<div class="modal-header">
			<h5 class="modal-title" id="rq_view_title"></h5>
			<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
		</div>
		<div class="modal-body">
			<ul class="nav nav-tabs" role="tablist">
				<li class="nav-item"><a class="nav-link active" href="#rq_view_info" data-toggle="tab" role="tab">Details</a></li>
				<li class="nav-item"><a class="nav-link" href="#rq_view_json" data-toggle="tab" role="tab">JSON</a></li>
			</ul>
			<div class="tab-content">
				<div class="tab-pane show active" id="rq_view_info"><table class="rq-details"><tbody></tbody></table></div>
				<div class="tab-pane rq-json" id="rq_view_json"></div>
			</div>
		</div>
		<div class="modal-footer">
			<a class="btn btn-primary" id="rq_view_link" hidden>Open page</a>
			<button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
		</div>
	</div></div>
</div>

<div class="modal" id="rq_confirm" tabindex="-1" role="dialog" aria-labelledby="rq_confirm_title" aria-hidden="true">
	<div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content">
		<div class="modal-header"><h5 class="modal-title" id="rq_confirm_title">Change something on the server?</h5></div>
		<div class="modal-body">
			<p>This takes effect on the live network right away:</p>
			<pre id="rq_confirm_text" class="rq-mono"></pre>
		</div>
		<div class="modal-footer">
			<button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
			<button type="button" class="btn btn-danger" id="rq_confirm_ok">Call</button>
		</div>
	</div></div>
</div>

<script src="<?php echo h($rq_base); ?>js/json-formatter.umd.js"></script>
<script src="<?php echo h($rq_base); ?>plugins/rpc_query/rpc_query.js?v=<?php echo h($rq_ver); ?>"></script>
<?php require_once "../../inc/footer.php"; ?>
