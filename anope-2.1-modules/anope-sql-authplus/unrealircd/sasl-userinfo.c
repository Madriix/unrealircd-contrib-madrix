/*
 * sasl-userinfo — UnrealIRCd 6 module
 *
 * At the start of every SASL session, sends services what the IRC server
 * already knows about the client:
 *
 *     :<server> SASL <services> <uid> I <ident|*> <webirc 0|1> <tls 0|1> <nick|*> :<realname>
 *
 * - ident: as it will probably be at registration ("*" if USER not received);
 * - webirc: 1 if the client comes through a WEBIRC gateway;
 * - tls: 1 if the connection uses TLS;
 * - nick: nick sent with NICK before registration ("*" if none yet). It is
 *   only a hint: the client may still change it before registering;
 * - realname: from USER (empty if USER not received yet).
 *
 * Version 1.0 only sent <ident> and <webirc>; sql_authplus 1.1 understands
 * both forms. The Anope module sql_authplus uses it to accept or refuse SASL
 * right away ("SASL authentication failed") and to send these values to the
 * webhook. Services that do not know this message ignore it.
 *
 */

/*** <<<MODULE MANAGER START>>>
module
{
	documentation "https://example.org/sasl-userinfo";
	troubleshooting "Contact the network administrator.";
	min-unrealircd-version "6.*";
	post-install-text {
		"Add this line to unrealircd.conf, then /REHASH:";
		"loadmodule \"third/sasl-userinfo\";";
	}
}
*** <<<MODULE MANAGER END>>>
*/

#include "unrealircd.h"

ModuleHeader MOD_HEADER = {
	"third/sasl-userinfo",
	"1.1.0",
	"Sends the ident, WEBIRC/TLS status, nick and realname to services during SASL",
	"Madrix",
	"unrealircd-6",
};

CMD_OVERRIDE_FUNC(ovr_authenticate);

MOD_INIT()
{
	MARK_AS_GLOBAL_MODULE(modinfo);
	return MOD_SUCCESS;
}

MOD_LOAD()
{
	/* Negative priority: run before any other AUTHENTICATE override. */
	if (!CommandOverrideAdd(modinfo->handle, "AUTHENTICATE", -10, ovr_authenticate))
		return MOD_FAILED;
	return MOD_SUCCESS;
}

MOD_UNLOAD()
{
	return MOD_SUCCESS;
}

/** The ident as it will be at registration, based on what is known now
 *  (same logic as register_user() in src/modules/nick.c). */
static const char *probable_ident(Client *client, char *buf, size_t len)
{
	if (!client->user || !*client->user->username)
		return "*"; /* USER not received yet */

	if (IsUseIdent(client))
	{
		if (IsIdentSuccess(client) && *client->ident)
			return client->ident;
		if (IDENT_CHECK && !IsIdentLookup(client))
		{
			/* identd lookup finished and failed: ~ prefix */
			snprintf(buf, len, "~%s", client->user->username);
			return buf;
		}
	}
	return client->user->username;
}

CMD_OVERRIDE_FUNC(ovr_authenticate)
{
	/* Same conditions as cmd_authenticate() when it opens a SASL session with
	 * services: no SASL agent assigned to this client yet. */
	if (SASL_SERVER && MyConnect(client) && !BadPtr(parv[1]) && (parv[1][0] != ':')
	    && !strchr(parv[1], ' ') && HasCapability(client, "sasl")
	    && !*client->local->sasl_agent && find_server(SASL_SERVER, NULL)
	    && strcmp(parv[1], "*"))
	{
		char buf[USERLEN + 2];
		const char *ident = probable_ident(client, buf, sizeof(buf));
		const char *webirc = moddata_client_get(client, "webirc") ? "1" : "0";
		const char *tls = IsSecure(client) ? "1" : "0";
		const char *nick = *client->name ? client->name : "*";
		const char *realname = (client->user && *client->info) ? client->info : "";

		sendto_server(NULL, 0, 0, NULL, ":%s SASL %s %s I %s %s %s %s :%s",
		              me.name, SASL_SERVER, client->id, ident, webirc, tls, nick, realname);
	}

	CALL_NEXT_COMMAND_OVERRIDE();
}
