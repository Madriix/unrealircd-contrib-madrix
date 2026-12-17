# Madrix Plugins for UnrealIRCd Webpanel

This plugin lists the webpanel plugins published in [unrealircd-webpanel-plugins](https://github.com/Madriix/unrealircd-contrib-madrix/tree/main/unrealircd-webpanel-plugins) and lets you install, update and delete them from the panel.

## Features

- A **Madrix Plugins** page in the **Settings** menu.
- **Check for updates** reads the list from GitHub. New plugins in the repository show up by themselves.
- **Install / update selected** downloads the plugin and adds it to the plugins list in `config/config.php`.
- **Delete selected** removes it from `config/config.php` and deletes its files. Files that are not on GitHub (settings, databases, themes you added) stay, unless you tick *also delete their own files*. What plugins store in the panel's `data/` folder always stays.

| Status | Meaning |
|--------|---------|
| Not installed | The plugin is not in the panel |
| Up to date | Same files as on GitHub |
| Update available | GitHub has other files |
| Modified here | Nothing new on GitHub, but you edited the files. Updating replaces your changes |
| Newer than GitHub | Your version number is higher. Updating goes back to the GitHub version |
| Disabled | The files are there, but the plugin is not in `config/config.php`. Install it to enable it |

## Safety

- Every downloaded file is checked against GitHub's checksum, and all files are downloaded before anything changes.
- PHP files are checked for syntax errors with your PHP version. A new plugin is loaded once before it is enabled.
- If a file cannot be written, the previous files are put back.
- `file_db`, `sql_db` and `config_blocks` are never touched, and this plugin cannot delete itself.
- Only panel users who can manage plugins see the page.

## Requirements

- PHP must be able to reach `api.github.com` and `raw.githubusercontent.com` (curl or `allow_url_fopen`).
- The web server user must be able to write `plugins/`, `config/` and `data/`.

## Installation

Copy the folder into the `plugins` folder of the webpanel, and let the web server write the plugins. Adjust the paths and the user (`www-data` on Debian/Ubuntu):

```
cp -r madrix_plugins /unrealircd-webpanel/plugins/
chown -R www-data:www-data /unrealircd-webpanel/plugins
```

Add it to the plugins list in `config/config.php`:

```php
$config["plugins"] = [
	"file_db",          // keep your existing plugins
	"madrix_plugins",
];
```

Reload the panel, open **Settings → Madrix Plugins** and click **Check for updates**.

## If the panel no longer loads after an update

Remove the plugin's name from the plugins list in `config/config.php`. The panel works again. Once a fixed version is on GitHub, install it from the **Madrix Plugins** page.

## Uninstall

Remove `madrix_plugins` from the plugins list in `config/config.php`, then delete `plugins/madrix_plugins` and `data/madrix_plugins`.
