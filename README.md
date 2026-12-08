# unrealircd-contrib-madrix

Contributions for UnrealIRCd and Anope: modules, Web Panel plugins, tools and translations.

## Contents

| Path | Type | Description |
|------|------|-------------|
| [`unrealircd6-modules/shorthost`](unrealircd6-modules/shorthost) | UnrealIRCd 6 module | An UnrealIRCd cloaking module with numeric vhosts inspired by the nostalgia of Voila and Wanadoo chat networks |
| [`unrealircd-webpanel-plugins/anope_rpc`](unrealircd-webpanel-plugins/anope_rpc) | Web Panel plugin | Adds an Anope section (dashboard, users, channels, accounts, servers, tools) via Anope's JSON-RPC interface. Requires Anope 2.1.14+. |
| [`unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer`](unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer) | Web Panel plugin | Statistics on ASNs, countries, IP versions and clone detection. Requires the GeoIP module in UnrealIRCd. |
| [`unrealircd-webpanel-plugins/motd_editor`](unrealircd-webpanel-plugins/motd_editor) | Web Panel plugin | Edit MOTD, Short MOTD, Rules, Oper MOTD and Bot MOTD with IRC colors, live preview, import/export and version history, then push them to servers. |
| [`unrealircd-webpanel-plugins/network_stats`](unrealircd-webpanel-plugins/network_stats) | Web Panel plugin | Statistics page with charts of users, channels, IRC operators, connections and a country map. Requires the SQLDB plugin. |
| [`unrealircd-webpanel-plugins/spamfilter_tester`](unrealircd-webpanel-plugins/spamfilter_tester) | Web Panel plugin | Test text or a new pattern against spamfilters without changing anything on the server. |
| [`unrealircd-webpanel-plugins/unrealdocs`](unrealircd-webpanel-plugins/unrealdocs) | Web Panel plugin | Browse and search the official UnrealIRCd documentation from the panel. |
| [`unrealircd-webpanel-plugins/user_history`](unrealircd-webpanel-plugins/user_history) | Web Panel plugin | History profile for a nick, IP, account or ban ID (connections, bans, sanctions, nick changes). Requires UnrealIRCd 6.1.1+. |
| [`anope-2.1.28/docs/RPC/jsonrpc.php`](anope-2.1.28/docs/RPC/jsonrpc.php) | PHP client | `AnopeRPC`, a small JSON-RPC 2.0 client for Anope. |
| [`anope-translations/anope-2.1.28/anope.fr_FR.po`](anope-translations/anope-2.1.28/anope.fr_FR.po) | Translation | French translation for Anope 2.1.28 (non-inclusive wording, unlike the official translation). |

Installation and usage instructions are in each folder's own README.