> [!WARNING]
> **Unofficial and experimental:** this module is not affiliated with or supported by the Anope team. It replaces `sql_authentication` and will likely never receive any updates.
>
> It has been running in production on one site for 12 days, using only the **Login keys** feature. Everything else is untested.
 
# sql_authplus

Third-party module for Anope **2.1.28** that replaces `sql_authentication`,
with an optional companion module for UnrealIRCd 6 (`sasl-userinfo`).

Accounts are checked either with an SQL query or, since 1.1, with an
**HTTP webhook** (for example a PHP script that uses `password_verify()`).
Both cover `NickServ IDENTIFY` and SASL PLAIN.

Tested on Anope 2.1.29 (tag `2.1.29`) linked to UnrealIRCd 6.2.8.

| File | Purpose |
|---|---|
| `sql_authplus.cpp` | Anope module |
| `sql_authplus.conf` | example configuration, commented in English |
| `sql_authplus.fr.conf` | the same configuration, commented in French |
| `sasl-userinfo.c` | UnrealIRCd module: sends the ident, WEBIRC/TLS status, nick and realname during SASL |
| `irc-auth.php` | example webhook endpoint |
| `irc-token-lib.php` | login keys: generation (website) and check (`irc-auth.php`) |
| `irc_tokens.sql` | table of used keys (single use) |

| Component | Version |
|---|---|
| package | 1.2 |
| `sql_authplus` (Anope) | 1.1.0 |
| `sasl-userinfo` (UnrealIRCd) | 1.1.0 |
| PHP scripts | 1.2.0 |

## Installation

### 1. Anope

The module links against libcurl (used by the webhook), so install its
development package first: `apt install libcurl4-openssl-dev` (Debian/Ubuntu)
or `dnf install libcurl-devel`. If Anope was already configured, run
`./Config` again (or `cmake .` in the build directory) so the new
dependency is picked up.

```sh
cp sql_authplus.cpp /path/to/anope-2.1.28/modules/third/
cd /path/to/anope-2.1.28/build
make && make install          # or: ninja && ninja install
cp sql_authplus.conf ~/anope/conf/     # or sql_authplus.fr.conf
```

In `modules.conf`:

1. comment out the `module { name = "sql_authentication" ... }` block;
2. keep your `mysql` block (`mysql/main`);
3. add `include { type = "file"; name = "sql_authplus.conf" }`
   (or `sql_authplus.fr.conf` for the French version).

In the configuration, replace `TON_SEL_1` and `TON_SEL_2` with your site's
salts, then restart services.

To update the module: recompile, then `/msg OperServ MODRELOAD sql_authplus`.
For a configuration change only: `/msg OperServ RELOAD`.

### 2. UnrealIRCd (recommended)

On **every** UnrealIRCd server where clients connect (build as the user that
runs the IRCd, not as root):

```sh
cp sasl-userinfo.c ~/unrealircd-6.x.y/src/modules/third/
cd ~/unrealircd-6.x.y && make && make install
```

In `unrealircd.conf`:

```
loadmodule "third/sasl-userinfo";
```

then `/REHASH`. Everything still works without this module, but a SASL
refusal happens later (see below).

## HTTP webhook

Set `webhook_url` and Anope no longer runs `query`: it POSTs a JSON
document to the URL from a small pool of worker threads (services never
block), then handles the answer exactly like an SQL row. Every other feature
(`require`, synchronisation of email/vhost/language, deferred ident check,
`query_*` write queries) works the same.

```
webhook_url = "http://127.0.0.1/irc-auth.php"
webhook_secret = "long-random-string"   # sent in the X-Anope-Secret header
webhook_timeout = 5s
webhook_threads = 2                     # applied on MODRELOAD
webhook_verify_tls = yes
#field_deny = "deny"
```

Comment out the `password{}` blocks: the PHP script checks the password.
`engine` is only needed if you keep `query_*` write queries.

### What is sent

| Field | IDENTIFY | SASL with `sasl-userinfo` | SASL without it |
|---|---|---|---|
| `source` | `identify` | `sasl` | `sasl` |
| `module` | `ns_identify` | `ns_sasl_plain` | `ns_sasl_plain` |
| `account`, `password` | ✓ | ✓ | ✓ |
| `ip`, `uid` | ✓ | ✓ | ✓ |
| `nick` | ✓ | nick sent before registration (hint) | null |
| `ident` | ✓ | ✓ (probable ident) | null |
| `realname` | ✓ | ✓ | null |
| `webirc`, `tls` | ✓ | ✓ (1.0 of the module: `webirc` only) | null |
| `certfp` | ✓ (empty if none) | ✓ (from the standard SASL `S` message) | ✓ |
| `host`, `server` | ✓ | null | null |

`null` means unknown. During SASL the client is not on the network yet, so
there is no host or server.

### Expected answer

| Answer | Meaning |
|---|---|
| `200` + `{"email": "...", "irc": "true", ...}` | password correct; each field is read like an SQL column |
| `200` + `[{...}, {...}]` | several rows (the first one whose `password{}` check passes wins) |
| `404`, or `200` + `null` / `[]` | unknown account or wrong password (same answer for both) |
| `{"deny": "message", ...}` | password correct but login refused; the message is sent by NickServ (`"deny": true` sends `msg_denied`) |
| any other status, invalid JSON, timeout | error: logged, `msg_error` is sent, the login fails |

JSON `true`/`false` become `"true"`/`"false"`, numbers become their text,
`null` makes the column "missing".

Never return account data when the password is wrong: the `require{}`
blocks are only meant to run after a correct password.

Keep ident-based rules in Anope's `require{}` blocks rather than in PHP:
Anope checks the ident again when the user arrives on the network, which
the script cannot do.

Security: the password travels in the request. Use `http://127.0.0.1` or
HTTPS, keep the secret, and restrict the script to the services IP (the
example does all three).

### Login keys

Instead of the real password, a client can send a **key** generated by the
website, with SASL PLAIN (account + key) or `/msg NickServ IDENTIFY <account>
<key>`. Typical use: a member logged in on the website opens the webchat,
which logs in with a key and never sees the password. Nothing changes in
Anope: the key reaches the PHP script in the `password` field.

Format: `tk1.<expiry>.<nonce>.<HMAC-SHA256>`, signed with a secret that never
leaves the web server, on the lowercase account name, the expiry and the
nonce.

| Key | Result |
|---|---|
| valid, not expired, first use | accepted (then the `require{}` blocks apply as usual) |
| already used | refused (single use, table `irc_tokens_used`) |
| expired, or valid for more than 1 hour | refused |
| signed for another account, or altered | refused |

Setup:

1. create the table with `irc_tokens.sql` and give the MySQL user of
   `irc-auth.php` `SELECT, INSERT, DELETE` on it;
2. set `IRC_TOKEN_SECRET` in `irc-token-lib.php` (long and random:
   `php -r 'echo bin2hex(random_bytes(32)), "\n";'`);
3. on the website, for a logged-in member:

```php
require 'irc-token-lib.php';
$key = irc_token_make($member_name);      // valid 120 s by default
// hand $key to the webchat as its SASL password
```

Keep `cache_password = no`: otherwise Anope would store the key as the
account's local password, and it would keep working as a password after it
expires.

## Access conditions (`require`)

Each `require` block tests one column of the SQL result. The first one that
fails refuses the login and sends its `message` (or `msg_denied`). They are
only evaluated after a correct password, so nothing about an account is
revealed to someone who does not own it.

Possible exemptions in a block:

| Option | Effect |
|---|---|
| `except_ident = "o-*"` | exempts idents matching the mask (several masks separated by spaces) |
| `except_webirc = yes` | exempts clients connecting through a WEBIRC gateway |
| `except_sasl = ident` | the exemptions above also apply to SASL (default as soon as there is an exemption) |
| `except_sasl = no` | with SASL, the condition applies with no exemption at all |

`except_sasl = yes` (exempting SASL altogether) no longer exists: the module
refuses to load if it finds this value.

Example for the `irc` column:

```
require
{
	field = "irc"
	equals = "true"
	except_ident = "o-*"
	#except_webirc = yes
	except_sasl = ident
	message = "Your account does not have IRC access."
}
```

## SASL behaviour

For an account with `irc = false`:

| Login | With `sasl-userinfo` | Without `sasl-userinfo` |
|---|---|---|
| ident `o-*` | logged in | logged in |
| through WEBIRC, `except_webirc = yes` | logged in | logged in |
| any other ident | **"SASL authentication failed"** | "SASL authentication successful", then the account is removed on arrival: no `+r`, no vhost, no autojoin, and the message is sent |
| IDENTIFY, ident `o-*` | logged in | logged in |
| IDENTIFY, any other ident | refused with the message | refused with the message |

With `sasl-userinfo`, the ident is checked a second time when the user
arrives on the network. If identd changed the ident in the meantime, or
UnrealIRCd added a `~`, the user loses the account at that point.

When SASL fails, the user is not on the network yet: NickServ cannot send
them a message, their client only shows the failure.

## Tips

- Set `debug = yes` while testing: every decision is explained in Anope's
  log (password, condition, ident, SASL, WEBIRC…).
- The `disable_reason`, `disable_email_reason`, `password_hash` and
  `password_field` options from `sql_authentication` are still accepted.
- If your database stores names with a different case than Anope
  ("Alice" / "alice"), make comparisons case-insensitive in the write
  queries: `LOWER(username) = LOWER(@a@)`.
