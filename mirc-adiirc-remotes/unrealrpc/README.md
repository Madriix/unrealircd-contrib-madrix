# unrealrpc.mrc

A mIRC / AdiIRC remote script to control an **UnrealIRCd 6** server through its [JSON-RPC API](https://www.unrealircd.org/docs/JSON-RPC): list users and channels, kill, kick, set topics, add and remove server bans, rehash, or call any API method directly.

Commands can be run locally (`/rpc`) or from IRC (`!rpc`) by trusted users.

## Features

- HTTPS connection to `/api` with HTTP Basic authentication
- Ready-made shortcuts for common admin actions
- Raw access to any API method with your own JSON params
- Readable output: lists are shown as names, objects as `key=value` summaries
- The full JSON of the last response is saved to `rpc-last.json`
- Handles connection errors, HTTP errors (401 detected explicitly), API errors and timeouts
- Several requests can run at the same time (one socket per request)
- Works with mIRC and AdiIRC (Tested only on AdiIRC)

## 1. UnrealIRCd setup

In `unrealircd.conf`:

```
include "rpc.modules.default.conf";

listen {
    ip 127.0.0.1;
    port 8600;
    options { rpc; }
}

rpc-user apiuser {
    match { ip 127.*; }
    rpc-class full;
    password "password";
}
```

Then `/rehash` (or restart) the server.

- Use a strong password.
- `match { ip ... }` must match the IP that mIRC connects **from**. If mIRC runs on another machine, adjust both `listen { ip ... }` and the `match` block.

See the [UnrealIRCd JSON-RPC docs](https://www.unrealircd.org/docs/JSON-RPC) for details.

## 2. Install the script

1. Copy `unrealrpc.mrc` into your mIRC folder.
2. Load it:
   ```
   /load -rs unrealrpc.mrc
   ```
   or open the Scripts Editor (`Alt+R`) and use **File > Load**.
3. Edit the configuration block at the top of the file, then reload it.

| Alias             | Default      | Description                                                     |
|-------------------|--------------|-----------------------------------------------------------------|
| `rpc.host`        | `127.0.0.1`  | UnrealIRCd host or IP                                           |
| `rpc.port`        | `8600`       | Port of the `listen` block with `options { rpc; }`              |
| `rpc.path`        | `/api`       | API path (no need to change)                                    |
| `rpc.user`        | `apiuser`    | Name of the `rpc-user` block                                    |
| `rpc.pass`        | `password`   | Password of the `rpc-user` block                                |
| `rpc.tls`         | `-ea`        | `-ea` accepts a self-signed certificate, `-e` requires a valid one |
| `rpc.timeout.sec` | `10`         | Seconds to wait before giving up                                |
| `rpc.maxlen`      | `400`        | Max characters shown for a single reply                         |
| `rpc.maxlines`    | `3`          | Max lines a list may take when replying in a channel            |

Test it:

```
/rpc info
```

## 3. Usage

### Commands

| Command                                  | API method            | Example                                  |
|------------------------------------------|-----------------------|------------------------------------------|
| `info`                                   | `rpc.info`            | `/rpc info`                              |
| `stats`                                  | `stats.get`           | `/rpc stats`                             |
| `rehash`                                 | `server.rehash`       | `/rpc rehash`                            |
| `users`                                  | `user.list`           | `/rpc users`                             |
| `chans`                                  | `channel.list`        | `/rpc chans`                             |
| `bans`                                   | `server_ban.list`     | `/rpc bans`                              |
| `whois <nick>`                           | `user.get`            | `/rpc whois Bob`                         |
| `chan <#channel>`                        | `channel.get`         | `/rpc chan #help`                        |
| `kill <nick> [reason]`                   | `user.kill`           | `/rpc kill Spammer flooding`             |
| `kick <#channel> <nick> [reason]`        | `channel.kick`        | `/rpc kick #help Bob calm down`          |
| `topic <#channel> <text>`                | `channel.set_topic`   | `/rpc topic #help Welcome!`              |
| `ban <type> <mask> <duration> [reason]`  | `server_ban.add`      | `/rpc ban gline *@203.0.113.5 1d spam`   |
| `unban <type> <mask>`                    | `server_ban.del`      | `/rpc unban gline *@203.0.113.5`         |

Ban types are the UnrealIRCd ones: `kline`, `gline`, `zline`, `gzline`, `shun`...

When no reason is given, a default one is used (for example `Killed by <nick>`). Bans and topics are recorded with `set_by` set to the nick who issued the command.

### Any other method

Anything containing a dot is sent as a raw method, with optional JSON params:

```
/rpc spamfilter.list
/rpc user.set_vhost {"nick":"Bob","vhost":"staff.example.org"}
/rpc server_ban_exception.list
```

The full list of methods is in the [JSON-RPC technical documentation](https://www.unrealircd.org/docs/JSON-RPC:Technical_documentation).

### Output

```
[RPC] name=Bob username=~bob hostname=example.net ip=198.51.100.7 realname=Bob account=bob servername=irc.example.org
[RPC] #help #lobby #staff
[RPC] Total: 3
[RPC] Error: Nickname not found
```

Long responses are cut on screen. The full JSON is always available in `rpc-last.json`, next to the script.

### From IRC

Users with access level `500` can use the same commands with `!rpc`, in a channel or in private:

```
/auser 500 *!*@your.trusted.host
```

```
<Admin> !rpc users
<You>   [RPC] Alice Bob Admin
<You>   [RPC] Total: 3
```

In a channel, lists are limited to `rpc.maxlines` lines to avoid flooding.

> mIRC does not trigger `on TEXT` events for your own messages, so typing `!rpc` yourself does nothing. Use `/rpc` instead.

## Troubleshooting

Turn on debug mode, run a command, and look at the `@rpc` window:

```
/rpc.debug on
/rpc info
```

It shows the request sent, connection errors, the HTTP headers and the start of the response. Turn it off with `/rpc.debug off`.

| What you see in `@rpc`                    | Likely cause                                                      |
|-------------------------------------------|-------------------------------------------------------------------|
| `sockerr=3` / connection refused          | Wrong host/port, or no `listen { options { rpc; } }` block        |
| `sockerr=3` mentioning SSL/certificate    | `rpc.tls` is `-e` with a self-signed certificate: use `-ea`        |
| `HTTP/1.1 401`                            | Wrong `rpc.user` / `rpc.pass`, or your IP doesn't match `rpc-user { match }` |
| `HTTP/1.1 404`                            | Wrong `rpc.path` (must be `/api`) or RPC modules not loaded       |
| Nothing at all                            | Script not loaded: check `/load -rs unrealrpc.mrc`                |

## Security

- **Anyone with access level 500 can kill, kick and ban.** Only add hostmasks that cannot be spoofed: a static IP, or a vhost/cloak that only your account can get. Don't use `*!*@*` or a nick-only mask.
- The API password is stored in plain text in the script.
- `-ea` accepts any certificate, which is fine for `127.0.0.1`. Over a network, use a real certificate and set `rpc.tls` to `-e`. Otherwise someone in the middle could read the password.
- Keep the RPC listener bound to `127.0.0.1` when you can, and restrict `rpc-user { match { ... } }` to the IPs you need.

## Limitations

- Responses are parsed with regular expressions, not a full JSON parser. Summaries read the first 4000 characters; lists (`users`, `chans`, `bans`) read the whole response.
- Raw params are sent as-is: they must be valid JSON.
- One HTTP request per command (no persistent connection), so `rpc.set_issuer` and log streaming (`log.subscribe`) are not supported.
