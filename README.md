# unrealircd-contrib-madrix

Contributions for UnrealIRCd and Anope: modules, Web Panel plugins, Web Panel page replacements, mIRC/AdiIRC scripts, tools and translations.

## Contents

### UnrealIRCd 6 modules

| Path | Description |
|------|-------------|
| [`unrealircd6-modules/shorthost`](unrealircd6-modules/shorthost) | An UnrealIRCd cloaking module with numeric vhosts inspired by the nostalgia of Voila and Wanadoo chat networks. |
| [`unrealircd6-modules/rpc_userdata`](unrealircd6-modules/rpc_userdata) | `third/userdata`: attach custom JSON data to a connected user through JSON-RPC. It shows up in WHOIS and in `user.get` / `user.list`. Includes PHP and JavaScript examples, and an optional core patch to use `ctcp_version` in crules. Requires UnrealIRCd 6.1.8+. |

### Web Panel plugins

| Path | Description |
|------|-------------|
| [`unrealircd-webpanel-plugins/anope_rpc`](unrealircd-webpanel-plugins/anope_rpc) | Adds an Anope section (dashboard, users, channels, accounts, servers, tools) via Anope's JSON-RPC interface. Requires Anope 2.1.14+. |
| [`unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer`](unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer) | Statistics on ASNs, countries, IP versions and clone detection. Requires the GeoIP module in UnrealIRCd. |
| [`unrealircd-webpanel-plugins/motd_editor`](unrealircd-webpanel-plugins/motd_editor) | Edit MOTD, Short MOTD, Rules, Oper MOTD and Bot MOTD with IRC colors, live preview, import/export and version history, then push them to servers. |
| [`unrealircd-webpanel-plugins/network_stats`](unrealircd-webpanel-plugins/network_stats) | Statistics page with charts of users, channels, IRC operators, connections and a country map. Requires the SQLDB plugin. |
| [`unrealircd-webpanel-plugins/spamfilter_tester`](unrealircd-webpanel-plugins/spamfilter_tester) | Test text or a new pattern against spamfilters without changing anything on the server. |
| [`unrealircd-webpanel-plugins/rpc_query`](unrealircd-webpanel-plugins/rpc_query) | Search live IRC data with filters (`security_group = known-users`, `channel.num_users > 10`, ...) and call any JSON-RPC method of the server. Added to the *Tools* menu. |
| [`unrealircd-webpanel-plugins/user_eject`](unrealircd-webpanel-plugins/user_eject) | *Tools → Eject User*: disconnect a user with a normal QUIT (`user.quit`) or a KILL (`user.kill`), with Tab nick completion. |
| [`unrealircd-webpanel-plugins/unrealdocs`](unrealircd-webpanel-plugins/unrealdocs) | Browse and search the official UnrealIRCd documentation from the panel. |
| [`unrealircd-webpanel-plugins/user_history`](unrealircd-webpanel-plugins/user_history) | History profile for a nick, IP, account or ban ID (connections, bans, sanctions, nick changes). Requires UnrealIRCd 6.1.1+. |
| [`unrealircd-webpanel-plugins/theme_selector`](unrealircd-webpanel-plugins/theme_selector) | Adds a *Panel Theme* card to *Settings → General Settings* to change the panel's look for every user. Ships with the **Neon Midnight** and **UnrealIRCd.org** themes; you can add your own. |
| [`unrealircd-webpanel-plugins/neon_login`](unrealircd-webpanel-plugins/neon_login) | Applies the Neon Midnight theme to the login page. |
| [`unrealircd-webpanel-plugins/madrix_plugins`](unrealircd-webpanel-plugins/madrix_plugins) | *Settings → Madrix Plugins*: install, update and delete the plugins of this repository from the panel, with checksum and PHP syntax checks. |
| [`unrealircd-webpanel-plugins/mods_patcher`](unrealircd-webpanel-plugins/mods_patcher) | *Settings → Mods Patcher*: install and update the page replacements below from the panel, with dated backups and one-click restore. |

### Web Panel page replacements

Modified versions of original Web Panel files: back up the original, then replace it (or let the **Mods Patcher** plugin do it). Updating the panel may overwrite them.

| Path | Description |
|------|-------------|
| [`unrealircd-webpanel-mods/inc/common-php`](unrealircd-webpanel-mods/inc/common-php) | `inc/common.php`: turns **Users** into a sidebar section with a **User Lookup** link to `users/details.php`. |
| [`unrealircd-webpanel-mods/server-bans/spamfilter-php`](unrealircd-webpanel-mods/server-bans/spamfilter-php) | `server-bans/spamfilter.php`: clicking a spamfilter opens a detail popup (Spamfilter and JSON tabs), like in the log viewer. |
| [`unrealircd-webpanel-mods/users/details-php`](unrealircd-webpanel-mods/users/details-php) | `users/details.php`: adds a collapsible **JSON Log** card with a Copy button to the user details page. |

### Anope

| Path | Type | Description |
|------|------|-------------|
| [`anope-2.1-modules/anope-sql-authplus`](anope-2.1-modules/anope-sql-authplus) | Anope 2.1 module | `sql_authplus`, an unofficial and experimental replacement for `sql_authentication`: checks accounts with an SQL query or an HTTP webhook (`NickServ IDENTIFY` and SASL PLAIN), with single-use login keys. Comes with the `sasl-userinfo` UnrealIRCd module and PHP examples. Tested on Anope 2.1.29 with UnrealIRCd 6.2.8. |
| [`anope-2.1-modules/ns_sadrop`](anope-2.1-modules/ns_sadrop/2.1.28) | Anope 2.1 module | `NickServ SADROP <nick> [ALL]`: lets a Services Operator drop a nickname, or its whole group, without a confirmation code. Includes a PHP example using JSON-RPC. Tested on Anope 2.1.28. |
| [`anoperpc/jsonrpc.php`](anoperpc/jsonrpc.php) | PHP client | `AnopeRPC`, a small JSON-RPC 2.0 client for Anope. |
| [`anope-translations/2.1.28/anope.fr_FR.po`](anope-translations/2.1.28/anope.fr_FR.po) | Translation | French translation for Anope 2.1.28 (non-inclusive wording, unlike the official translation). |

### mIRC / AdiIRC

| Path | Description |
|------|-------------|
| [`mirc-adiirc-remotes/unrealrpc`](mirc-adiirc-remotes/unrealrpc) | `unrealrpc.mrc`: control an UnrealIRCd 6 server through JSON-RPC from mIRC or AdiIRC (users, channels, kill, kick, topics, server bans, rehash, any API method). Commands run locally (`/rpc`) or from IRC (`!rpc`) for trusted users. Tested on AdiIRC. |

Installation and usage instructions are in each folder's own README (for `ns_sadrop` and `neon_login`, in the header of the source file).
