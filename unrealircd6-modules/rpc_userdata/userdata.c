/*
 * userdata - stores custom data on a user, settable through JSON-RPC,
 *            shown in WHOIS and in the user's JSON (user.get / user.list).
 *
 * The value can be any JSON value: a string, a number, a boolean,
 * an array or an object.
 *
 * JSON-RPC methods added:
 *   userdata.set  {"nick": "Nick", "value": "test"}
 *   userdata.set  {"nick": "Nick", "value": {"ipv6": "2001:db8::1", "other": "test"}}
 *   userdata.set  {"nick": "Nick", "value": {"other": "new"}, "merge": true}
 *   userdata.del  {"nick": "Nick"}
 *   userdata.del  {"nick": "Nick", "key": "other"}
 *
 * Result:
 *   - WHOIS (for IRCOps and for the user themselves):
 *       :server 320 you Nick :user_data: ipv6=2001:db8::1 other=test
 *   - user.get: "user_data": {"ipv6": "2001:db8::1", "other": "test"}
 *
 * See README.md for installation.
 *
 */

/*** <<<MODULE MANAGER START>>>
module
{
        documentation "https://www.unrealircd.org/docs/JSON-RPC";
        troubleshooting "";
        min-unrealircd-version "6.1.8";
        max-unrealircd-version "6.*";
        post-install-text {
                "Add: loadmodule \"third/userdata\";";
                "then /REHASH.";
        }
}
*** <<<MODULE MANAGER END>>>
*/

#include "unrealircd.h"

#define MD_NAME "user_data"

/* Maximum size of the stored value once encoded as compact JSON.
 * The value is sent to other servers in an MD line, which must fit
 * in a single IRC server-to-server line, so keep this well below 512.
 */
#define USERDATA_MAXLEN 350

ModuleHeader MOD_HEADER = {
	"third/userdata",
	"1.1.0",
	"Custom per-user data via JSON-RPC (WHOIS + JSON)",
	"Madrix",
	"unrealircd-6",
};

ModDataInfo *userdata_md = NULL;

/* Prototypes */
void userdata_free(ModData *m);
const char *userdata_serialize(ModData *m);
void userdata_unserialize(const char *str, ModData *m);
int userdata_whois(Client *client, Client *target, NameValuePrioList **list);
int userdata_json_expand_client(Client *client, int detail, json_t *j);
RPC_CALL_FUNC(rpc_userdata_set);
RPC_CALL_FUNC(rpc_userdata_del);
static json_t *userdata_load(const char *raw);
static void userdata_store(Client *target, json_t *value);

MOD_INIT()
{
	ModDataInfo mreq;
	RPCHandlerInfo r;

	/* ModData attached to each client, synced across servers.
	 * The value is stored as compact JSON text.
	 */
	memset(&mreq, 0, sizeof(mreq));
	mreq.name = MD_NAME;
	mreq.type = MODDATATYPE_CLIENT;
	mreq.free = userdata_free;
	mreq.serialize = userdata_serialize;
	mreq.unserialize = userdata_unserialize;
	mreq.sync = MODDATA_SYNC_EARLY;
	userdata_md = ModDataAdd(modinfo->handle, mreq);
	if (!userdata_md)
	{
		config_error("[userdata] Could not register ModData");
		return MOD_FAILED;
	}

	HookAdd(modinfo->handle, HOOKTYPE_WHOIS, 0, userdata_whois);
	HookAdd(modinfo->handle, HOOKTYPE_JSON_EXPAND_CLIENT, 0, userdata_json_expand_client);

	/* JSON-RPC methods */
	memset(&r, 0, sizeof(r));
	r.method = "userdata.set";
	r.call = rpc_userdata_set;
	if (!RPCHandlerAdd(modinfo->handle, &r))
	{
		config_error("[userdata] Could not register RPC handler userdata.set");
		return MOD_FAILED;
	}

	memset(&r, 0, sizeof(r));
	r.method = "userdata.del";
	r.call = rpc_userdata_del;
	if (!RPCHandlerAdd(modinfo->handle, &r))
	{
		config_error("[userdata] Could not register RPC handler userdata.del");
		return MOD_FAILED;
	}

	return MOD_SUCCESS;
}

MOD_LOAD()
{
	return MOD_SUCCESS;
}

MOD_UNLOAD()
{
	return MOD_SUCCESS;
}

/* --- ModData handling --- */

void userdata_free(ModData *m)
{
	safe_free(m->str);
}

const char *userdata_serialize(ModData *m)
{
	if (!m->str)
		return NULL;
	return m->str;
}

void userdata_unserialize(const char *str, ModData *m)
{
	safe_strdup(m->str, str);
}

/* --- Helpers --- */

/* Parse the stored JSON text. Returns a new reference, or NULL.
 * If the stored text isn't valid JSON (e.g. set by an older version
 * of this module), it is returned as a plain JSON string.
 */
static json_t *userdata_load(const char *raw)
{
	json_t *val;

	if (!raw)
		return NULL;

	val = json_loads(raw, JSON_DECODE_ANY, NULL);
	if (!val)
		val = json_string_unreal(raw);
	return val;
}

/* Store a JSON value on the client (or remove it if value is NULL) */
static void userdata_store(Client *target, json_t *value)
{
	char *str;

	if (!value)
	{
		moddata_client_set(target, MD_NAME, NULL);
		return;
	}

	str = json_dumps(value, JSON_COMPACT | JSON_ENCODE_ANY);
	moddata_client_set(target, MD_NAME, str); /* set & broadcast to other servers */
	if (str)
		free(str);
}

/* Append " key=value" (or " value") to buf, with value rendered as text */
static void userdata_append(char *buf, size_t buflen, const char *key, json_t *v)
{
	char *dumped = NULL;
	const char *text;

	if (json_is_string(v))
		text = json_string_value(v);
	else
		text = dumped = json_dumps(v, JSON_COMPACT | JSON_ENCODE_ANY);

	if (*buf)
		strlcat(buf, " ", buflen);
	if (key)
	{
		strlcat(buf, key, buflen);
		strlcat(buf, "=", buflen);
	}
	strlcat(buf, text ? text : "?", buflen);

	if (dumped)
		free(dumped);
}

/* --- WHOIS --- */

int userdata_whois(Client *client, Client *target, NameValuePrioList **list)
{
	const char *raw = moddata_client_get(target, MD_NAME);
	json_t *val;
	char buf[400];

	if (!raw)
		return 0;

	/* Only visible to IRCOps and to the user themselves.
	 * Remove this check to show it to everyone.
	 */
	if (!IsOper(client) && (client != target))
		return 0;

	val = userdata_load(raw);
	if (!val)
		return 0;

	*buf = '\0';
	if (json_is_object(val))
	{
		const char *key;
		json_t *v;

		json_object_foreach(val, key, v)
			userdata_append(buf, sizeof(buf), key, v);
	} else {
		userdata_append(buf, sizeof(buf), NULL, val);
	}
	json_decref(val);

	if (*buf)
	{
		add_nvplist_numeric_fmt(list, 25000, "userdata", client, RPL_WHOISSPECIAL,
		                        "%s :user_data: %s",
		                        target->name, buf);
	}
	return 0;
}

/* --- JSON (user.get, user.list, JSON logs...) --- */

int userdata_json_expand_client(Client *client, int detail, json_t *j)
{
	json_t *val = userdata_load(moddata_client_get(client, MD_NAME));

	if (!val)
		return 0;

	json_object_set_new(j, MD_NAME, val); /* steals the reference */
	return 0;
}

/* --- JSON-RPC --- */

RPC_CALL_FUNC(rpc_userdata_set)
{
	json_t *result, *value, *merge, *newval;
	const char *nick;
	Client *target;
	char *encoded;
	size_t len;

	REQUIRE_PARAM_STRING("nick", nick);

	value = json_object_get(params, "value");
	if (!value || json_is_null(value))
	{
		rpc_error(client, request, JSON_RPC_ERROR_INVALID_PARAMS, "Missing parameter: 'value'");
		return;
	}

	if (!(target = find_user(nick, NULL)))
	{
		rpc_error(client, request, JSON_RPC_ERROR_NOT_FOUND, "Nickname not found");
		return;
	}

	/* "merge": true  -> add/replace only the given keys, keep the others.
	 * Only applies when both the new and the existing value are objects.
	 */
	merge = json_object_get(params, "merge");
	if (merge && json_is_true(merge) && json_is_object(value))
	{
		newval = userdata_load(moddata_client_get(target, MD_NAME));
		if (newval && json_is_object(newval))
		{
			json_object_update(newval, value);
		} else {
			if (newval)
				json_decref(newval);
			newval = json_deep_copy(value);
		}
	} else {
		newval = json_deep_copy(value);
	}

	if (!newval)
	{
		rpc_error(client, request, JSON_RPC_ERROR_INTERNAL_ERROR, "Could not process value");
		return;
	}

	/* Size check on the final encoded value */
	encoded = json_dumps(newval, JSON_COMPACT | JSON_ENCODE_ANY);
	len = encoded ? strlen(encoded) : 0;
	if (encoded)
		free(encoded);
	if (!len || (len > USERDATA_MAXLEN))
	{
		json_decref(newval);
		rpc_error_fmt(client, request, JSON_RPC_ERROR_INVALID_PARAMS,
		              "Value too long (max %d bytes as JSON)", USERDATA_MAXLEN);
		return;
	}

	userdata_store(target, newval);
	json_decref(newval);

	result = json_boolean(1);
	rpc_response(client, request, result);
	json_decref(result);
}

RPC_CALL_FUNC(rpc_userdata_del)
{
	json_t *result, *keyparam, *val;
	const char *nick, *key = NULL;
	Client *target;

	REQUIRE_PARAM_STRING("nick", nick);

	keyparam = json_object_get(params, "key");
	if (keyparam && json_is_string(keyparam))
		key = json_string_value(keyparam);

	if (!(target = find_user(nick, NULL)))
	{
		rpc_error(client, request, JSON_RPC_ERROR_NOT_FOUND, "Nickname not found");
		return;
	}

	if (!key)
	{
		/* Remove everything */
		userdata_store(target, NULL);
	} else {
		/* Remove a single key from an object */
		val = userdata_load(moddata_client_get(target, MD_NAME));
		if (!val || !json_is_object(val) || json_object_del(val, key) != 0)
		{
			if (val)
				json_decref(val);
			rpc_error(client, request, JSON_RPC_ERROR_NOT_FOUND, "Key not found");
			return;
		}
		if (json_object_size(val) == 0)
			userdata_store(target, NULL);
		else
			userdata_store(target, val);
		json_decref(val);
	}

	result = json_boolean(1);
	rpc_response(client, request, result);
	json_decref(result);
}
