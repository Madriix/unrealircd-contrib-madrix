# UnrealDocs — plugin for the UnrealIRCd Admin Panel

Adds a **Documentation** entry to the webpanel navigation bar so you can quickly browse
the official documentation (https://www.unrealircd.org/docs/) without leaving the panel.

## Features
- **English interface by default**, with a language selector in the toolbar:
  English, Français, Deutsch, Polski, Italiano, Español, Nederlands (choice remembered in the browser).
  Menus, sections and page labels are translated; the wiki content itself stays in English.
- **7 curated sections** (~80 key pages): Getting started, Configuration (all main blocks),
  Security & anti-abuse, IRCOps & commands, Network & services, JSON-RPC & panel, Development.
- **Reader mode** (default): the page is fetched server-side through the MediaWiki API,
  sanitized (no scripts or event handlers), cached for 6 hours and shown in the panel's style,
  with an "On this page" table of contents. Internal wiki links stay inside the plugin.
- **Website mode**: the full wiki in an iframe (with a fallback link if the site refuses to be framed).
- **Full-height layout**: the plugin fills the screen down to the panel's fixed footer,
  with no page scrollbar (only the sidebar and the documentation scroll). Normal scrolling on mobile.
- **Instant filter** of the sections + **full-text wiki search** (from 3 characters).
- **Favorites** and **Recent pages** (stored in the browser, collapsible; Recent is collapsed by default),
  back / forward history, copy link, open on unrealircd.org, deep links (`.../plugins/unrealdocs/#Oper_block`).
- Shortcuts: `/` focus search, `Enter` opens the first result, `Esc` clears, `Alt+←/→` back / forward.

## Installation
1. Copy the `unrealdocs/` folder into `<webpanel>/plugins/` (the folder and `unrealdocs.php`
   must keep exactly this name).
2. Enable the plugin in `config/config.php`:
   ```php
   $config["plugins"] = [ "file_db", "unrealdocs" ];   // keep your existing plugins
   ```
3. Reload the panel: the **Documentation** entry appears in the menu.

Requirements: `php-curl` (already required by the panel); `php-xml` (DOM) recommended for HTML sanitizing.
The panel server must be able to reach `https://www.unrealircd.org` (outgoing HTTPS).

## Customizing
- Sections are defined in `catalog.php`: `"Wiki_Page_Name" => "English label"`.
  The page name is the part of the URL after `/docs/`.
- Label translations live in `assets/i18n.js`. Without a translation, the English label is used.
  Adding a language = adding a column to each row and a code to `LANGS`.

## Files
- `unrealdocs.php` — plugin class (`HOOKTYPE_NAVBAR` hook)
- `index.php` — panel page
- `proxy.php` — fetches / sanitizes / caches pages and runs searches (only for logged-in panel sessions)
- `catalog.php` — sections and pages
- `assets/i18n.js` — translations
- `assets/unrealdocs.js`, `assets/unrealdocs.css` — script and styles
