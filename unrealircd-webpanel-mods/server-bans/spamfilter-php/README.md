# Spamfilter: detail popup for UnrealIRCd Webpanel

This version of `spamfilter.php` adds a detail popup to the **Spamfilter** page of the UnrealIRCd webpanel. It works like the one in the log viewer.

## Features

- Clicking a row in the table opens a popup with two tabs:
  - **Spamfilter**: ID, type, match type, mask, rule, targets, action, duration, reason, set by, set on, expiry, "set in config", hits and last hit (also for exempted hits).
  - **JSON**: the full object returned by the RPC API, nicely formatted.
- Clicking the checkbox does not open the popup, so selecting entries for deletion still works.
- Spamfilters defined in the configuration file (`set_in_config`) cannot be selected, because the RPC API cannot delete them.
- All values are displayed as plain text and are never interpreted as HTML.

## Requirements

- A working UnrealIRCd Webpanel installation.
- The file `js/json-formatter.umd.js` must be present in the webpanel. It ships with the webpanel and is already used by the log viewer.

## Installation

All you need to do is replace the original file with the new one.

1. Back up the current file:

   ```bash
   cp /unrealircd-webpanel/server-bans/spamfilter.php /unrealircd-webpanel/server-bans/spamfilter.php.bak
   ```

2. Copy the new file over the old one:

   ```bash
   cp spamfilter.php /unrealircd-webpanel/server-bans/spamfilter.php
   ```

3. Make sure the web server can read the file. Adjust the user to your system, for example `www-data` on Debian/Ubuntu:

   ```bash
   chown www-data:www-data /unrealircd-webpanel/server-bans/spamfilter.php
   chmod 644 /unrealircd-webpanel/server-bans/spamfilter.php
   ```

4. Reload the **Server Bans → Spamfilter** page in your browser. If the old version still shows, force a reload with `Ctrl+F5`.

There is no need to restart UnrealIRCd or the web server.

## Uninstall

Put the backup back in place:

```bash
mv /unrealircd-webpanel/server-bans/spamfilter.php.bak /unrealircd-webpanel/server-bans/spamfilter.php
```

## Note

Updating the webpanel (for example with `git pull`) may overwrite this file. Remember to replace it again after each update.
