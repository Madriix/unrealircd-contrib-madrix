# unrealircd-contrib-madrix

Contributions for the [UnrealIRCd](https://www.unrealircd.org/) ecosystem: plugins for the [UnrealIRCd Web Panel](https://github.com/unrealircd/unrealircd-webpanel), tools for [Anope](https://www.anope.org/) IRC services, and translations.

## Contents

| Directory | Description |
|---|---|
| [`unrealircd-webpanel-plugins/anope_rpc`](unrealircd-webpanel-plugins/anope_rpc) | Web Panel plugin that adds a full **Anope** section (dashboard, users, channels, accounts, servers, tools) over Anope's JSON-RPC interface |
| [`unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer`](unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer) | Web Panel plugin showing statistics on ASNs, countries, IP versions and clones |
| [`anope-2.1.28/docs/RPC/jsonrpc.php`](anope-2.1.8/docs/RPC/jsonrpc.php) | `AnopeRPC`: a small PHP client for Anope's JSON-RPC interface |
| [`anope-translations/anope-2.1.28/anope.fr_FR.po`](anope-translations/anope-2.1.28/anope.fr_FR.po) | French translation for Anope 2.1.28 |

---

## Web Panel plugins

### anope_rpc

Adds an **Anope** menu to the UnrealIRCd Web Panel, available in English, French, Spanish, Dutch, German and Polish.

![anope_rpc](unrealircd-webpanel-plugins/anope_rpc/screenshots/screenshot.png)

**Pages**

- **Dashboard**: counters, TLS / identified / away ratios, connection and identification history, top channels, server load, TLDs, clones, longest-connected users, auto-refresh
- **Users**: filterable table and detail pages
- **Channels**: sortable list; detail pages with topic, modes, members and shared members
- **Accounts**: registrations per month, inactive accounts, online sessions
- **Servers & opers**: topology, load, services operators status
- **Tools**: diagnostics, RPC explorer, announcements, private messages, credentials test, mask search, cache purge
- An Anope card on the panel home page

**Requirements**

- UnrealIRCd Web Panel (recent), PHP 8 with `curl` (`pdo_sqlite` for identification history)
- Anope **2.1.14+** with the `httpd`, `jsonrpc` and `rpc_data` modules
  - `rpc_message` for announcements, `rpc_user` for the credentials test
  - Bind `httpd` to localhost or use TLS

**Quick install**

```bash
cd /path/to/unrealircd-webpanel/plugins
cp -r /path/to/unrealircd-contrib-madrix/unrealircd-webpanel-plugins/anope_rpc .
chown -R www-data:www-data anope_rpc
```

1. Enable `anope_rpc` in **Settings → Plugins** (or add it to `plugins` in `config/config.php`).
2. Set the Anope JSON-RPC URL, token, cache lifetime and default language in **Settings → General** (or copy `config.sample.php` to `config.php` in the plugin folder).
3. Check **Anope → Tools** for a "Connected" status.
4. Optional, for complete identification history — run the cron every minute:
   ```cron
   * * * * * php /path/to/unrealircd-webpanel/plugins/anope_rpc/cron.php
   ```

> **Nginx users:** block access to the plugin's `data/` folder manually (Apache is covered by the bundled `.htaccess`).

Read-only access is given to all panel users; announcements, messages, credentials test, unrestricted RPC explorer and e-mail addresses require the *Manage users* or *Rehash* permission.

See the [full plugin README](unrealircd-webpanel-plugins/anope_rpc/README.md) for configuration details, version detection, languages and limitations.

### IPCloneDetectorAndASNAnalyzer

Adds two entries under the panel's **Tools** menu: **Clones & ASN** and **Security groups**.

![IPCloneDetectorAndASNAnalyzer](unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer/screenshots/screenshot.png)

**Features**

- KPIs: total users, IPv4 / IPv6 share, users with / without an account, number of ASNs and countries
- Users grouped by **ASN** (with PeeringDB links, country flags, IPv4/IPv6 breakdown, filter box)
- Users by **country**: pie chart and table
- **Clone detection**: by exact IP, and by IPv6 /64 prefix
- Lists of `~asn:` and other extended **server bans**
- Search across connected users, per-ASN and per-country user lists
- Optional (experimental) "bad ASN" marking from `badasn/list.txt`

**Requirements**

- UnrealIRCd Web Panel 0.9+
- The **GeoIP** module enabled in UnrealIRCd (`modules.conf`); ASN and country data come from it

**Install**

```bash
cd /path/to/unrealircd-webpanel/plugins
cp -r /path/to/unrealircd-contrib-madrix/unrealircd-webpanel-plugins/IPCloneDetectorAndASNAnalyzer .
```

Then enable `IPCloneDetectorAndASNAnalyzer` in **Settings → Plugins**.

---

## AnopeRPC PHP client

[`anope-2.1.28/docs/RPC/jsonrpc.php`](anope-2.1.28/docs/RPC/jsonrpc.php) provides the `AnopeRPC` class, a JSON-RPC 2.0 client over cURL with optional bearer token.

```php
require 'jsonrpc.php';

$arpc = new AnopeRPC("http://127.0.0.1:8080/jsonrpc", "your-token");
try {
    print_r($arpc->listServers("full"));
} catch (Throwable $e) {
    echo $e->getMessage(), PHP_EOL;
}
```

| Anope module | Methods |
|---|---|
| `rpc_data` | `listAccounts`, `account`, `listChannels`, `channel`, `listOpers`, `oper`, `listServers`, `server`, `listUsers`, `user` |
| `rpc_message` | `messageNetwork`, `messageServer`, `messageUser` |
| `rpc_user` | `checkCredentials`, `identify`, `listCommands`, `command` |

Any other method can be called with `$arpc->run('method.name', ...$params)`.

---

## Anope French translation

[`anope-translations/anope-2.1.28/anope.fr_FR.po`](anope-translations/anope-2.1.28/anope.fr_FR.po) is a French (`fr_FR`) translation of Anope's language strings. Copy it into Anope's `language/` directory and rebuild Anope to use it.

