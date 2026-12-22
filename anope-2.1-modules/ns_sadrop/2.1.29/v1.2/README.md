# ns_sadrop

An Anope module that lets a Services Operator drop a nickname, or a whole NickServ group, without a confirmation code. It can also ask your website, through a webhook, to ban the member account.

- Version: 1.2.0

## Requirements

- Anope 2.1.20 or later
- libcurl (Debian/Ubuntu: `apt install libcurl4-openssl-dev`)
- For `ban.php`: PHP 8.1 or later with PDO

The module was tested on Anope 2.1.29. On 2.1.20 and 2.2, only compilation was checked.

## Installation

1. Copy `ns_sadrop.cpp` to `modules/third/` in the Anope **source** directory. Keep this exact file name.
2. From the source directory, run:

   ```sh
   cmake build
   make -C build install
   ```

   Do not skip `cmake build`, even when upgrading from an older version of this module: it is what links the module to libcurl.

3. Add the configuration below, then restart Anope.

## Configuration

In `nickserv.conf` or `modules.conf`:

```
module
{
    name = "ns_sadrop"

    webhook_url = "https://example.com/anope/ban.php"
    webhook_secret = "changeme"
    #webhook_timeout = 10s
    #webhook_email = yes
}

command { service = "NickServ"; name = "SADROP"; command = "nickserv/sadrop"; permission = "nickserv/sadrop"; }
```

| Setting | Default | Purpose |
| --- | --- | --- |
| `webhook_url` | none | Address called by `BAN` (`http://` or `https://`). Without it, `BAN` is refused and nothing is dropped. |
| `webhook_secret` | none | Sent as `Authorization: Bearer <secret>`. |
| `webhook_timeout` | `10s` | Maximum duration of the call. |
| `webhook_email` | `no` | Also send the account's email address. |

### Privileges

`nickserv/sadrop` must be in both `commands` and `privs` of the opertype:

```
opertype
{
    name = "Services Administrator"
    commands = "nickserv/sadrop"
    privs = "nickserv/sadrop"
}
```

If the opertype already exists, add these values to its lists instead of creating it again.

The `nickserv/sadrop/oper` privilege also allows dropping another Services Operator's account.

## Usage

```
/msg NickServ SADROP <nickname> [ALL] [BAN [reason]]
```

| Command | Effect |
| --- | --- |
| `SADROP Foo` | Drops the nickname Foo. |
| `SADROP Foo ALL` | Drops the account and all of its nicknames. |
| `SADROP Foo BAN` | Drops the nickname Foo and bans the member account. |
| `SADROP Foo ALL BAN Repeated insults` | Drops the whole group and bans the member account, with a reason. |

- Only the nickname is required.
- The reason may contain spaces. It can only be given with `BAN`.
- `ALL` goes before `BAN`. After `BAN`, it is part of the reason.
- If the dropped nickname is the last one of its group, the account is dropped too.
- The ban always targets the account, even if the operator gives a secondary nickname.

### Operator feedback

The drop happens first. The webhook is then called in the background, without blocking services, and the operator gets the result:

```
Ban confirmed: member account Foo has been banned (HTTP 200).
Ban not confirmed for member account Foo: HTTP 500. The drop itself was done.
```

A failed call is not retried. The request data is written to the Anope logs, including the email address if `webhook_email` is enabled, so that the member can be banned manually.

## Webhook

The module sends a `POST` request with a JSON body:

```json
{
  "event": "ban",
  "account": "Foo",
  "reason": "Repeated insults",
  "email": "foo@example.com",
  "nicknames": ["Foo_", "Foo"],
  "account_deleted": true,
  "operator": "Admin",
  "timestamp": 1797904711
}
```

| Field | Content |
| --- | --- |
| `event` | Always `ban`. |
| `account` | NickServ account name before the drop. |
| `reason` | The reason, or an empty string if none was given. |
| `email` | The account's email address. Only present with `webhook_email = yes`. |
| `nicknames` | Dropped nicknames. |
| `account_deleted` | `false` if the account still has nicknames. |
| `operator` | The operator's nickname. |
| `timestamp` | Request time (Unix timestamp, in seconds). |

The webhook must:

1. Check the `Authorization` header. Otherwise, anyone who knows the address could ban members.
2. Find the member and ban them.
3. Answer with a 2xx status **only once the ban is done**, and with an error status otherwise.

Redirects are not followed, and the response body is ignored: only the HTTP status matters.

## Example webhook: ban.php

1. Edit the settings at the top of the file:
   - `SECRET`: a long random value, for example from `openssl rand -hex 32`. Use the same value for `webhook_secret`.
   - `DB_DSN`, `DB_USER`, `DB_PASS`: your database access.
   - `SQL_FIND`, `SQL_BAN`: the `members` table and its columns are examples. Replace them with your own.
2. If your table has no ban columns yet, add them:

   ```sql
   ALTER TABLE members
     ADD banned TINYINT(1) NOT NULL DEFAULT 0,
     ADD ban_reason VARCHAR(500) NULL,
     ADD banned_by VARCHAR(64) NULL,
     ADD banned_at DATETIME NULL;
   ```

3. Upload the file and set its address as `webhook_url`.
4. Make your website refuse members with `banned = 1`, both at login and for members who are already logged in. The script only records the ban.

The script expects the website username to be the same as the NickServ account name.

| Status | Meaning |
| --- | --- |
| 200 | Member banned. If they already were, the reason, operator and date are updated. |
| 400 | Invalid request |
| 401 | The secret is wrong or missing |
| 404 | No member with this name |
| 405 | The request is not a `POST` |
| 409 | Several members match, nobody was banned |
| 500 | Secret not configured, or database error (see the PHP log) |

### Testing without Anope

Use a test account, because this really bans the member:

```sh
curl -i -X POST https://example.com/anope/ban.php \
  -H "Authorization: Bearer changeme" \
  -H "Content-Type: application/json" \
  -d '{"event":"ban","account":"TestAccount","reason":"Test","nicknames":["TestAccount"],"account_deleted":true,"operator":"Admin","timestamp":1797904711}'
```

## Troubleshooting

If the module does not load, `/msg OperServ MODLOAD ns_sadrop` shows the error.

| Message | Likely cause |
| --- | --- |
| `undefined symbol: curl_...` | `cmake build` was not run before `make`. Run it, then build and install again. |
| `Could NOT find CURL` | The libcurl development package is not installed. |
| `its service nickserv/sadrop was not found` | The module is not loaded. |
| `No valid webhook_url is configured...` | `webhook_url` is missing or does not start with `http://` or `https://`. |
| `HTTP 401` | The secrets do not match, or Apache drops the header (see below). |
| `HTTP 301` or `HTTP 302` | The address redirects. Use the final address. |
| `Timeout was reached` | The website is too slow. The ban may still have been done: check on the website. |
| Certificate error | Invalid or self-signed HTTPS certificate. |

If the secret is correct but you still get a 401, add this to `.htaccess`:

```
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
```
