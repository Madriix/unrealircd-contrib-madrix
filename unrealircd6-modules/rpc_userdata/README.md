# third/userdata — custom per-user data via JSON-RPC

An UnrealIRCd 6 module that attaches custom data to a connected user. You set the data through the JSON-RPC API (for example from a PHP page). The value can be any JSON value: a string, a number, a boolean, an array or an object. It then shows up:

- in **WHOIS**, as `Nick :user_data: ipv6=2001:db8::1 other=test` (numeric 320), and
- in the user's **JSON** returned by `user.get` / `user.list`, as `"user_data": {"ipv6": "2001:db8::1", "other": "test"}`.

With an optional patch to UnrealIRCd itself, the `ctcp_version` key can also be used in crules (security groups, spamfilters…) through `match_userdata_ctcp_version('pattern')`. See [Using ctcp_version in crules](#using-ctcp_version-in-crules-optional-core-patch).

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
| `crule_match_userdata_ctcp_version-6.2.8.patch` | Optional patch for UnrealIRCd 6.2.8 that adds the `match_userdata_ctcp_version()` crule function |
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

## Using ctcp_version in crules (optional core patch)

UnrealIRCd has no crule function that reads data set by a module, and a module can't add one: the list of crule functions is fixed in `src/modules/crule.c`. To use the `ctcp_version` key in a `rule`, UnrealIRCd itself has to be patched. The module doesn't need any change.

### What the function does

```
match_userdata_ctcp_version('pattern')
```

- Reads the `user_data` value of the user, and the `ctcp_version` key in it.
- Returns **true** if that key matches `pattern`, **false** otherwise.
- Matching is case-insensitive, with `*` (any characters) and `?` (one character) wildcards. The whole value must match, so use `*` around the text you look for (`'*HexChat*'`, not `'HexChat'`).
- Returns **false** when the module isn't loaded, the user has no value, the value isn't an object, or `ctcp_version` is missing or isn't a string.

### Installing it

Do this in the same UnrealIRCd source directory you build from (tested on 6.2.8).

**Option 1: apply the patch**

```sh
cd unrealircd-6.2.8
patch -p1 < /path/to/crule_match_userdata_ctcp_version-6.2.8.patch
make && make install
```

**Option 2: add the lines by hand** in `src/modules/crule.c`, in three places.

1. With the other prototypes near the top, after the line `static int crule_match_tls_cipher(crule_context *, int, void **);`, add:
   ```c
   static int crule_match_userdata_ctcp_version(crule_context *, int, void **);
   ```

2. In the table of functions, after the line `{"match_tls_cipher", 1, crule_match_tls_cipher},`, add:
   ```c
       {"match_userdata_ctcp_version", 1, crule_match_userdata_ctcp_version},
   ```
   The `1` is the number of arguments the function takes.

3. After the whole `crule_match_tls_cipher()` function (just before `static int crule_idle_time(crule_context *context, ...`), add:
   ```c
   /* match_userdata_ctcp_version('mask'): matches the "ctcp_version" key of the
    * "user_data" value set by the third/userdata module (JSON object).
    * Returns false if the module isn't loaded, no value is set, or the key
    * is missing or not a string.
    */
   #define CRULE_USERDATA_MD_NAME   "user_data"
   #define CRULE_USERDATA_CTCP_KEY    "ctcp_version"
   static int crule_match_userdata_ctcp_version(crule_context *context, int numargs, void *crulearg[])
   {
   	const char *arg = (char *)crulearg[0];
   	const char *raw;
   	json_t *val, *ver;
   	int ret = 0;

   	if (!context || !context->client)
   		return 0;

   	raw = moddata_client_get(context->client, CRULE_USERDATA_MD_NAME);
   	if (!raw)
   		return 0;

   	val = json_loads(raw, JSON_DECODE_ANY, NULL);
   	if (!val)
   		return 0;

   	ver = json_is_object(val) ? json_object_get(val, CRULE_USERDATA_CTCP_KEY) : NULL;
   	if (ver && json_is_string(ver) && match_simple(arg, json_string_value(ver)))
   		ret = 1;

   	json_decref(val);
   	return ret;
   }
   ```

Then run `make && make install`.

With either option, **restart** UnrealIRCd afterwards: `crule` is a core module, and a `/REHASH` may not reload it.

To check that it worked, add a rule that uses the function and run `./unrealircd configtest`. An unpatched server rejects it with `rule contains an invalid expression: Unknown function`.

### Using it

Put the pattern between single quotes. Inside the quotes it can contain spaces and any character except `'`, up to 160 characters.

Block private and channel messages from a given client:

```
spamfilter {
    rule "match_userdata_ctcp_version('*python-requests*')";
    target { private; channel; }
    action block;
    reason "Bots are not allowed to talk";
}
```

Group users by client, then use the group anywhere a security group is accepted:

```
security-group mibbit-users {
    rule "match_userdata_ctcp_version('*Mibbit*')";
}
```

Combine it with other crule functions using `&&`, `||`, `!` and parentheses:

```
rule "!is_identified() && match_userdata_ctcp_version('*Mozilla/5.0 (X11*')";
```

### Limits

- The value is set through JSON-RPC **after** the user has connected. Checks done at connect time (`allow` blocks, `ban user`, security groups evaluated on connect) never see it, so the function returns false there. Rules evaluated later, such as spamfilters on messages, do see it.
- The key name is fixed in the code (`CRULE_USERDATA_CTCP_KEY`). To use another key, change that `#define` and rebuild.
- This is a change to UnrealIRCd itself: apply it again after every UnrealIRCd upgrade, on every server whose configuration uses the function. A server without it will refuse a configuration that uses it.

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
