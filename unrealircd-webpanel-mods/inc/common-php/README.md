# User Lookup menu entry for UnrealIRCd Webpanel

This version of `inc/common.php` adds a **User Lookup** link to the sidebar of the UnrealIRCd webpanel, right under **Users**. It opens `users/details.php`, where you can look up a nickname directly instead of going through the user list.

## Features

- **Users** becomes a section with two links, like **Overview** or **Tools**:
  - **Users**: the usual user list.
  - **User Lookup**: the search page (`users/details.php`).
- Nothing else in the webpanel changes.

## Requirements

- A working UnrealIRCd Webpanel installation.

## Installation

All you need to do is replace the original file with the new one.

Back up the current file:

```
cp /unrealircd-webpanel/inc/common.php /unrealircd-webpanel/inc/common.php.bak
```

Copy the new file over the old one:

```
cp common.php /unrealircd-webpanel/inc/common.php
```

Make sure the web server can read the file. Adjust the user to your system, for example `www-data` on Debian/Ubuntu:

```
chown www-data:www-data /unrealircd-webpanel/inc/common.php
chmod 644 /unrealircd-webpanel/inc/common.php
```

Reload the webpanel: **User Lookup** now shows under **Users** in the sidebar. If the old menu still shows, force a reload with Ctrl+F5.

There is no need to restart UnrealIRCd or the web server.

## Uninstall

Put the backup back in place:

```
mv /unrealircd-webpanel/inc/common.php.bak /unrealircd-webpanel/inc/common.php
```

## Note

Updating the webpanel (for example with `git pull`) may overwrite this file. Remember to replace it again after each update.
