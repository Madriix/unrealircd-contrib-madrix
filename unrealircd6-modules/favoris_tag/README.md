# favoris_tag — UnrealIRCd 6 module

Module for **UnrealIRCd 6.2.8** that adds the user mode **+F**.

When a user logged in to an account sets `+F`, every **private message** they receive from an account listed in **their favorites** (SQL table `hirc_favoris`) arrives with the tag:

```
@discussionner/favori=<sender_account>
```

Example of a line received by the client:

```
@account=Themis;time=2026-12-19T08:46:29.491Z;discussionner/favori=Themis :Themis!u@h PRIVMSG Ubertino :hello
```

The module **never blocks any message**: it only adds the tag.

---

## How it works

| SQL column        | Meaning                                                        |
|-------------------|----------------------------------------------------------------|
| `my_account`      | Account of the user who **receives** the message (the one with +F) |
| `contact_account` | Account of the **sender** who is in their favorites            |

All other columns in the table are ignored.

| Sender                                 | Tag added? |
|----------------------------------------|:----------:|
| Account listed in the favorites        | ✅ yes     |
| Account not in the favorites           | ❌ no      |
| User not logged in to an account       | ❌ no      |
| Recipient without user mode +F         | ❌ no      |
| Channel message                        | ❌ no      |

- Applies to private `PRIVMSG`, `NOTICE` and `TAGMSG`.
- Account names are compared case-insensitively.
- The tag cannot be forged: if a user sends it, it is stripped.
- `+F` can only be set while logged in to an account.

---

## Requirements

- UnrealIRCd **6.2.8** (source tree, to compile the module)
- MariaDB or MySQL development library:
  - Debian / Ubuntu: `sudo apt install libmariadb-dev`
- An SQL account with **SELECT** permission on the favorites table

---

## Installation

From the UnrealIRCd source directory, **as the user that runs the IRCd (not as root)**:

```bash
cp favoris_tag.c src/modules/third/
make -j4
make install
```

A regular `make` is enough: the file contains a `compile-flags` line that tells UnrealIRCd which MariaDB (or MySQL) flags to use. The module is therefore rebuilt correctly on every `make`, including when you upgrade UnrealIRCd.

> Check: in the `make` output, the compile line for `favoris_tag.c` should end with `-lmariadb` (or `-lmysqlclient`).

---

## Configuration

In `unrealircd.conf`:

```
loadmodule "third/favoris_tag";

favoris-tag {
    host     "127.0.0.1";      // optional (default: 127.0.0.1)
    port     3306;             // optional (default: 3306)
    user     "hirc";           // required
    password "secret";
    database "hirc";           // required
    table    "hirc_favoris";   // optional (default: hirc_favoris)
    refresh  300;              // optional, in seconds (default: 300, minimum: 10)
};
```

Then, on IRC (as an IRCop): `/rehash`

Example of a read-only SQL account:

```sql
CREATE USER 'hirc'@'localhost' IDENTIFIED BY 'secret';
GRANT SELECT ON hirc.hirc_favoris TO 'hirc'@'localhost';
```

---

## Usage

```
/mode MyNick +F    enable the tag on my private messages
/mode MyNick -F    disable the tag
```

### Client side

The client must enable the IRCv3 **`message-tags`** capability (`CAP REQ :message-tags`), otherwise UnrealIRCd does not send it any tags. This is an UnrealIRCd rule, not a limitation of the module.

The client (webchat, script…) only needs to check whether `discussionner/favori` is present in the message tags to know that the sender is a favorite.

---

## Keeping favorites up to date

Favorites are kept in memory (so the database is not queried for every message). They are reloaded:

- **immediately**, when the website calls the JSON-RPC method `favoris.reload` (see below);
- every **5 minutes** (configurable with `refresh`), as a safety net in case a call from the website was lost;
- when a user sets `+F` (at most once every 10 seconds).

### If MariaDB is down

- **Tags keep working** with the last loaded list, even after a `/rehash`. Only favorites added during the outage are not taken into account.
- A failed reload attempt freezes the IRCd for **at most 1 second** (2 seconds the first time, if the existing connection has to be re-established). If MariaDB is simply stopped, the failure is immediate and there is no freeze.
- After a failure, the module **makes no new attempt for 60 seconds**, whatever triggered the request (timer, `+F` or website). During a 10-minute outage, that means at most about ten freezes of roughly 1 second.
- The error is written to the UnrealIRCd logs (one line per attempt).
- As soon as the database is back, the next attempt reloads the list normally.

These delays can be changed at the top of `favoris_tag.c` (`FAV_SQL_TIMEOUT` and `FAV_PAUSE_ON_ERROR`).

### Instant reload from the website: `favoris.reload`

The website calls this method right after each favorite is **added or removed**. The tag then applies within a second.

#### 1. Enable JSON-RPC in `unrealircd.conf`

```
include "rpc.modules.default.conf";

/* API port, reachable from localhost only */
listen {
    ip 127.0.0.1;
    port 8600;
    options { rpc; }
}

/* Limited permissions: this account can ONLY reload the favorites */
rpc-class favorites-only {
    permissions { favoris { reload; } }
}

rpc-user website {
    match { ip 127.0.0.1; }
    password "a_long_and_secret_password";
    rpc-class favorites-only;
}
```

Then `/rehash`.

> If the website is not on the same machine as the IRCd, replace `127.0.0.1` with the web server's IP address (in `listen` and in `match`).

#### 2. Call the method from the website (PHP)

```php
<?php
function favoris_reload(): bool
{
    $ch = curl_init('https://127.0.0.1:8600/api');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'jsonrpc' => '2.0',
            'method'  => 'favoris.reload',
            'params'  => new stdClass(),
            'id'      => 1,
        ]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_USERPWD        => 'website:a_long_and_secret_password',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        // Self-signed IRCd certificate, local connection only:
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode((string)$response, true);
    return !empty($data['result']['reloaded']);
}

// Example: after adding a favorite
// $pdo->prepare('INSERT INTO hirc_favoris (my_account, contact_account) VALUES (?, ?)')->execute([$me, $contact]);
// favoris_reload();
```

If the call fails (IRCd stopped, etc.), that is fine: the automatic reload every 5 minutes will catch up.

#### Possible responses

Success (`count` = number of favorites in memory):

```json
{"jsonrpc": "2.0", "method": "favoris.reload", "id": 1, "result": {"reloaded": true, "count": 1234}}
```

SQL error:

```json
{"jsonrpc": "2.0", "method": "favoris.reload", "id": 1, "error": {"code": -32603, "message": "Could not reload favorites (SQL error, see the IRCd logs)"}}
```

Database paused after a recent failure (no attempt made, immediate response):

```json
{"jsonrpc": "2.0", "method": "favoris.reload", "id": 1, "error": {"code": -32603, "message": "SQL database unavailable (recent failure), will retry automatically soon"}}
```

To test manually from the server:

```bash
curl -sk -u website:a_long_and_secret_password https://127.0.0.1:8600/api \
  -d '{"jsonrpc":"2.0","method":"favoris.reload","params":{},"id":1}'
```

---

## Customization

At the top of `favoris_tag.c`:

| Setting              | Default                  | Purpose                                     |
|----------------------|--------------------------|---------------------------------------------|
| `FAV_UMODE_CHAR`     | `'F'`                    | User mode letter                            |
| `FAV_TAG_NAME`       | `"discussionner/favori"` | Name of the tag added                       |
| `FAV_BLOCK_CONF`     | `"favoris-tag"`          | Name of the configuration block             |
| `FAV_RPC_METHOD`     | `"favoris.reload"`       | Name of the JSON-RPC method                 |
| `FAV_SQL_TIMEOUT`    | `1`                      | Max wait (s) for a database that does not respond |
| `FAV_PAUSE_ON_ERROR` | `60`                     | Pause (s) with no SQL attempt after a failure |

After any change, recompile the module and run `/rehash`.

---

## Limitations

- The tag is only added to private messages, not to channel messages.
- On a network with several servers, the module must be loaded (with SQL access) on every server where users with `+F` connect, and the website must call `favoris.reload` on each of those servers.
- The SQL query blocks the IRCd while reloading: a few milliseconds normally, at most 1 second if the database does not respond (2 seconds the first time). See "If MariaDB is down".
