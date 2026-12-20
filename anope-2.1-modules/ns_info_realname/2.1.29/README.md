# ns_info_realname

An Anope 2.1 module that adds the user's real name (GECOS) to the output of `/NickServ INFO`.

- **Compatibility:** Anope 2.1.x (tested against 2.1.29)

## What it does

When someone runs `/NickServ INFO <nick>`:

- If the nick owner is **online and identified**, a `Real name` line shows their current real name.
- If the owner is **offline**, a `Last real name` line shows the last real name seen for that nick.

The last real name is recorded when the owner identifies, changes nick, or quits. It is stored in the services database, so it survives restarts.

Example:

```
-NickServ- Information about nick Madrix:
-NickServ-            Account: Madrix (ID: 42)
-NickServ- Account registered: Dec 18 01:15:00 2026 CET
-NickServ-    Nick registered: Dec 28 01:15:00 2026 CET
-NickServ-        Online from: madrix@example.org
-NickServ-          Real name: Madrix the Great
```

## Installation

1. Copy `ns_info_realname.cpp` into the `modules/third/` directory of your Anope source tree.
2. Rebuild and install Anope:
   ```
   ./Config
   cd build
   make
   make install
   ```
3. Add the module block to `modules.conf` (see below).
4. Load it with `/OperServ MODLOAD ns_info_realname`, or restart services.

## Configuration

```
module
{
    name = "ns_info_realname"

    # If "yes", only the nick owner and opers with the
    # nickserv/auspex privilege can see the real name.
    # Default: "no" (visible to everyone).
    hidden = no
}
```

## Known limitation

Anope 2.1 has no module event for real name changes (for example via `/SETNAME`). For online users the current real name is always shown. For offline users, the stored value is the one seen at their last identify, nick change, or quit.
