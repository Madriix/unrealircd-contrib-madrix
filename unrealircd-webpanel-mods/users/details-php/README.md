# User details: JSON log for UnrealIRCd Webpanel

This version of `details.php` adds a **JSON Log** panel to the **User Lookup** page (`Users → details`) of the UnrealIRCd webpanel. It shows the raw user object returned by the RPC API, right under the Basic Information, User Settings and Channels cards.

## Features

- A new **JSON Log** card at the bottom of the user details page shows the full object returned by the RPC API (`user.get`), nicely formatted.
- The panel is **collapsed by default**. Click the **JSON Log** title to open or close it.
- A **Copy** button copies the JSON to the clipboard, even while the panel is collapsed.
- Long output scrolls inside the panel instead of stretching the page.
- Slashes and accented characters are kept as they are, and invalid UTF-8 (common on IRC) is replaced instead of breaking the output.
- All values are displayed as plain text and are never interpreted as HTML.

## Requirements

- A working UnrealIRCd Webpanel installation.
- Bootstrap's JavaScript must be loaded on the page. It ships with the webpanel and is already used for the other collapsible elements.

## Installation

All you need to do is replace the original file with the new one.

1. Back up the current file:

   ```bash
   cp /unrealircd-webpanel/users/details.php /unrealircd-webpanel/users/details.php.bak
   ```

2. Copy the new file over the old one:

   ```bash
   cp details.php /unrealircd-webpanel/users/details.php
   ```

3. Make sure the web server can read the file. Adjust the user to your system, for example `www-data` on Debian/Ubuntu:

   ```bash
   chown www-data:www-data /unrealircd-webpanel/users/details.php
   chmod 644 /unrealircd-webpanel/users/details.php
   ```

4. Open **Users**, click a nickname, and scroll to the bottom of the page. If the old version still shows, force a reload with `Ctrl+F5`.

There is no need to restart UnrealIRCd or the web server.

## Uninstall

Put the backup back in place:

```bash
mv /unrealircd-webpanel/users/details.php.bak /unrealircd-webpanel/users/details.php
```

## Note

- Updating the webpanel (for example with `git pull`) may overwrite this file. Remember to replace it again after each update.
