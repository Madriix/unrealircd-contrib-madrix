# Mods Patcher for UnrealIRCd Webpanel

This plugin installs and updates the webpanel files published in [unrealircd-webpanel-mods](https://github.com/Madriix/unrealircd-contrib-madrix/tree/main/unrealircd-webpanel-mods), straight from the panel. Before a file is replaced, the current one is kept next to it as a dated backup, so you can go back at any time.

## Features

- A **Mods Patcher** page in the **Settings** menu.
- A **Check for updates** button that lists every mod file from GitHub with its status: *Up to date*, *Update available* or *Not installed*.
- Tick the files you want, then click **Update selected**.
- The previous file is kept as `file.YYYYMMDD.bak`, for example `users/details.php.20261212.bak`. A second backup on the same day gets the time too (`details.php.20261212-031500.bak`).
- Tick files, choose a backup in the **Backups** column and click **Restore selected** to put it back. The version it replaces is backed up too, so a restore can be undone.
- Each downloaded file is checked against GitHub's checksum before it is written. If it does not match, nothing changes.
- Only `.php`, `.css`, `.js` and `.html` files are installed, and never in `config/` or `vendor/`.
- Only panel users who can manage plugins see the page.

## Requirements

- A working UnrealIRCd Webpanel installation.
- PHP must be able to reach `api.github.com` and `raw.githubusercontent.com` (curl or `allow_url_fopen`).
- The web server user must be able to write the files you want to update and their folders.

## Installation

Copy the `mods_patcher` folder into the `plugins` folder of the webpanel:

```
cp -r mods_patcher /unrealircd-webpanel/plugins/
```

Make sure the web server can read the plugin and write the panel files. Adjust the user to your system, for example `www-data` on Debian/Ubuntu:

```
chown -R www-data:www-data /unrealircd-webpanel/plugins/mods_patcher
chown www-data:www-data /unrealircd-webpanel/users /unrealircd-webpanel/inc /unrealircd-webpanel/server-bans
chown www-data:www-data /unrealircd-webpanel/users/details.php /unrealircd-webpanel/inc/common.php /unrealircd-webpanel/server-bans/spamfilter.php
```

Enable the plugin in `config/config.php` by adding `mods_patcher` to the plugins list:

```php
$config["plugins"] = [
	"file_db",
	"mods_patcher",
];
```

Reload the panel and open **Settings → Mods Patcher**. If the menu has not changed, force a reload with Ctrl+F5.

There is no need to restart UnrealIRCd or the web server.

## Uninstall

Remove `mods_patcher` from the plugins list in `config/config.php`, then delete the folder:

```
rm -r /unrealircd-webpanel/plugins/mods_patcher
```

The `.bak` files stay next to the panel files. Delete them by hand if you no longer need them.

## Note

Without an account, GitHub allows about 30 update checks per hour from one server. That is far more than you need, but if you see a "rate limit" message, wait a little and try again.
