/*
 * favoris_tag.c - UnrealIRCd 6 module (tested on 6.2.8)
 *
 * Adds the user mode +F.
 * When a user who is logged in to an account has +F, every private
 * message they receive from an account listed in their favorites
 * (SQL table hirc_favoris) carries the tag:
 *
 *     @discussionner/favori=<sender_account>
 *
 * Example of a line received by the client:
 *   @discussionner/favori=Themis;time=... :Themis!u@h PRIVMSG Ubertino :hello
 *
 * How the table is used:
 *   my_account      = account of the user who RECEIVES the message (the one with +F)
 *   contact_account = account of the sender
 *
 * Notes:
 *  - Applies to private PRIVMSG, NOTICE and TAGMSG (not channel messages).
 *  - No message is ever blocked, the module only adds the tag.
 *  - The client must enable the IRCv3 "message-tags" capability
 *    (otherwise UnrealIRCd does not send it any tags).
 *  - +F can only be set while logged in to an account.
 *
 * Configuration (unrealircd.conf):
 *
 *   loadmodule "third/favoris_tag";
 *   favoris-tag {
 *       host     "127.0.0.1";
 *       port     3306;
 *       user     "hirc";
 *       password "secret";
 *       database "hirc";
 *       table    "hirc_favoris";   // optional (default: hirc_favoris)
 *       refresh  300;              // optional, in seconds (default: 300, minimum: 10)
 *   };
 *
 * If the database is down: the last loaded list keeps being used
 * (even after a /rehash), each failed attempt freezes the IRCd for at most
 * 1 second (2 if the existing connection has to be re-established), and no
 * new attempt is made for 60 seconds after a failure.
 *
 * Instant reload from the website (UnrealIRCd JSON-RPC):
 *   method "favoris.reload" (no parameters), to be called after each
 *   favorite is added or removed. See README.md.
 *
 * Build (from the UnrealIRCd source directory, NOT as root):
 *   cp favoris_tag.c src/modules/third/
 *   make -j4
 *   make install
 *   The MariaDB/MySQL flags are read automatically from the
 *   "compile-flags" line below: a regular "make" is enough.
 */

/*** <<<MODULE MANAGER START>>>
module
{
	documentation "Adds the discussionner/favori tag to private messages from favorites (SQL table)";
	troubleshooting "Check the favoris-tag { } block and access to the SQL database";
	min-unrealircd-version "6.2.8";
	max-unrealircd-version "6.*";
	compile-flags "$(mariadb_config --cflags 2>/dev/null || mysql_config --cflags) $(mariadb_config --libs 2>/dev/null || mysql_config --libs)";
	post-install-text {
		"Add loadmodule \"third/favoris_tag\"; and a favoris-tag { } block to unrealircd.conf";
	}
}
*** <<<MODULE MANAGER END>>>
*/

/* mysql.h must be included BEFORE unrealircd.h (conflict with ctype.h),
 * and its list_* functions are renamed (conflict with UnrealIRCd's list.h). */
#define list_add     fav_sql_list_add
#define list_delete  fav_sql_list_delete
#define list_cons    fav_sql_list_cons
#define list_reverse fav_sql_list_reverse
#define list_free    fav_sql_list_free
#define list_length  fav_sql_list_length
#define list_walk    fav_sql_list_walk
#include <mysql.h>
#undef list_add
#undef list_delete
#undef list_cons
#undef list_reverse
#undef list_free
#undef list_length
#undef list_walk

#include "unrealircd.h"

/* ---- Settings you can change ---------------------------------------- */
#define FAV_UMODE_CHAR      'F'              /* user mode letter */
#define FAV_TAG_NAME        "discussionner/favori"    /* name of the tag added to messages */
#define FAV_BLOCK_CONF      "favoris-tag"    /* name of the configuration block */
#define FAV_RPC_METHOD      "favoris.reload" /* JSON-RPC reload method */
#define FAV_SQL_TIMEOUT     1                /* max wait (s) for a database that does not respond */
#define FAV_PAUSE_ON_ERROR  60               /* after an SQL failure: no new attempt during this delay (s) */
#define FAV_MIN_RELOAD_UMODE 10              /* min delay (s) between 2 reloads triggered by +F */
/* -------------------------------------------------------------------- */

#define FAV_HASH_SIZE       8192

ModuleHeader MOD_HEADER = {
	"third/favoris_tag",
	"1.2",
	"User mode +F: " FAV_TAG_NAME " tag on private messages from SQL favorites",
	"Madrix",
	"unrealircd-6",
};

/* Configuration */
static struct {
	char *host;
	int port;
	char *user;
	char *password;
	char *database;
	char *table;
	int refresh;
} cfg;

/* Favorites cache: hash table of "owner\ncontact" (lowercase) */
typedef struct FavEntry FavEntry;
struct FavEntry {
	FavEntry *next;
	char key[1]; /* variable size */
};

static FavEntry **fav_cache = NULL;
static time_t fav_last_load = 0;
static int fav_cache_count = 0;
static long fav_fail_until = 0;   /* "circuit breaker": no new SQL attempt before this time */
static MYSQL *fav_db = NULL;
static int fav_conf_found = 0;

long UMODE_FAVORIS = 0L;

/* Current message: set right before the message tags are created */
static Client *fav_pending_sender = NULL;
static char fav_pending_account[128];

/* Prototypes */
EVENT(fav_refresh_event);
int fav_config_test(ConfigFile *cf, ConfigEntry *ce, int type, int *errs);
int fav_config_posttest(int *errs);
int fav_config_run(ConfigFile *cf, ConfigEntry *ce, int type);
int fav_can_send_to_user(Client *client, Client *target, const char **text, const char **errmsg, SendType sendtype, ClientContext *clictx);
void fav_new_message(Client *sender, MessageTag *recv_mtags, MessageTag **mtag_list, const char *signature);
int fav_umode_change(Client *client, long setflags, long newflags);
int fav_umode_allowed(Client *client, int what);
int fav_mtag_is_ok(Client *client, const char *name, const char *value);
RPC_CALL_FUNC(fav_rpc_reload);
static int fav_reload(void);
static void fav_cache_free(FavEntry **cache);
static void fav_cache_persist_free(ModData *m);

/* ==================================================================== */
/*  Helpers                                                             */
/* ==================================================================== */

static unsigned int fav_hash(const char *s)
{
	unsigned int h = 2166136261u; /* FNV-1a */
	for (; *s; s++)
	{
		h ^= (unsigned char)tolower((unsigned char)*s);
		h *= 16777619u;
	}
	return h % FAV_HASH_SIZE;
}

static void fav_make_key(char *buf, size_t len, const char *owner, const char *contact)
{
	char *p;
	snprintf(buf, len, "%s\n%s", owner, contact);
	for (p = buf; *p; p++)
		*p = tolower((unsigned char)*p);
}

static int fav_is_favori(const char *owner, const char *contact)
{
	char key[256];
	FavEntry *e;

	if (!fav_cache)
		return 0;
	fav_make_key(key, sizeof(key), owner, contact);
	for (e = fav_cache[fav_hash(key)]; e; e = e->next)
		if (!strcmp(e->key, key))
			return 1;
	return 0;
}

static void fav_cache_free(FavEntry **cache)
{
	int i;
	FavEntry *e, *next;

	if (!cache)
		return;
	for (i = 0; i < FAV_HASH_SIZE; i++)
	{
		for (e = cache[i]; e; e = next)
		{
			next = e->next;
			safe_free(e);
		}
	}
	safe_free(cache);
}

static void fav_cache_persist_free(ModData *m)
{
	fav_cache_free((FavEntry **)m->ptr);
	m->ptr = NULL;
}

/* Table name: letters, digits and _ only (prevents SQL injection) */
static int fav_valid_table_name(const char *s)
{
	if (!s || !*s || strlen(s) > 64)
		return 0;
	for (; *s; s++)
		if (!isalnum((unsigned char)*s) && (*s != '_'))
			return 0;
	return 1;
}

/* ==================================================================== */
/*  Database                                                            */
/* ==================================================================== */

static int fav_db_connect(void)
{
	unsigned int timeout = FAV_SQL_TIMEOUT;

	if (fav_db && (mysql_ping(fav_db) == 0))
		return 1;

	if (fav_db)
	{
		mysql_close(fav_db);
		fav_db = NULL;
	}

	fav_db = mysql_init(NULL);
	if (!fav_db)
		return 0;

	/* Short timeouts: the IRCd waits while the query runs */
	mysql_options(fav_db, MYSQL_OPT_CONNECT_TIMEOUT, &timeout);
	mysql_options(fav_db, MYSQL_OPT_READ_TIMEOUT, &timeout);
	mysql_options(fav_db, MYSQL_OPT_WRITE_TIMEOUT, &timeout);

	if (!mysql_real_connect(fav_db, cfg.host, cfg.user, cfg.password, cfg.database, cfg.port, NULL, 0))
	{
		unreal_log(ULOG_ERROR, "favoris_tag", "FAVORIS_TAG_SQL_CONNECT", NULL,
		           "[favoris_tag] Could not connect to SQL server: $error",
		           log_data_string("error", mysql_error(fav_db)));
		mysql_close(fav_db);
		fav_db = NULL;
		return 0;
	}
	mysql_set_character_set(fav_db, "utf8mb4");
	return 1;
}

/* Reloads the whole table into memory. On failure, the previous cache is kept.
 * Returns: 1 = reloaded, 0 = SQL failure, -1 = not attempted (pause after a recent failure).
 */
static int fav_reload_sql(void);
static int fav_reload(void)
{
	int ret;

	/* Circuit breaker: after a failure, leave the database alone for FAV_PAUSE_ON_ERROR
	 * seconds, whatever triggered the request (timer, +F or website).
	 * Each failed attempt can freeze the IRCd for up to FAV_SQL_TIMEOUT second(s).
	 */
	if (TStime() < fav_fail_until)
		return -1;

	ret = fav_reload_sql();
	if (ret)
		fav_fail_until = 0;
	else
		fav_fail_until = TStime() + FAV_PAUSE_ON_ERROR;
	return ret;
}

static int fav_reload_sql(void)
{
	char query[256];
	MYSQL_RES *res;
	MYSQL_ROW row;
	FavEntry **newcache;
	int count = 0;

	fav_last_load = TStime();

	if (!fav_db_connect())
		return 0;

	snprintf(query, sizeof(query),
	         "SELECT my_account, contact_account FROM `%s` "
	         "WHERE my_account <> '' AND contact_account <> ''", cfg.table);

	if (mysql_query(fav_db, query) || !(res = mysql_store_result(fav_db)))
	{
		unreal_log(ULOG_ERROR, "favoris_tag", "FAVORIS_TAG_SQL_QUERY", NULL,
		           "[favoris_tag] SQL error: $error",
		           log_data_string("error", mysql_error(fav_db)));
		return 0;
	}

	newcache = safe_alloc(sizeof(FavEntry *) * FAV_HASH_SIZE);

	while ((row = mysql_fetch_row(res)))
	{
		char key[256];
		unsigned int h;
		FavEntry *e;
		size_t keylen;

		if (!row[0] || !row[1])
			continue;
		fav_make_key(key, sizeof(key), row[0], row[1]);
		h = fav_hash(key);

		/* skip duplicates */
		for (e = newcache[h]; e; e = e->next)
			if (!strcmp(e->key, key))
				break;
		if (e)
			continue;

		keylen = strlen(key);
		e = safe_alloc(sizeof(FavEntry) + keylen);
		memcpy(e->key, key, keylen + 1);
		e->next = newcache[h];
		newcache[h] = e;
		count++;
	}
	mysql_free_result(res);

	fav_cache_free(fav_cache);
	fav_cache = newcache;
	fav_cache_count = count;
	return 1;
}

EVENT(fav_refresh_event)
{
	fav_reload();
}

/* JSON-RPC "favoris.reload": reloads the table immediately.
 * Response: {"reloaded": true, "count": <number of favorites in memory>}
 */
RPC_CALL_FUNC(fav_rpc_reload)
{
	json_t *result;

	int ret = fav_reload();

	if (ret == -1)
	{
		rpc_error(client, request, JSON_RPC_ERROR_INTERNAL_ERROR,
		          "SQL database unavailable (recent failure), will retry automatically soon");
		return;
	}
	if (ret == 0)
	{
		rpc_error(client, request, JSON_RPC_ERROR_INTERNAL_ERROR,
		          "Could not reload favorites (SQL error, see the IRCd logs)");
		return;
	}

	result = json_object();
	json_object_set_new(result, "reloaded", json_true());
	json_object_set_new(result, "count", json_integer(fav_cache_count));
	rpc_response(client, request, result);
	json_decref(result);
}

/* ==================================================================== */
/*  Module                                                              */
/* ==================================================================== */

MOD_TEST()
{
	fav_conf_found = 0;
	HookAdd(modinfo->handle, HOOKTYPE_CONFIGTEST, 0, fav_config_test);
	HookAdd(modinfo->handle, HOOKTYPE_CONFIGPOSTTEST, 0, fav_config_posttest);
	return MOD_SUCCESS;
}

MOD_INIT()
{
	MessageTagHandlerInfo mtag;
	RPCHandlerInfo r;

	memset(&cfg, 0, sizeof(cfg));
	safe_strdup(cfg.host, "127.0.0.1");
	cfg.port = 3306;
	safe_strdup(cfg.table, "hirc_favoris");
	cfg.refresh = 300;

	/* Restore the favorites list kept across a /rehash */
	LoadPersistentPointer(modinfo, fav_cache, fav_cache_persist_free);
	LoadPersistentInt(modinfo, fav_cache_count);
	LoadPersistentLong(modinfo, fav_fail_until);

	if (!UmodeAdd(modinfo->handle, FAV_UMODE_CHAR, UMODE_GLOBAL, 0, fav_umode_allowed, &UMODE_FAVORIS))
	{
		config_error("[favoris_tag] Could not add user mode +%c (already in use?)", FAV_UMODE_CHAR);
		return MOD_FAILED;
	}

	/* The tag is only sent to clients that enabled "message-tags" */
	memset(&mtag, 0, sizeof(mtag));
	mtag.name = FAV_TAG_NAME;
	mtag.is_ok = fav_mtag_is_ok;
	mtag.flags = MTAG_HANDLER_FLAGS_NO_CAP_NEEDED;
	MessageTagHandlerAdd(modinfo->handle, &mtag);

	/* JSON-RPC method called by the website after favorites are changed */
	memset(&r, 0, sizeof(r));
	r.method = FAV_RPC_METHOD;
	r.loglevel = ULOG_DEBUG;
	r.call = fav_rpc_reload;
	if (!RPCHandlerAdd(modinfo->handle, &r))
	{
		config_error("[favoris_tag] Could not register JSON-RPC method %s", FAV_RPC_METHOD);
		return MOD_FAILED;
	}

	HookAdd(modinfo->handle, HOOKTYPE_CONFIGRUN, 0, fav_config_run);
	/* very high priority = called LAST, after other modules may have blocked the message */
	HookAdd(modinfo->handle, HOOKTYPE_CAN_SEND_TO_USER, 999999999, fav_can_send_to_user);
	HookAddVoid(modinfo->handle, HOOKTYPE_NEW_MESSAGE, 0, fav_new_message);
	HookAdd(modinfo->handle, HOOKTYPE_UMODE_CHANGE, 0, fav_umode_change);
	return MOD_SUCCESS;
}

MOD_LOAD()
{
	if (fav_reload() != 1)
		config_warn("[favoris_tag] Initial load of favorites failed, retrying in %d seconds", cfg.refresh);
	EventAdd(modinfo->handle, "favoris_tag_refresh", fav_refresh_event, NULL, (long)cfg.refresh * 1000, 0);
	return MOD_SUCCESS;
}

MOD_UNLOAD()
{
	/* The list is kept for the next load (/rehash).
	 * If the module is removed for good, UnrealIRCd calls fav_cache_persist_free(). */
	SavePersistentPointer(modinfo, fav_cache);
	SavePersistentInt(modinfo, fav_cache_count);
	SavePersistentLong(modinfo, fav_fail_until);
	fav_pending_sender = NULL;
	if (fav_db)
	{
		mysql_close(fav_db);
		fav_db = NULL;
	}
	safe_free(cfg.host);
	safe_free(cfg.user);
	safe_free(cfg.password);
	safe_free(cfg.database);
	safe_free(cfg.table);
	return MOD_SUCCESS;
}

/* ==================================================================== */
/*  Configuration                                                       */
/* ==================================================================== */

int fav_config_test(ConfigFile *cf, ConfigEntry *ce, int type, int *errs)
{
	ConfigEntry *cep;
	int errors = 0;
	int has_user = 0, has_db = 0;

	if (type != CONFIG_MAIN)
		return 0;
	if (!ce || !ce->name || strcmp(ce->name, FAV_BLOCK_CONF))
		return 0;

	fav_conf_found = 1;

	for (cep = ce->items; cep; cep = cep->next)
	{
		if (!cep->value)
		{
			config_error("%s:%i: %s::%s has no value", cep->file->filename, cep->line_number, FAV_BLOCK_CONF, cep->name);
			errors++;
			continue;
		}
		if (!strcmp(cep->name, "host") || !strcmp(cep->name, "password"))
			;
		else if (!strcmp(cep->name, "user"))
			has_user = 1;
		else if (!strcmp(cep->name, "database"))
			has_db = 1;
		else if (!strcmp(cep->name, "port"))
		{
			int p = atoi(cep->value);
			if ((p < 1) || (p > 65535))
			{
				config_error("%s:%i: invalid %s::port", cep->file->filename, cep->line_number, FAV_BLOCK_CONF);
				errors++;
			}
		}
		else if (!strcmp(cep->name, "table"))
		{
			if (!fav_valid_table_name(cep->value))
			{
				config_error("%s:%i: %s::table: only letters, digits and _ are allowed",
				             cep->file->filename, cep->line_number, FAV_BLOCK_CONF);
				errors++;
			}
		}
		else if (!strcmp(cep->name, "refresh"))
		{
			if (atoi(cep->value) < 10)
			{
				config_error("%s:%i: %s::refresh must be at least 10 seconds",
				             cep->file->filename, cep->line_number, FAV_BLOCK_CONF);
				errors++;
			}
		}
		else
		{
			config_error("%s:%i: unknown option %s::%s", cep->file->filename, cep->line_number, FAV_BLOCK_CONF, cep->name);
			errors++;
		}
	}

	if (!has_user || !has_db)
	{
		config_error("%s:%i: the %s block must contain at least 'user' and 'database'",
		             ce->file->filename, ce->line_number, FAV_BLOCK_CONF);
		errors++;
	}

	*errs = errors;
	return errors ? -1 : 1;
}

int fav_config_posttest(int *errs)
{
	if (!fav_conf_found)
	{
		config_error("[favoris_tag] The %s { } block is missing from the configuration", FAV_BLOCK_CONF);
		*errs = 1;
		return -1;
	}
	return 1;
}

int fav_config_run(ConfigFile *cf, ConfigEntry *ce, int type)
{
	ConfigEntry *cep;

	if (type != CONFIG_MAIN)
		return 0;
	if (!ce || !ce->name || strcmp(ce->name, FAV_BLOCK_CONF))
		return 0;

	for (cep = ce->items; cep; cep = cep->next)
	{
		if (!cep->value)
			continue;
		if (!strcmp(cep->name, "host"))
			safe_strdup(cfg.host, cep->value);
		else if (!strcmp(cep->name, "port"))
			cfg.port = atoi(cep->value);
		else if (!strcmp(cep->name, "user"))
			safe_strdup(cfg.user, cep->value);
		else if (!strcmp(cep->name, "password"))
			safe_strdup(cfg.password, cep->value);
		else if (!strcmp(cep->name, "database"))
			safe_strdup(cfg.database, cep->value);
		else if (!strcmp(cep->name, "table"))
			safe_strdup(cfg.table, cep->value);
		else if (!strcmp(cep->name, "refresh"))
			cfg.refresh = atoi(cep->value);
	}
	return 1;
}

/* ==================================================================== */
/*  User mode +F                                                        */
/* ==================================================================== */

/* +F only when logged in to an account; it can always be removed */
int fav_umode_allowed(Client *client, int what)
{
	if (!MyUser(client))
		return 1;
	if (what == MODE_DEL)
		return 1;
	if (!IsLoggedIn(client))
	{
		sendnotice(client, "*** User mode +%c requires you to be logged in to an account.", FAV_UMODE_CHAR);
		return 0;
	}
	return 1;
}

/* When +F is set, reload the favorites (at most once every 10 s) */
int fav_umode_change(Client *client, long setflags, long newflags)
{
	if (!MyUser(client))
		return 0;
	if (!(setflags & UMODE_FAVORIS) && (newflags & UMODE_FAVORIS))
	{
		if (TStime() - fav_last_load >= FAV_MIN_RELOAD_UMODE)
			fav_reload(); /* does nothing if the database is paused after a failure */
	}
	return 0;
}

/* ==================================================================== */
/*  Adding the tag                                                      */
/* ==================================================================== */

/* Nobody may send this tag themselves: it is only added by this module */
int fav_mtag_is_ok(Client *client, const char *name, const char *value)
{
	return 0;
}

/* Called right before the private message is created.
 * Nothing is blocked: we only note whether the sender is one of the recipient's favorites.
 */
int fav_can_send_to_user(Client *client, Client *target, const char **text, const char **errmsg, SendType sendtype, ClientContext *clictx)
{
	fav_pending_sender = NULL;

	if (!MyUser(target) || !(target->umodes & UMODE_FAVORIS) || !IsLoggedIn(target))
		return HOOK_CONTINUE;
	if (!IsUser(client) || (client == target) || !IsLoggedIn(client))
		return HOOK_CONTINUE;
	/* an empty message will be rejected by UnrealIRCd anyway */
	if ((sendtype != SEND_TYPE_TAGMSG) && (!text || !*text || !**text))
		return HOOK_CONTINUE;

	if (fav_is_favori(target->user->account, client->user->account))
	{
		fav_pending_sender = client;
		strlcpy(fav_pending_account, client->user->account, sizeof(fav_pending_account));
	}
	return HOOK_CONTINUE;
}

void fav_new_message(Client *sender, MessageTag *recv_mtags, MessageTag **mtag_list, const char *signature)
{
	Client *pending = fav_pending_sender;
	MessageTag *m;

	/* Single use: always cleared, even if this is not the right message */
	fav_pending_sender = NULL;

	if (!pending || (pending != sender))
		return;

	m = safe_alloc(sizeof(MessageTag));
	safe_strdup(m->name, FAV_TAG_NAME);
	safe_strdup(m->value, fav_pending_account);
	AddListItem(m, *mtag_list);
}
