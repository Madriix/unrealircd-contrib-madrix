# Eject User — plugin for the UnrealIRCd admin panel

Adds an **Eject User** entry to the **Tools** menu of the [UnrealIRCd admin panel](https://github.com/unrealircd/unrealircd-webpanel). It removes a user from the IRC network through the UnrealIRCd JSON-RPC API.

| Method | JSON-RPC call | What other users see |
|---|---|---|
| **Quit** | `user.quit` | A normal QUIT, as if the user had left on their own |
| **Kill** | `user.kill` | A KILL, showing that the user was forcefully disconnected |

Some IRC clients reconnect right away after a QUIT, but not always after a KILL. Official documentation: <https://www.unrealircd.org/docs/JSON-RPC:User>

## Requirements

- UnrealIRCd 6 with JSON-RPC enabled, and an RPC server configured in the panel (*Settings → RPC Servers*).
- The `rpc-user` account used by the panel must be allowed to call `user.quit` and `user.kill`.
- A version of the panel with CSRF protection (`panel_csrf_token()`).

## Installation

1. Copy the `user_eject` folder into the panel's `plugins/` folder:

   ```
   unrealircd-webpanel/
   └── plugins/
       └── user_eject/
           ├── user_eject.php
           ├── index.php
           └── README.md
   ```

2. Enable the plugin by adding `"user_eject"` to the `$config["plugins"]` array in `config/config.php`:

   ```php
   $config["plugins"] = [
       "sql_db",
       // ...
       "user_eject",
   ];
   ```

3. Reload the panel: the entry appears under **Tools**, and the plugin under *Settings → Plugins*.

## Usage

1. **Tools → Eject User**.
2. Type the start of the nick and press **Tab** to complete it. Press **Tab** again for the next matching nick, **Shift+Tab** for the previous one.
3. Enter the reason.
4. Choose **Quit** or **Kill**, then click **Eject** and confirm.

The result is shown at the top of the page: success, user not found, or the error returned by UnrealIRCd.
