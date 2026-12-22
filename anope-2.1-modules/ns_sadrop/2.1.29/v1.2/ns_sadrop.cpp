/*
 * ns_sadrop 1.2 - Anope 2.1.20+
 *
 * Allows a Services Operator to drop a nickname, or a whole group
 * (NickServ account + all grouped nicknames), without a confirmation code.
 *
 *   /msg NickServ SADROP <nick>        -> drops only this nickname
 *   /msg NickServ SADROP <nick> ALL    -> drops the nickname's whole group
 *
 * Add BAN to either form to also ban the member account (on the website),
 * by sending the account to a webhook:
 *
 *   /msg NickServ SADROP <nick> [ALL] BAN [reason]
 *
 * The drop happens first, then the request is sent in the background. The
 * operator gets a second notice telling whether the ban was confirmed.
 *
 * Configuration (nickserv.conf or modules.conf):
 *
 *   module
 *   {
 *       name = "ns_sadrop"
 *
 *       # URL called by the BAN option (http:// or https://).
 *       webhook_url = "https://example.com/hooks/ban"
 *
 *       # Optional: sent as "Authorization: Bearer <secret>".
 *       #webhook_secret = "changeme"
 *
 *       # Optional: how long to wait for the webhook. Defaults to 10s.
 *       #webhook_timeout = 10s
 *
 *       # Optional: also send the account's email address, if the website
 *       # needs it to find the member. Defaults to no.
 *       #webhook_email = yes
 *   }
 *   command { service = "NickServ"; name = "SADROP"; command = "nickserv/sadrop"; permission = "nickserv/sadrop"; }
 *
 * Privileges (in the opertype block):
 *   nickserv/sadrop        -> use the command (needed in both commands and privs)
 *   nickserv/sadrop/oper   -> allowed to drop a Services Operator's account
 *
 * The webhook receives a POST with a JSON body. It must ban the member, and
 * answer with a 2xx status only once that is done: this is what the operator
 * sees as the confirmation. Redirects are not followed.
 *
 *   {
 *     "event": "ban",
 *     "account": "Foo",              member to ban (account name before the drop)
 *     "reason": "Spam",              empty if none was given
 *     "email": "foo@example.com",    only with webhook_email = yes
 *     "nicknames": ["Foo_", "Foo"],  nicknames which were dropped
 *     "account_deleted": true,       false if the account still has nicknames
 *     "operator": "Admin",
 *     "timestamp": 1700000000
 *   }
 *
 * Requires libcurl (Debian/Ubuntu: libcurl4-openssl-dev).
 */

/// BEGIN CMAKE
/// find_package("CURL" REQUIRED)
/// target_link_libraries(${SO} PRIVATE CURL::libcurl)
/// END CMAKE

#include "module.h"
#include "threadengine.h"

#include <algorithm>
#include <atomic>
#include <set>

#include <curl/curl.h>

/* Quotes a string for JSON */
static Anope::string JSONString(const Anope::string &str)
{
	/* Nicknames may use a legacy charset, but JSON has to be valid UTF-8 */
	bool utf8 = true;
	for (size_t i = 0; i < str.length() && utf8; )
	{
		const unsigned char c = str[i++];
		size_t more = c < 0x80 ? 0 : c >= 0xC2 && c < 0xE0 ? 1 : (c & 0xF0) == 0xE0 ? 2 : c >= 0xF0 && c < 0xF5 ? 3 : 4;
		if (more == 4)
			utf8 = false;
		for (; utf8 && more; --more, ++i)
			utf8 = i < str.length() && (static_cast<unsigned char>(str[i]) & 0xC0) == 0x80;
	}

	Anope::string out = "\"";
	for (size_t i = 0; i < str.length(); ++i)
	{
		const unsigned char c = str[i];
		if (c == '"' || c == '\\')
		{
			out += '\\';
			out += static_cast<char>(c);
		}
		else if (c < 0x20 || (c >= 0x80 && !utf8))
		{
			/* Bytes which are not UTF-8 are read as Latin-1 */
			char buf[8];
			snprintf(buf, sizeof(buf), "\\u%04x", c);
			out += buf;
		}
		else
			out += static_cast<char>(c);
	}
	return out + "\"";
}

/* Sends one webhook request without blocking services, then reports the result */
class WebhookRequest final
	: public Thread
{
private:
	Module *owner;
	std::set<WebhookRequest *> &pending;

	/* Who to report to; these become null if the target goes away */
	Reference<User> user;
	Reference<BotInfo> service;

	const Anope::string account, url, secret, body;
	const long timeout;

	/* Written by the thread, read once it has been joined */
	long status = 0;
	Anope::string error;

	std::atomic<bool> cancelled{false};

	static size_t OnBody(char *, size_t size, size_t nmemb, void *)
	{
		/* The response body is not used */
		return size * nmemb;
	}

	static int OnProgress(void *self, curl_off_t, curl_off_t, curl_off_t, curl_off_t)
	{
		return static_cast<WebhookRequest *>(self)->cancelled ? 1 : 0;
	}

public:
	WebhookRequest(Module *o, std::set<WebhookRequest *> &p, CommandSource &source, const Anope::string &acc,
		const Anope::string &u, const Anope::string &s, const Anope::string &b, long t)
		: owner(o)
		, pending(p)
		, user(source.GetUser())
		, service(source.service)
		, account(acc)
		, url(u)
		, secret(s)
		, body(b)
		, timeout(t)
	{
		pending.insert(this);
	}

	~WebhookRequest() override
	{
		cancelled = true;
		if (handle && handle->joinable())
			handle->join();
		pending.erase(this);
	}

	/* Runs in the thread: must not touch anything belonging to services */
	void Run() override
	{
		CURL *curl = curl_easy_init();
		if (!curl)
		{
			error = "unable to initialise libcurl";
			return;
		}

		curl_slist *headers = curl_slist_append(nullptr, "Content-Type: application/json");
		if (!secret.empty())
			headers = curl_slist_append(headers, ("Authorization: Bearer " + secret).c_str());

		curl_easy_setopt(curl, CURLOPT_URL, url.c_str());
		curl_easy_setopt(curl, CURLOPT_HTTPHEADER, headers);
		curl_easy_setopt(curl, CURLOPT_USERAGENT, "Anope-ns_sadrop/1.2");
		curl_easy_setopt(curl, CURLOPT_POSTFIELDS, body.c_str());
		curl_easy_setopt(curl, CURLOPT_POSTFIELDSIZE, static_cast<long>(body.length()));
		curl_easy_setopt(curl, CURLOPT_TIMEOUT, timeout);
		curl_easy_setopt(curl, CURLOPT_NOSIGNAL, 1L);
		curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, &WebhookRequest::OnBody);
		curl_easy_setopt(curl, CURLOPT_NOPROGRESS, 0L);
		curl_easy_setopt(curl, CURLOPT_XFERINFOFUNCTION, &WebhookRequest::OnProgress);
		curl_easy_setopt(curl, CURLOPT_XFERINFODATA, this);

		const CURLcode res = curl_easy_perform(curl);
		if (res == CURLE_OK)
			curl_easy_getinfo(curl, CURLINFO_RESPONSE_CODE, &status);
		else
			error = curl_easy_strerror(res);

		curl_slist_free_all(headers);
		curl_easy_cleanup(curl);
	}

	/* Runs in the main thread once Run() is over; the socket engine then deletes us */
	void OnNotify() override
	{
		Thread::OnNotify();

		if (error.empty() && (status < 200 || status > 299))
			error = "HTTP " + Anope::ToString(status);

		if (error.empty())
			Log(owner) << "Ban of member account " << account << " confirmed by the webhook (HTTP " << status << ")";
		else
			Log(owner) << "Ban of member account " << account << " failed: " << error << " - payload: " << body;

		if (!user || !service)
			return;

		if (error.empty())
			user->SendMessage(*service, _("Ban confirmed: member account \002%s\002 has been banned (HTTP %ld)."), account.c_str(), status);
		else
			user->SendMessage(*service, _("Ban not confirmed for member account \002%s\002: %s. The drop itself was done."), account.c_str(), error.c_str());
	}
};

class CommandNSSADrop final
	: public Command
{
private:
	std::set<WebhookRequest *> pending;

	void SendBan(CommandSource &source, const Anope::string &account, const Anope::string &email, const Anope::string &reason, const std::vector<Anope::string> &nicks, bool deleted)
	{
		Anope::string list;
		for (const auto &n : nicks)
			list += (list.empty() ? "" : ",") + JSONString(n);

		const auto &conf = Config->GetModule(this->owner);
		const Anope::string body = "{\"event\":\"ban\",\"account\":" + JSONString(account)
			+ ",\"reason\":" + JSONString(reason)
			+ (conf.Get<bool>("webhook_email", "no") ? ",\"email\":" + JSONString(email) : "")
			+ ",\"nicknames\":[" + list + "]"
			+ ",\"account_deleted\":" + (deleted ? "true" : "false")
			+ ",\"operator\":" + JSONString(source.GetNick())
			+ ",\"timestamp\":" + Anope::ToString(Anope::CurTime) + "}";

		const long timeout = std::max<long>(1, conf.Get<time_t>("webhook_timeout", "10s"));

		auto *request = new WebhookRequest(this->owner, pending, source, account,
			conf.Get<const Anope::string>("webhook_url"), conf.Get<const Anope::string>("webhook_secret"), body, timeout);
		try
		{
			request->Start();
			source.Reply(_("Banning the member account, please wait for the confirmation..."));
		}
		catch (const CoreException &ex)
		{
			delete request;
			Log(this->owner) << "Ban of member account " << account << " failed: " << ex.GetReason() << " - payload: " << body;
			source.Reply(_("Ban not confirmed for member account \002%s\002: %s. The drop itself was done."), account.c_str(), ex.GetReason().c_str());
		}
	}

public:
	CommandNSSADrop(Module *creator)
		: Command(creator, "nickserv/sadrop", 1, 4)
	{
		this->SetDesc(_("Forcefully drop a nickname or a whole group"));
		this->SetSyntax(_("\037nickname\037 [ALL] [BAN [\037reason\037]]"));
	}

	~CommandNSSADrop() override
	{
		/* Our code is about to be unloaded: cancel whatever is still running */
		while (!pending.empty())
			delete *pending.begin();
	}

	void Execute(CommandSource &source, const std::vector<Anope::string> &params) override
	{
		const Anope::string &nick = params[0];
		bool all = false, ban = false;
		Anope::string reason;

		for (size_t i = 1; i < params.size(); ++i)
		{
			/* ALL only counts before BAN: "BAN all accounts" must not drop the group */
			if (!all && !ban && params[i].equals_ci("ALL"))
				all = true;
			else if (!ban && params[i].equals_ci("BAN"))
				ban = true;
			else if (ban)
				reason += (reason.empty() ? "" : " ") + params[i];
			else
			{
				this->OnSyntaxError(source, params[i]);
				return;
			}
		}

		if (Anope::ReadOnly)
		{
			source.Reply(READ_ONLY_MODE);
			return;
		}

		if (!source.HasPriv("nickserv/sadrop"))
		{
			source.Reply(ACCESS_DENIED);
			return;
		}

		/* Check this before dropping anything */
		if (ban)
		{
			const Anope::string url = Config->GetModule(this->owner).Get<const Anope::string>("webhook_url");
			if (url.find_ci("http://") != 0 && url.find_ci("https://") != 0)
			{
				source.Reply(_("No valid webhook_url is configured for this module, nothing has been dropped."));
				return;
			}
		}

		NickAlias *na = NickAlias::Find(nick);
		if (!na)
		{
			source.Reply(NICK_X_NOT_REGISTERED, nick.c_str());
			return;
		}

		NickCore *nc = na->nc;

		/* Protect Services Operators' accounts */
		if (nc->IsServicesOper() && source.GetAccount() != nc && !source.HasPriv("nickserv/sadrop/oper"))
		{
			source.Reply(_("You may not drop a Services Operator's account."));
			return;
		}

		if (!all)
		{
			/* Drop a single nickname (if it is the last one, the account goes too) */
			const Anope::string dropped = na->nick;
			const Anope::string account = nc->display;
			const Anope::string email = nc->email;
			const bool last = nc->aliases->size() <= 1;

			FOREACH_MOD(OnNickDrop, (source, na));
			Log(LOG_ADMIN, source, this) << "to drop nickname " << dropped
				<< " (group: " << nc->display << ")" << (last ? " [last nickname of the group]" : "");

			delete na;
			source.Reply(_("Nickname \002%s\002 has been dropped."), dropped.c_str());
			if (ban)
				this->SendBan(source, account, email, reason, { dropped }, last);
			return;
		}

		/* Drop the whole group */
		const Anope::string display = nc->display;
		const Anope::string email = nc->email;

		/* Copy the list: each delete modifies nc->aliases */
		std::vector<NickAlias *> aliases(nc->aliases->begin(), nc->aliases->end());

		/* Display nick last, to avoid needless display changes */
		std::stable_partition(aliases.begin(), aliases.end(), [&display](NickAlias *a) {
			return !a->nick.equals_ci(display);
		});

		Anope::string list;
		std::vector<Anope::string> nicks;
		for (auto *a : aliases)
		{
			list += (list.empty() ? "" : ", ") + a->nick;
			nicks.push_back(a->nick);
		}

		Log(LOG_ADMIN, source, this) << "to drop the whole group " << display
			<< " (email: " << (email.empty() ? "none" : email) << ") - "
			<< aliases.size() << " nick(s): " << list;

		const size_t count = aliases.size();
		for (auto *a : aliases)
		{
			FOREACH_MOD(OnNickDrop, (source, a));
			/* Deleting the last alias also deletes the NickCore */
			delete a;
		}
		/* nc is no longer valid from here on */

		source.Reply(_("Group \002%s\002 has been dropped (%zu nickname(s): %s)."),
			display.c_str(), count, list.c_str());

		if (ban)
			this->SendBan(source, display, email, reason, nicks, true);
	}

	bool OnHelp(CommandSource &source, const Anope::string &subcommand) override
	{
		this->SendSyntax(source);
		source.Reply(" ");
		source.Reply(_("Forcefully drops a registered nickname, without a\n"
			"confirmation code.\n"
			" \n"
			"Without options, only the given nickname is dropped. If it was\n"
			"the last nickname of its group, the account is dropped too.\n"
			" \n"
			"With \002ALL\002, the whole group the nickname belongs to is\n"
			"dropped: all grouped nicknames as well as the account\n"
			"(channel access, memos, certificates, etc.).\n"
			" \n"
			"With \002BAN\002, the member account the nickname belongs to is\n"
			"also banned on the website, and you are told whether the ban\n"
			"was confirmed.\n"
			" \n"
			"Examples:\n"
			"    \002SADROP Foo\002\n"
			"        Drops only the nickname Foo.\n"
			"    \002SADROP Foo ALL\002\n"
			"        Drops Foo's group and all of its nicknames.\n"
			"    \002SADROP Foo ALL BAN Spam\002\n"
			"        Same, and bans the member account for \"Spam\"."));
		return true;
	}
};

class NSSADrop final
	: public Module
{
	CommandNSSADrop commandnssadrop;

public:
	NSSADrop(const Anope::string &modname, const Anope::string &creator)
		: Module(modname, creator, THIRD)
		, commandnssadrop(this)
	{
		this->SetAuthor("Madrix");
		this->SetVersion("1.2.0");
		curl_global_init(CURL_GLOBAL_DEFAULT);
	}
};

MODULE_INIT(NSSADrop)
