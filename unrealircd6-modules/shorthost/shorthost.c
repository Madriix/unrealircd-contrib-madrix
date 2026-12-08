/*
 * shorthost.c - Voila / Wanadoo-style short cloaks
 *
 *   nick!ident@12546987456321.fr
 *
 * Cloaking module for UnrealIRCd 6.x (written for 6.2.8).
 * It REPLACES cloak_sha256: only one cloak module can be loaded.
 *
 * The host is derived from the client's IP + set::cloak-keys (SHA256),
 * reduced to SHORTHOST_DIGITS decimal digits. Same IP + same keys
 * = same host, on every server of the network.
 *
 * Installation:
 *   cp shorthost.c ~/unrealircd-6.2.8/src/modules/third/
 *   cd ~/unrealircd-6.2.8 && make && make install
 *
 * unrealircd.conf:
 *   blacklist-module cloak_sha256;
 *   loadmodule "third/shorthost";
 *   set { cloak-keys { "long random key 1"; "key2..."; "key3..."; } }
 */

#include "unrealircd.h"
#include <openssl/evp.h>
#include <arpa/inet.h>

/* ---- Settings ---- */
#define SHORTHOST_DIGITS 14      /* number of digits (max 18) */
#define SHORTHOST_SUFFIX "com"   /* suffix when there is no usable reverse DNS */
#define SHORTHOST_USE_TLD 1      /* 1 = keep the real host's extension (.de, .com, .be...) */
#define SHORTHOST_MINKEYLEN 16   /* minimum length of each key */
#define SHORTHOST_IPV6_PREFIX 64       /* IPv6: only this many leading bits are hashed (0-128) */
#define SHORTHOST_WEBIRC_KEEP ".ip*.cloud-*.irccity.com"
                       /* WEBIRC: if the end of the gateway's host matches this pattern,
                        * keep that part after the number. '*' matches anything except a dot.
                        * galaxy-193.27.21.9.ip3f7d9a80.cloud-b20024.irccity.com
                        *   -> 11840102762668.ip3f7d9a80.cloud-b20024.irccity.com
                        * No match -> normal format. "" = same as everyone. */

ModuleHeader MOD_HEADER = {
	"third/shorthost",
	"1.7",
	"Short numeric Voila/Wanadoo-style cloak (e.g. 12546987456321.fr)",
	"Madrix",
	"unrealircd-6",
};

static char *cloak_keys = NULL;
static char cloak_checksum[65];
static int keys_seen = 0;

const char *shorthost_hidehost(Client *client, const char *host);
const char *shorthost_csum(void);
int shorthost_config_test(ConfigFile *cf, ConfigEntry *ce, int type, int *errs);
int shorthost_config_posttest(int *errs);
int shorthost_config_run(ConfigFile *cf, ConfigEntry *ce, int type);

static void sha256_raw(const char *data, size_t len, unsigned char out[32])
{
	unsigned int outlen = 0;
	EVP_Digest(data, len, out, &outlen, EVP_sha256(), NULL);
}

MOD_TEST()
{
	if (!CallbackAddConstString(modinfo->handle, CALLBACKTYPE_CLOAK_KEY_CHECKSUM, shorthost_csum))
	{
		config_error("shorthost: could not install the checksum callback. "
		             "Is another cloak module loaded? (blacklist-module cloak_sha256;)");
		return MOD_FAILED;
	}
	if (!CallbackAddConstString(modinfo->handle, CALLBACKTYPE_CLOAK_EX, shorthost_hidehost))
	{
		config_error("shorthost: could not install the cloak callback. "
		             "Is another cloak module loaded? (blacklist-module cloak_sha256;)");
		return MOD_FAILED;
	}
	HookAdd(modinfo->handle, HOOKTYPE_CONFIGTEST, 0, shorthost_config_test);
	HookAdd(modinfo->handle, HOOKTYPE_CONFIGPOSTTEST, 0, shorthost_config_posttest);
	return MOD_SUCCESS;
}

MOD_INIT()
{
	HookAdd(modinfo->handle, HOOKTYPE_CONFIGRUN, 0, shorthost_config_run);
	return MOD_SUCCESS;
}

MOD_LOAD()
{
	return MOD_SUCCESS;
}

MOD_UNLOAD()
{
	safe_free(cloak_keys);
	return MOD_SUCCESS;
}

/* ---- Config ---- */

int shorthost_config_test(ConfigFile *cf, ConfigEntry *ce, int type, int *errs)
{
	ConfigEntry *cep;
	int errors = 0, n = 0;

	/* set::cloak-method is accepted so existing configs don't break,
	 * but the cloak is always based on the IP. */
	if (type == CONFIG_SET && !strcmp(ce->name, "cloak-method"))
		return 1;

	/* The core hands set::cloak-keys to cloak modules with type CONFIG_CLOAKKEYS */
	if (type != CONFIG_CLOAKKEYS)
		return 0;

	for (cep = ce->items; cep; cep = cep->next)
	{
		n++;
		if (strlen(cep->name) < SHORTHOST_MINKEYLEN)
		{
			config_error("%s:%i: set::cloak-keys: each key must be at least %d characters long",
			             cep->file->filename, cep->line_number, SHORTHOST_MINKEYLEN);
			errors++;
		}
	}
	if (n == 0)
	{
		config_error("%s:%i: set::cloak-keys is empty",
		             ce->file->filename, ce->line_number);
		errors++;
	}

	keys_seen = 1;
	*errs = errors;
	return errors ? -1 : 1;
}

int shorthost_config_posttest(int *errs)
{
	int errors = 0;

	if (!keys_seen)
	{
		config_error("shorthost: set::cloak-keys is missing (use the same keys on every server)");
		errors++;
	}
	keys_seen = 0;
	*errs = errors;
	return errors ? -1 : 1;
}

int shorthost_config_run(ConfigFile *cf, ConfigEntry *ce, int type)
{
	ConfigEntry *cep;
	char buf[1024];
	unsigned char h[32];
	int i;

	if (type == CONFIG_SET && !strcmp(ce->name, "cloak-method"))
		return 1;

	if (type != CONFIG_CLOAKKEYS)
		return 0;

	*buf = '\0';
	for (cep = ce->items; cep; cep = cep->next)
	{
		strlcat(buf, cep->name, sizeof(buf));
		strlcat(buf, ":", sizeof(buf));
	}
	safe_strdup(cloak_keys, buf);

	/* Key checksum: lets the network detect a server with different keys */
	sha256_raw(cloak_keys, strlen(cloak_keys), h);
	for (i = 0; i < 32; i++)
		snprintf(cloak_checksum + i * 2, 3, "%02x", h[i]);

	return 1;
}

/* ---- Cloak ---- */

const char *shorthost_csum(void)
{
	return cloak_checksum;
}

/* Extension of the real host (e.g. "abo.wanadoo.fr" -> "fr", "dsl.telekom.de" -> "de").
 * If the host is an IP or has an unusable extension -> SHORTHOST_SUFFIX. */
static const char *shorthost_suffix(const char *host)
{
	static char tld[16];
	const char *p;
	size_t len, i;

	if (!SHORTHOST_USE_TLD || !host || is_valid_ip(host))
		return SHORTHOST_SUFFIX;

	p = strrchr(host, '.');
	if (!p || !*(p + 1))
		return SHORTHOST_SUFFIX;
	p++;

	len = strlen(p);
	if (len < 2 || len > 10)
		return SHORTHOST_SUFFIX;
	for (i = 0; i < len; i++)
	{
		if (!isalpha((unsigned char)p[i]))
			return SHORTHOST_SUFFIX;
		tld[i] = tolower((unsigned char)p[i]);
	}
	tld[len] = '\0';
	return tld;
}

/* Is this client connected through a WEBIRC gateway?
 * The webirc module stores this in the "webirc" client moddata (0 = no). */
static int shorthost_is_webirc(Client *client)
{
	ModDataInfo *md;

	if (!*SHORTHOST_WEBIRC_KEEP || !client)
		return 0;
	md = findmoddata_byname("webirc", MODDATATYPE_CLIENT);
	if (!md)
		return 0;
	return moddata_client(client, md).l ? 1 : 0;
}

/* IPv6: keep only the first SHORTHOST_IPV6_PREFIX bits (the /64 by default),
 * so every address of the same /64 gets the same cloak and one ban covers it.
 * IPv4 and anything that isn't an IPv6 address is returned unchanged. */
static const char *shorthost_ip_for_hash(const char *ip)
{
	static char out[INET6_ADDRSTRLEN];
	unsigned char a[16];
	int bits = SHORTHOST_IPV6_PREFIX, i;

	if (!ip || !strchr(ip, ':') || inet_pton(AF_INET6, ip, a) != 1)
		return ip;

	for (i = 0; i < 16; i++)
	{
		if (bits >= 8)
			bits -= 8;
		else
		{
			a[i] &= (unsigned char)(0xFF << (8 - bits));
			bits = 0;
		}
	}

	if (!inet_ntop(AF_INET6, a, out, sizeof(out)))
		return ip;
	return out;
}

/* Case-insensitive wildcard match; '*' matches any run of characters except '.' */
static int shorthost_match(const char *mask, const char *str)
{
	if (!*mask)
		return !*str;
	if (*mask == '*')
	{
		for (;;)
		{
			if (shorthost_match(mask + 1, str))
				return 1;
			if (!*str || *str == '.')
				return 0;
			str++;
		}
	}
	if (!*str || tolower((unsigned char)*mask) != tolower((unsigned char)*str))
		return 0;
	return shorthost_match(mask + 1, str + 1);
}

/* WEBIRC: part of the gateway's host matching SHORTHOST_WEBIRC_KEEP
 * (without its leading dot), or NULL if nothing matches. The part before it,
 * which may contain the visitor's IP, is dropped. */
static const char *shorthost_webirc_tail(const char *host)
{
	const char *p, *q;

	if (!*SHORTHOST_WEBIRC_KEEP || !host || is_valid_ip(host))
		return NULL;

	for (p = strchr(host, '.'); p; p = strchr(p + 1, '.'))
	{
		if (!shorthost_match(SHORTHOST_WEBIRC_KEEP, p))
			continue;
		for (q = p + 1; *q; q++)
			if (!isalnum((unsigned char)*q) && *q != '-' && *q != '.')
				return NULL;
		return p + 1;
	}
	return NULL;
}

const char *shorthost_hidehost(Client *client, const char *host)
{
	static char result[HOSTLEN + 1];
	char buf[1536];
	unsigned char h[32];
	unsigned long long n = 0, mod = 1;
	const char *src;
	int i;

	/* The number is always derived from the IP, never from the hostname */
	src = (client && client->ip) ? client->ip : host;
	src = shorthost_ip_for_hash(src);

	for (i = 0; i < SHORTHOST_DIGITS; i++)
		mod *= 10ULL;

	snprintf(buf, sizeof(buf), "%s|%s|%s",
	         cloak_keys ? cloak_keys : "",
	         src ? src : "",
	         cloak_keys ? cloak_keys : "");
	sha256_raw(buf, strlen(buf), h);

	for (i = 0; i < 8; i++)
		n = (n << 8) | h[i];
	n %= mod;

	/* WEBIRC users: keep the gateway's matching part if it fits, else normal format */
	if (shorthost_is_webirc(client))
	{
		const char *tail = shorthost_webirc_tail(host);

		if (tail && SHORTHOST_DIGITS + 1 + strlen(tail) <= HOSTLEN)
		{
			snprintf(result, sizeof(result), "%0*llu.%s", SHORTHOST_DIGITS, n, tail);
			return result;
		}
	}

	snprintf(result, sizeof(result), "%0*llu.%s", SHORTHOST_DIGITS, n, shorthost_suffix(host));
	return result;
}
