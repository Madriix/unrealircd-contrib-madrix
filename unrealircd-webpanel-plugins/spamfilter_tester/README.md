# Spamfilter Tester (UnrealIRCd webpanel plugin)

A read-only page (Tools > Spamfilter Tester) to avoid blocking users by mistake.
It never adds, changes or removes anything on the IRC server.

## Test a text

Paste one or more messages, one per line, or a user (nick, ident, host, realname), and choose where the text is used
(channel message, private message, quit, away, topic, user mask...). The page shows which existing spamfilters
it triggers, with their ID, action, reason and hit count. It also shows:

- filters that match the text but on other targets;
- filters that match but would not be applied because the user is logged in and the action is `soft-...`.

## Try a new filter

Enter a pattern (regex or simple) and its targets. Before you add it, the page checks:

- **errors**: the regex compiles;
- **common mistakes**: a simple pattern without `*`, a regex that matches every text, a leading or trailing `.*`,
  `\w` or `\b` with accented letters, nested repetition;
- **speed** on long or tricky texts. UnrealIRCd warns above 250 ms and removes the filter above 500 ms by default;
- **your own examples**: "should be caught" and "should NOT be caught";
- **about 50 normal chat lines** in French and English, to spot false positives;
- **for the user (u) target**: the users online now and, if the User History plugin is installed with SQL,
  the last 20,000 archived connections;
- **for message targets**: recent spam caught by the current filters (from the User History archive),
  to see what your filter would also catch;
- **similar existing filters**.

It also gives the `/SPAMFILTER add` command to copy.

## From the Spamfilter page

The panel's Spamfilter page gets a **Test** button next to each mask. It opens the tester with that filter
(pattern, match type and targets) and runs all the checks above right away.

## How matching works

The page reproduces UnrealIRCd 6 (`src/match.c` and `src/modules/tkl.c`):

- `simple`: wildcards on the whole text, case-insensitive. `?` is one byte, and `_` also matches a space;
- `regex`: PCRE2, case-insensitive, UTF-8 without Unicode properties (`set::spamfilter::utf8`, on by default).
  So `\w` and `\b` only know unaccented letters;
- colors and other control codes are removed before matching, except for the `u` target.

Not checked: `except` rules, ban exceptions (ELINE), IRCOps (always exempt) and the "confusables" input conversion.

## Installation

1. Copy the `spamfilter_tester/` folder into the panel's `plugins/` directory.
2. Add `spamfilter_tester` to the list of active plugins.
3. Give the "Can use the Spamfilter Tester" permission to the roles that need it. Super-Admin roles have it automatically.
