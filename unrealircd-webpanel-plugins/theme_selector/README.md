# Theme Selector — UnrealIRCd Admin Panel plugin

Adds a **Panel Theme** card to *Settings → General Settings* so you can choose the look of the admin panel.
The choice applies to every panel user. Only accounts allowed to edit settings (`manage_users`) can change it.

Included themes:
- **Neon Midnight**: dark glassmorphism with cyan, violet and pink neon accents.
- **UnrealIRCd.org**: light theme inspired by the official website. It has a linen background, white boxes with thin blue borders, a blue banner and the Ubuntu / Open Sans fonts.

## Installation

1. Copy the `theme_selector/` folder into the webpanel's `plugins/` directory:
   ```
   unrealircd-webpanel/plugins/theme_selector/theme_selector.php
   ```
2. Enable the plugin in `config/config.php` by adding `theme_selector` to the `plugins` list:
   ```php
   'plugins' =>
   array (
     0 => 'file_db',        // (or sql_db, keep your existing plugins)
     1 => 'theme_selector',
   ),
   ```
3. Go to *Settings → General Settings*, click a theme to preview it, then click **Save**.

## Adding a theme

Create a folder in `themes/`. Its name may only contain letters, digits, `-` or `_`:

```
themes/my-theme/
├── theme.css    (required) loaded after the panel's own CSS
└── theme.json   (optional)
```

`theme.json`:
```json
{
    "name": "My theme",
    "author": "Me",
    "description": "A short description.",
    "preview": ["#101010", "#ff0055", "#00ffaa"]
}
```

The theme shows up in the list automatically. The `preview` colours are used to draw its thumbnail.

### Tips for writing a theme
- The panel uses Bootstrap 4. The sidebar is `#sidebarlol`, the top bar is `nav.topbar` and the content area is `#main_contain`.
- Don't put a positive `z-index` on `#main_contain` or `.media`. The content area would then cover the sidebar and block clicks on it.
- Don't add horizontal margins to sidebar items. They would overflow the sidebar, which is only 160 px wide.
- The panel's own CSS (`unrealircd-admin.css`) sets a background on the table cells (`td`) of striped tables. Override it on the `td` / `th` cells, not only on the rows.
- Some plugins ship their own CSS, for example Network Stats (`.ns-kpi`), IP Clone Detector (`table.irc-table`) and UnrealDocs (`.ud-search`). Check their pages too.
