# MOTD Editor (UnrealIRCd webpanel plugin)

An editor for the MOTD, Short MOTD, Rules, Oper MOTD and Bot MOTD files:
- IRC colors and formatting: toolbar, shortcuts Ctrl+B/I/U/R/O/K, and a palette of all 99 colors (text and background);
- live preview on a dark or light background, with a "client style" mode that puts "- " in front of each line;
- a warning when a line is longer than 400 bytes;
- import and export of a `.motd` file; formatting codes pasted from an IRC client are converted automatically;
- history of the last 25 versions of each file (view, restore);
- rehash of the UnrealIRCd servers from the page (Anope and other U-lined servers are left out).

## How it works

The panel serves each file at the URL `plugins/motd_editor/serve.php?f=motd&key=<token>`.
UnrealIRCd fetches it at startup and on every rehash through a `tld { mask *; ... }` block.
If the panel cannot be reached, UnrealIRCd keeps using its cached copy.

The texts are stored in `data/motd_editor.php`. That file begins with a PHP line that
stops anyone from reading it over the web, even on a server without `.htaccess`, such as nginx.

## Installation

1. Copy the `motd_editor/` folder into the panel's `plugins/` directory.
2. Add `motd_editor` to the list of active plugins, the same way as your other plugins.
3. Give the "Can edit the MOTD and rules (MOTD Editor)" permission to the roles that need it.
   Super-Admin roles have it automatically. Rehashing also requires the rehash permission.
4. Open Tools > MOTD Editor, save the MOTD, then copy the `tld` block shown on the page
   into `unrealircd.conf` on each server and rehash.

The block only contains files that have already been saved. If you add a file later,
copy the block again.

Requires UnrealIRCd 6, which accepts https URLs in the tld block, and PHP 8 with mbstring.
