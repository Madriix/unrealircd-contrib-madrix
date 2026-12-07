# Network Stats (UnrealIRCd webpanel plugin)

A "Statistics" page in the main menu (Users > Statistics), with four tabs. Read only: the plugin never changes anything on the IRC server.

## Activity

- Curves of users, channels and IRC operators over **24 hours**, **7 days** and **30 days**, with the peak marked.
- Peaks at the top of the page: today, 7 days, 30 days and ever, with their time.
- A snapshot is taken every 5 minutes and stored in SQL (needs the **SQLDB** plugin). Services are not counted as users.

## Channels

- All channels: users now (services not counted), average over 24 h and over the week before, trend, 7-day peak, modes, topic.
  Click a column to sort.
- **Growing** and **Emptying**: channels with a change of 15 % or more (last 24 h compared with days 2 to 8).
- **Abandoned**: registered channels (+r) with only services inside, channels with one user or less,
  and channels that disappeared in the last 30 days.

Channels registered with ChanServ that do not exist on the network cannot be listed:
Anope's JSON-RPC does not give the list of registered channels.

## Map

- World map of the users online now, by country (UnrealIRCd GeoIP), with the list of countries.
- With the **User History** plugin installed with SQL: also the distinct IPs that connected in the last 24 hours.

## Clients

- How users connect: web (websocket), WEBIRC gateway or direct IRC client; TLS or not; TLS versions and ciphers.
- Logged in, away, IRC operators, low reputation; users per server and per port.
- Security groups, ident prefixes (often the website or gateway used) and networks (ASN).

Client versions (CTCP VERSION) are not available: UnrealIRCd does not keep them and they are not in its JSON-RPC.

## Collecting

Snapshots are taken every 5 minutes while someone uses the panel, and each time the page is opened.
So that the curves have no holes, add the cron job shown at the bottom of the page:

```
*/5 * * * * curl -fsS 'https://your.panel/plugins/network_stats/collect.php?key=TOKEN' >/dev/null
```

Kept: snapshots 400 days, channel sizes 90 days (tables `<prefix>ns_snapshots` and `<prefix>ns_channels`).

## Installation

1. Copy the `network_stats/` folder into the panel's `plugins/` directory.
2. Add `network_stats` to the list of active plugins.
3. Give the "Can view Network Stats" permission to the roles that need it. Super-Admin roles have it automatically.
4. Add the cron job.

No external library or CDN: the charts are drawn in SVG by the plugin. The world map shapes come from
[jsvectormap](https://github.com/themustafaomar/jsvectormap) (MIT License, Copyright (c) 2020 Mustafa Omar), in `world.js`.
