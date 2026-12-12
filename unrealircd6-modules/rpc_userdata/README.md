# third/userdata — custom per-user data via JSON-RPC

An UnrealIRCd 6 module that attaches custom data to a connected user. You set the data through the JSON-RPC API (for example from a PHP page). The value can be any JSON value: a string, a number, a boolean, an array or an object. It then shows up:

- in **WHOIS**, as `Nick :user_data: ipv6=2001:db8::1 other=test` (numeric 320), and
- in the user's **JSON** returned by `user.get` / `user.list`, as `"user_data": {"ipv6": "2001:db8::1", "other": "test"}`.

## Requirements

- UnrealIRCd 6.1.8 or later (tested version: 6.2.8)
- The UnrealIRCd source tree you built from (to compile the module)
- JSON-RPC enabled (see below)
- A bot able to send JSON, or PHP with the cURL extension for the example script

## Files

| File | Purpose |
|---|---|
| `userdata.c` | The UnrealIRCd module |
| `rpc_userdata.php` | Example PHP page that sets the value and reads it back |
| `rpc_userdata.js` | Example JavaScript that sets the value and reads it back |
| `README.md` | This file |

## Installation

1. Copy `userdata.c` into `src/modules/third/` in your UnrealIRCd source directory.
2. From the source directory, build and install:
   ```sh
   make && make install
   ```
3. Load the module in `unrealircd.conf`:
   ```
   loadmodule "third/userdata";
   ```
4. Enable JSON-RPC if it isn't already:
   ```
   include "rpc.modules.default.conf";

   listen {
       ip 127.0.0.1;
       port 8600;
       options { rpc; }
   }

   rpc-user apiuser {
       match { ip 127.0.0.1; }
       password "password";
   }
   ```
5. Run `/REHASH` (or restart UnrealIRCd).

## JSON-RPC methods

Requests are HTTPS `POST`s to `/api` on the RPC port, with HTTP Basic auth using the `rpc-user` credentials.

### `userdata.set`

Sets the value on a user. By default it replaces any previous value.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `nick` | string | yes | Nickname of the target user |
| `value` | any JSON value | yes | Value to store (max 350 bytes once encoded as compact JSON) |
| `merge` | boolean | no | If `true` and both the new and the existing value are objects, only the given keys are added or replaced; the other keys are kept. Default `false`. |

A string:

```json
{"jsonrpc": "2.0", "method": "userdata.set", "params": {"nick": "Alice", "value": "test"}, "id": 1}
```

An object:

```json
{"jsonrpc": "2.0", "method": "userdata.set", "params": {"nick": "Alice", "value": {"ipv6": "2001:db8::1", "other": "test"}}, "id": 2}
```

Update one key and keep the others:

```json
{"jsonrpc": "2.0", "method": "userdata.set", "params": {"nick": "Alice", "value": {"other": "updated"}, "merge": true}, "id": 3}
```

Returns `true`, or an error if the nick doesn't exist, `value` is missing, or the value is too long.

### `userdata.del`

Removes the whole value, or a single key of an object.

| Parameter | Type | Required | Description |
|---|---|---|---|
| `nick` | string | yes | Nickname of the target user |
| `key` | string | no | Remove only this key. If it was the last key, the whole value is removed. |

```json
{"jsonrpc": "2.0", "method": "userdata.del", "params": {"nick": "Alice"}, "id": 4}
{"jsonrpc": "2.0", "method": "userdata.del", "params": {"nick": "Alice", "key": "other"}, "id": 5}
```

### Reading the value

Use the built-in `user.get`:

```json
{"jsonrpc": "2.0", "method": "user.get", "params": {"nick": "Alice"}, "id": 6}
```

The result contains the field at the top level of the client object, with its original JSON type:

```json
{
  "result": {
    "client": {
      "name": "Alice",
      "user_data": {
        "ipv6": "2001:db8::1",
        "other": "test"
      },
      "...": "..."
    }
  }
}
```

### WHOIS format

| Stored value | WHOIS line |
|---|---|
| `"test"` | `Alice :user_data: test` |
| `{"ipv6": "2001:db8::1", "other": "test"}` | `Alice :user_data: ipv6=2001:db8::1 other=test` |
| `{"tags": ["a", "b"]}` | `Alice :user_data: tags=["a","b"]` |

### Quick test with curl

```sh
curl -s --insecure -X POST \
  -d '{"jsonrpc": "2.0", "method": "userdata.set", "params": {"nick": "Alice", "value": "test"}, "id": 1}' \
  https://apiuser:password@127.0.0.1:8600/api
```

## PHP example

Edit the configuration at the top of `rpc_userdata.php` (`$rpc_url`, `$rpc_user`, `$rpc_pass`), then open:

```
rpc_userdata.php
```

The page sends this PHP array as the value (PHP associative arrays are encoded as JSON objects):

```php
$value = [
    'ipv6'  => '2001:db8::1',
    'other' => 'test',
];
```

It then calls `user.get` and prints the `user_data` field followed by the full user JSON. The file also contains commented examples for `merge` and `userdata.del`.

## WHOIS visibility

By default the WHOIS line is shown only to **IRCOps** and to **the user themselves**. To show it to everyone, remove this check in `userdata_whois()` in `userdata.c` and rebuild:

```c
if (!IsOper(client) && (client != target))
    return 0;
```

## Limits

- The value is sent to the other servers as a single server-to-server line, which is why its size is capped at 350 bytes of compact JSON. Change `USERDATA_MAXLEN` in `userdata.c` if you need to, but stay well below 512.
- An empty PHP array `[]` is encoded as a JSON array, not an object. Use `(object)[]` or a non-empty associative array if you need an object.

## Security notes

- The PHP example disables TLS certificate verification because UnrealIRCd uses a self-signed certificate by default. Only do this when PHP and the IRCd run on the same machine; otherwise use a proper certificate and enable verification.
- Restrict `rpc-user` with a tight `match { ip ...; }` and a strong password. Anyone with RPC access can do far more than set this value.
