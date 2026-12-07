# User History (UnrealIRCd webpanel plugin)

A moderation profile for a **nick**, an **IP**, an **account** or a **ban ID** (Tools > User History):

- **Online now**: current session, user@host, account, country and current channels.
- **Active bans and exceptions** that cover the person: server bans (G-Line, Z-Line, Shun...),
  including CIDR ranges such as `*@2a01:db8:1:2::/64`, wildcard hosts, `~account:` bans,
  Q-Lines on the nick, and ban exceptions.
- **Sanctions history**: bans added, removed or expired, spamfilter hits, kills, refused connections,
  blacklist hits, forced nick changes, Q-Line attempts...
- **Connection history**: archived connects and disconnects (with quit reason) plus the server's WHOWAS.
- **Linked identities**: other nicks, IPs, accounts, hosts, realnames, countries and ASN seen together.
  Each one is a link to its own profile.
- **Ban IDs**: search a ban or spamfilter ID (like `GFQ6ZPH6QHV` or `SPAMJB6Y7B5`), for example the one a user quotes
  after being refused. You get the ban's details, who set or removed it, what it targets, and the people it stopped.
  IDs shown anywhere in a profile are links.
- **Spamfilter page**: each filter that caught someone gets a red badge ("12 hits · 5 people").
  Click it to see who. A box at the top hides the filters that never caught anyone.
- **Moderation notes** written by panel users. Notes made with the panel's built-in notes feature are shown too, read only.

## Why an archive?

UnrealIRCd keeps only its **last 1000 log events** in memory. On a busy network that can be less than an hour.
This plugin copies the interesting events (connections, bans, sanctions, nick events) to:

- the SQL table `<prefix>user_history` when the **SQLDB** plugin is loaded (recommended);
- otherwise `data/user_history_events.php`, with bans and sanctions only. Connections would be too many for a file.

Archiving happens:
- every 2 minutes while someone uses the panel;
- each time a profile is opened;
- from a **cron job** if you add one (recommended, so nothing is lost at night):

```
*/5 * * * * curl -fsS 'https://your.panel/plugins/user_history/harvest.php?key=TOKEN' >/dev/null
```

The exact line with your token is shown at the bottom of the User History page ("Archive").
Connections are kept 90 days and sanctions 730 days by default. You can change this on the same page.

Channel joins and parts are not kept by UnrealIRCd, so the profile can only show current channels.

## Installation

1. Copy the `user_history/` folder into the panel's `plugins/` directory.
2. Add `user_history` to the list of active plugins.
3. Give the "Can view User History and write moderation notes" permission to the roles that need it
   (Super-Admin roles have it automatically).
4. Add the cron job shown on the page.

Requires UnrealIRCd 6.1.1 or later for `log.list` and `whowas.get`, and PHP 8.
Notes and settings are stored in `data/user_history_notes.php` and `data/user_history_state.php`.
These files cannot be read over the web.
