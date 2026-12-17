// sql_authplus — fully configurable replacement for sql_authentication
// for Anope IRC Services 2.1.28+
//
// Based on modules/sql_authentication.cpp (Copyright (C) 2003-2026 Anope Contributors).
//
/// $ModAuthor: Madrix
/// $ModDesc: Fully configurable SQL or HTTP webhook authentication for NickServ and SASL (replaces sql_authentication).
/// $ModDepends: core 2.1

/// BEGIN CMAKE
/// pkg_check_modules("CURL" IMPORTED_TARGET REQUIRED "libcurl")
/// target_link_libraries(${SO} PRIVATE PkgConfig::CURL "vendored_yyjson")
/// END CMAKE

#include "yyjson/yyjson.h"

#include "module.h"
#include "modules/encryption.h"
#include "modules/sql.h"

#include <atomic>
#include <condition_variable>
#include <deque>
#include <mutex>
#include <thread>

#include <curl/curl.h>

namespace
{
	Module *me = nullptr;

	// True while this module creates an account itself, so that the creation
	// is not sent back to the database through query_register.
	bool creating_account = false;

	bool IsTruthy(const Anope::string &value)
	{
		const auto v = value.lower();
		return v == "1" || v == "y" || v == "yes" || v == "t" || v == "true" || v == "on" || v == "oui";
	}

	/** One result row: column name -> value. Filled from SQL or from the
	 *  JSON answer of the webhook. */
	using Row = std::map<Anope::string, Anope::string>;
	using Rows = std::vector<Row>;

	// Reads a column if it is configured and present; otherwise returns false.
	bool GetField(const Row &r, const Anope::string &field, Anope::string &out)
	{
		if (field.empty())
			return false;

		auto it = r.find(field);
		if (it == r.end())
			return false;
		out = it->second;
		return true;
	}
}

/** One way to accept the password: password { field = "..."; hash = "..." } */
struct PassCheck final
{
	Anope::string field;
	Anope::string hash; // plain | plain_ci | flag | name of an Encryption::Provider (bcrypt, sha256, md5...)
	ServiceReference<Encryption::Provider> provider;

	PassCheck(const Anope::string &f, const Anope::string &h)
		: field(f), hash(h), provider("Encryption::Provider", h)
	{
	}
};

/** An access condition: require { field = "..."; equals = "..."; message = "..." } */
struct AccessRule final
{
	enum Op { EQUALS, NOT_EQUALS, MATCH, NOT_MATCH, EMPTY, NOT_EMPTY, TRUE_, FALSE_ };

	Anope::string field;
	Op op = TRUE_;
	Anope::string value;
	Anope::string message;
	std::vector<Anope::string> except_ident; // ident masks (glob) exempted from the rule
	bool except_webirc = false;              // exempts clients connecting through a WEBIRC gateway
	/** Logins without an IRC user (SASL, RPC...), whose ident is unknown:
	 *  CHECK: the rule applies to SASL with no exemption (default without exemptions);
	 *  IDENT: (default with exemptions) exemptions use the ident/WEBIRC status sent by
	 *         sasl-userinfo, or else the login is accepted provisionally and checked
	 *         when the user arrives; if not exempt, the user arrives logged out.
	 *  On purpose, there is no mode that exempts SASL altogether. */
	enum SaslMode { SASL_CHECK, SASL_IDENT };
	SaslMode except_sasl = SASL_CHECK;
};

/** SASL login whose ident must still be checked when the user arrives. */
struct PendingIdent final
{
	time_t when = 0;
	Anope::string ip;
	std::vector<AccessRule> rules; // copies: the config may be reloaded in the meantime
};

/** The whole module configuration. Reloaded on every /OS RELOAD. */
struct AuthConfig final
{
	// Engine and queries
	Anope::string engine;
	Anope::string query;
	Anope::string query_register, query_confirm, query_password, query_email;
	Anope::string query_drop, query_identify, query_display;

	// Password checks (none = the SQL query checks it itself) and access conditions
	std::vector<PassCheck> passwords;
	std::vector<AccessRule> rules;
	Anope::string write_hash;    // provider used for @H@ in write queries

	// Column mapping (empty = ignored)
	Anope::string field_account, field_email, field_vhost, field_language;
	Anope::string field_suspended, field_suspend_reason, field_confirmed;

	// HTTP webhook (if webhook_url is set, it replaces "query")
	Anope::string webhook_url, webhook_secret;
	time_t webhook_timeout = 5;
	unsigned webhook_threads = 2;
	bool webhook_verify_tls = true;
	Anope::string field_deny;    // non-empty value in the answer => login refused

	// Behaviour
	bool create_accounts = true;
	bool sync_email = true;
	bool sync_vhost = true;
	bool sync_language = true;
	bool sync_confirmed = true;
	bool clear_vhost = false;
	bool cache_password = false;
	bool protect_expire = true;
	bool oper_bypass = false;
	bool debug = false;
	Anope::string vhost_creator;

	// Messages (empty = nothing is sent)
	Anope::string msg_created, msg_email, msg_vhost, msg_language, msg_suspended, msg_error, msg_denied;

	// Blocked commands: command name -> reason
	Anope::map<Anope::string> blocked;
};

namespace
{
	AuthConfig cfg;

	/** SASL logins waiting for an ident check, by account. */
	Anope::map<std::vector<PendingIdent>> pending_ident;
	const time_t PENDING_TTL = 120;

	/** Information about a SASL session, by UID.
	 *  - sent by the UnrealIRCd module third/sasl-userinfo at the start of the
	 *    session: "SASL <services> <uid> I <ident> <webirc> [<tls> <nick> :<realname>]"
	 *    (version 1.0 of the module only sends ident and webirc);
	 *  - certificate fingerprint taken from the standard "S <mech> <certfp>" message. */
	struct SaslUserInfo final
	{
		bool userinfo = false; // the "I" message was received
		Anope::string ident;
		bool webirc = false;
		int tls = -1;          // -1 = unknown
		Anope::string nick;    // nick sent before registration ("" = unknown)
		Anope::string realname;
		Anope::string certfp;
		time_t when = 0;
	};
	Anope::unordered_map<SaslUserInfo> sasl_userinfo; // by UID
	Anope::string current_sasl_uid;                    // UID of the SASL message being processed

	/** UIDs of users connected through WEBIRC (UnrealIRCd s2s-md/webirc tag). */
	std::set<Anope::string> webirc_uids;

	/** Exempted from the rule by ident or by WEBIRC? */
	bool IsExempt(const AccessRule &rq, const Anope::string &ident, bool webirc)
	{
		if (rq.except_webirc && webirc)
			return true;
		return std::any_of(rq.except_ident.begin(), rq.except_ident.end(), [&ident](const Anope::string &mask) {
			return !ident.empty() && Anope::Match(ident, mask, true);
		});
	}
	ServiceReference<SQL::Provider> sqlprov("SQL::Provider");
	ServiceReference<Encryption::Provider> writehash("Encryption::Provider");

	Anope::string Expand(Anope::string msg, const Anope::map<Anope::string> &vars)
	{
		// IRC formatting codes usable in the config: \002 bold, \037 underline,
		// \035 italic, \003 colour, \017 reset.
		static const std::pair<const char *, const char *> codes[] = {
			{ "\\002", "\002" }, { "\\037", "\037" }, { "\\035", "\035" },
			{ "\\003", "\003" }, { "\\017", "\017" },
		};
		for (const auto &[from, to] : codes)
			msg = msg.replace_all_cs(from, to);
		for (const auto &[key, value] : vars)
			msg = msg.replace_all_cs("{" + key + "}", value);
		return msg;
	}

	void Notify(User *u, const Anope::string &msg, const Anope::map<Anope::string> &vars)
	{
		if (!u || msg.empty())
			return;

		BotInfo *NickServ = Config->GetClient("NickServ");
		if (NickServ)
			u->SendMessage(NickServ, Expand(msg, vars));
	}

	void Debug(const Anope::string &msg)
	{
		if (cfg.debug)
			Log(me) << "sql_authplus: " << msg;
		else
			Log(LOG_DEBUG) << "sql_authplus: " << msg;
	}

	/** Values of the @x@ placeholders (key = letter, case-sensitive). */
	using Vars = std::map<char, Anope::string>;

	/** Adds the placeholders related to the IRC user. */
	void AddUser(Vars &v, User *u)
	{
		v['n'] = u ? u->nick : "";
		v['u'] = u ? u->GetIdent() : "";
		v['h'] = u ? u->host : "";
		v['r'] = u ? u->realname : "";
		v['i'] = u ? u->ip.addr() : "";
	}

	/** Builds the query in a SINGLE pass.
	 *
	 * Anope's SQL engines replace placeholders one after another: a value that
	 * contains e.g. "@p@" (SASL account name, realname...) would itself be
	 * replaced and could break out of its quotes. Here every placeholder becomes
	 * a parameter named "'N": since a bare apostrophe can never appear in an
	 * escaped value, no value can contain another placeholder.
	 */
	SQL::Query Build(const Anope::string &tmpl, const Vars &v)
	{
		SQL::Query q;
		Anope::string out;
		size_t n = 0;
		for (size_t i = 0; i < tmpl.length(); )
		{
			if (tmpl[i] == '@' && i + 2 < tmpl.length() && tmpl[i + 2] == '@')
			{
				auto it = v.find(tmpl[i + 1]);
				if (it != v.end())
				{
					const auto key = "'" + Anope::ToString(n++);
					out += "@" + key + "@";
					q.parameters[key] = { it->second, true };
					i += 3;
					continue;
				}
			}
			out.push_back(tmpl[i]);
			++i;
		}
		q.query = out;
		return q;
	}

	/** True if the typed password matches this row with one of the methods. */
	bool CheckPassword(const Row &r, const Anope::string &plain, Anope::string &why)
	{
		for (auto &pc : cfg.passwords)
		{
			Anope::string stored;
			if (!GetField(r, pc.field, stored))
			{
				why = "column \"" + pc.field + "\" missing from the result";
				Log(me) << "sql_authplus: " << why;
				continue;
			}

			bool ok = false;
			if (pc.hash.equals_ci("flag"))
				ok = IsTruthy(stored);
			else if (stored.empty())
				ok = false;
			else if (pc.hash.equals_ci("plain"))
				ok = stored.equals_cs(plain);
			else if (pc.hash.equals_ci("plain_ci"))
				ok = stored.equals_ci(plain);
			else if (!pc.provider)
			{
				why = "encryption module \"" + pc.hash + "\" not loaded";
				Log(me) << "sql_authplus: " << why;
			}
			else
				ok = pc.provider->Compare(stored, plain);

			if (ok)
			{
				Debug("password accepted through column " + pc.field + " (" + pc.hash + ")");
				return true;
			}
		}
		if (why.empty())
			why = "wrong password";
		return false;
	}

	/** Returns the first unmet condition, or nullptr if everything is fine.
	 *
	 *  @param known  true if the ident and WEBIRC status are known: regular
	 *                login, or SASL with the UnrealIRCd module sasl-userinfo.
	 *  @param deferred  conditions to check again when the IRC server
	 *                   introduces the user (SASL only).
	 */
	const AccessRule *CheckRequires(const Row &r, const Anope::string &ident, bool webirc, bool sasl, bool known, std::vector<const AccessRule *> &deferred)
	{
		for (const auto &rq : cfg.rules)
		{
			Anope::string v;
			bool ok = false;
			if (!GetField(r, rq.field, v))
				Log(me) << "sql_authplus: column \"" << rq.field << "\" missing from the result, the condition is considered unmet";
			else switch (rq.op)
			{
				case AccessRule::EQUALS:     ok = v.equals_ci(rq.value); break;
				case AccessRule::NOT_EQUALS: ok = !v.equals_ci(rq.value); break;
				case AccessRule::MATCH:      ok = Anope::Match(v, rq.value); break;
				case AccessRule::NOT_MATCH:  ok = !Anope::Match(v, rq.value); break;
				case AccessRule::EMPTY:      ok = v.empty(); break;
				case AccessRule::NOT_EMPTY:  ok = !v.empty(); break;
				case AccessRule::TRUE_:      ok = IsTruthy(v); break;
				case AccessRule::FALSE_:     ok = !IsTruthy(v); break;
			}
			if (ok)
				continue;

			// Condition unmet: is there an exemption left?
			if (!sasl)
			{
				if (IsExempt(rq, ident, webirc))
					continue;
				return &rq;
			}

			// SASL: exemptions only apply with except_sasl = ident.
			if (rq.except_sasl != AccessRule::SASL_IDENT)
				return &rq;

			if (known && !IsExempt(rq, ident, webirc))
				return &rq; // immediate refusal: SASL fails

			// Exempt according to the SASL info (or info unknown):
			// confirmed when the IRC server introduces the user.
			deferred.push_back(&rq);
		}
		return nullptr;
	}

	Anope::string HashForWrite(const Anope::string &plain)
	{
		if (plain.empty() || !writehash)
			return "";
		return writehash->ToPrintable(writehash->Encrypt(plain));
	}
}

/** Runs a write query and simply logs the result. */
class WriteResult final
	: public SQL::Interface
{
	Anope::string what;

public:
	WriteResult(const Anope::string &w) : SQL::Interface(me), what(w) { }

	void OnResult(const SQL::Result &r) override
	{
		Debug("query " + what + " executed (" + Anope::ToString(r.Rows()) + " row(s))");
		delete this;
	}

	void OnError(const SQL::Result &r) override
	{
		Log(this->owner) << "sql_authplus: error in query " << what << " (" << r.GetQuery().query << "): " << r.GetError();
		delete this;
	}
};

static void RunWrite(const Anope::string &what, const SQL::Query &q)
{
	if (!sqlprov)
	{
		Log(me) << "sql_authplus: SQL engine " << cfg.engine << " not found, query " << what << " skipped";
		return;
	}
	sqlprov->Run(new WriteResult(what), q);
}

/** One authentication in progress, whatever the backend (SQL or webhook).
 *  Holds the IdentifyRequest until it is deleted. Main thread only. */
class AuthJob final
{
	Reference<User> user;
	IdentifyRequest *req;
	Anope::string ident;
	bool webirc;
	bool sasl;
	bool known;

	void Fail(const Anope::string &reason)
	{
		Debug("authentication failed for " + req->GetAccount() + ": " + reason);
	}

public:
	AuthJob(User *u, IdentifyRequest *r, const SaslUserInfo *info)
		: user(u), req(r)
		, ident(u ? u->GetIdent() : (info ? info->ident : ""))
		, webirc(u ? webirc_uids.count(u->GetUID()) > 0 : (info && info->webirc))
		, sasl(!u)
		, known(u || info)
	{
		req->Hold(me);
	}

	~AuthJob()
	{
		req->Release(me);
	}

	const Anope::string &GetAccount() const { return req->GetAccount(); }

	/** The backend could not answer (SQL error, HTTP error, invalid JSON...). */
	void Error(const Anope::string &what)
	{
		Log(me) << "sql_authplus: " << what;
		Notify(user, cfg.msg_error, { { "account", req->GetAccount() } });
	}

	/** The backend answered: zero rows = unknown account or wrong password. */
	void Finish(const Rows &rows)
	{
		if (rows.empty())
			return Fail("no rows returned");

		// 1. Password check: keep the first matching row.
		size_t rowidx = 0;
		if (!cfg.passwords.empty())
		{
			bool found = false;
			Anope::string why;
			for (size_t i = 0; i < rows.size() && !found; ++i)
			{
				if (CheckPassword(rows[i], req->GetPassword(), why))
				{
					rowidx = i;
					found = true;
				}
			}
			if (!found)
				return Fail(why);
		}
		const Row &row = rows[rowidx];

		// 1b. Access conditions (checked only AFTER the password, so that nothing
		//     about an account is revealed to someone who does not own it).
		std::vector<const AccessRule *> deferred;
		if (const AccessRule *rq = CheckRequires(row, ident, webirc, sasl, known, deferred))
		{
			Notify(user, rq->message.empty() ? cfg.msg_denied : rq->message, {
				{ "account", req->GetAccount() },
				{ "field",   rq->field },
			});
			return Fail("condition not met on column " + rq->field);
		}

		Anope::string tmp;

		// 1c. Refusal decided by the backend itself (e.g. the PHP script):
		//     "deny": "message" or "deny": true. Empty, 0, false, no = allowed.
		if (GetField(row, cfg.field_deny, tmp) && !tmp.empty() && tmp != "0" && !tmp.equals_ci("false") && !tmp.equals_ci("no"))
		{
			Notify(user, IsTruthy(tmp) ? cfg.msg_denied : tmp, {
				{ "account", req->GetAccount() },
				{ "field",   cfg.field_deny },
			});
			return Fail("refused by the backend (" + cfg.field_deny + " = " + tmp + ")");
		}

		// 2. Canonical account name (case may differ from what the user typed).
		Anope::string account = req->GetAccount();
		if (GetField(row, cfg.field_account, tmp) && !tmp.empty())
			account = tmp;

		Anope::map<Anope::string> vars = {
			{ "account", account },
			{ "nick",    user ? user->nick : "" },
		};

		// 3. Account suspended in the database?
		if (GetField(row, cfg.field_suspended, tmp) && IsTruthy(tmp))
		{
			Anope::string reason;
			GetField(row, cfg.field_suspend_reason, reason);
			vars["reason"] = reason.empty() ? "-" : reason;
			Notify(user, cfg.msg_suspended, vars);
			return Fail("account suspended in the database (" + vars["reason"] + ")");
		}

		// 4. Create or fetch the Anope account.
		NickAlias *na = NickAlias::Find(account);
		const bool created = !na;
		if (!na)
		{
			if (!cfg.create_accounts)
				return Fail("the account does not exist in Anope and create_accounts = no");

			na = new NickAlias(account, new NickCore(account));
			creating_account = true;
			FOREACH_MOD(OnNickRegister, (user, na, ""));
			creating_account = false;
			Log(me) << "sql_authplus: account " << account << " created from the " << (cfg.webhook_url.empty() ? "SQL database" : "webhook");
			Notify(user, cfg.msg_created, vars);
		}
		NickCore *nc = na->nc;

		// 5. Field synchronisation.
		if (cfg.sync_email && GetField(row, cfg.field_email, tmp) && !tmp.empty() && !tmp.equals_ci(nc->email))
		{
			nc->email = tmp;
			vars["email"] = tmp;
			if (!created)
				Notify(user, cfg.msg_email, vars);
		}

		if (cfg.sync_language && GetField(row, cfg.field_language, tmp) && tmp != nc->language)
		{
			const bool known_lang = tmp.empty() || tmp == "en" || std::find(Language::Languages.begin(), Language::Languages.end(), tmp) != Language::Languages.end();
			if (known_lang)
			{
				nc->language = (tmp == "en") ? "" : tmp;
				vars["language"] = tmp.empty() ? "en" : tmp;
				Notify(user, cfg.msg_language, vars);
			}
			else
				Debug("unknown language \"" + tmp + "\" for " + account + ", ignored");
		}

		if (cfg.sync_confirmed && GetField(row, cfg.field_confirmed, tmp))
		{
			if (IsTruthy(tmp))
				nc->Shrink<bool>("UNCONFIRMED");
			else
				nc->Extend<bool>("UNCONFIRMED");
		}

		if (cfg.sync_vhost && GetField(row, cfg.field_vhost, tmp))
		{
			if (tmp.empty())
			{
				if (cfg.clear_vhost && na->HasVHost())
				{
					na->RemoveVHost();
					FOREACH_MOD(OnDeleteVHost, (na));
				}
			}
			else if (tmp != na->GetVHostMask())
			{
				Anope::string vident, host = tmp;
				const auto at = tmp.find('@');
				if (at != Anope::string::npos)
				{
					vident = tmp.substr(0, at);
					host = tmp.substr(at + 1);
				}

				if ((vident.empty() || IRCD->IsIdentValid(vident)) && IRCD->IsHostValid(host))
				{
					na->SetVHost(vident, host, cfg.vhost_creator);
					FOREACH_MOD(OnSetVHost, (na));
					vars["vhost"] = tmp;
					Notify(user, cfg.msg_vhost, vars);
				}
				else
					Log(me) << "sql_authplus: invalid vhost \"" << tmp << "\" for " << account << ", ignored";
			}
		}

		// 6. Local copy of the password (allows logging in if the backend is down).
		if (cfg.cache_password)
		{
			Anope::string enc;
			if (Anope::Encrypt(req->GetPassword(), enc))
				nc->pass = enc;
		}

		if (!deferred.empty())
		{
			PendingIdent p;
			p.when = Anope::CurTime;
			p.ip = req->GetAddress();
			for (const auto *rq : deferred)
				p.rules.push_back(*rq);
			pending_ident[nc->display].push_back(std::move(p));
			Debug("SASL login of " + nc->display + " accepted provisionally: the ident will be checked on arrival");
		}

		Debug("authentication succeeded for " + account);
		req->Success(me, na);
	}
};

/** SQL backend: turns the SQL result into rows. */
class SQLAuthResult final
	: public SQL::Interface
{
	std::unique_ptr<AuthJob> job;

public:
	SQLAuthResult(AuthJob *j) : SQL::Interface(me), job(j) { }

	void OnResult(const SQL::Result &r) override
	{
		Rows rows;
		for (int i = 0; i < r.Rows(); ++i)
			rows.push_back(r.Row(i));
		job->Finish(rows);
		delete this;
	}

	void OnError(const SQL::Result &r) override
	{
		job->Error("error in the authentication query (" + r.GetQuery().query + "): " + r.GetError());
		delete this;
	}
};

// ---- HTTP webhook backend ---------------------------------------------------
//
// The request is a JSON POST built in the main thread. It is sent by a small
// pool of worker threads (libcurl, blocking, with a timeout) so that services
// never freeze. Workers only touch the strings of their HttpJob; the answer
// is handed back to the main thread through a Pipe, where it is processed
// exactly like an SQL result.

struct HttpJob final
{
	std::unique_ptr<AuthJob> auth; // main thread only

	// Copied when the job is created: the config may be reloaded meanwhile.
	std::string url, secret, body;
	long timeout_ms = 5000;
	bool verify_tls = true;

	// Filled in by the worker.
	long status = 0;
	std::string response, error;
};

static void CompleteHttp(HttpJob *j);

class HttpWorkers final
	: public Pipe
{
	std::mutex mtx;
	std::condition_variable cv;
	std::deque<HttpJob *> todo, done;
	std::vector<std::thread> threads;
	std::atomic<bool> stopping { false };

	static size_t OnData(char *ptr, size_t size, size_t nmemb, void *userdata)
	{
		auto *out = static_cast<std::string *>(userdata);
		const size_t n = size * nmemb;
		if (out->size() + n > 1024 * 1024)
			return 0; // answer too large: abort the transfer
		out->append(ptr, n);
		return n;
	}

	/** Aborts the transfers in progress when the module is unloaded. */
	static int OnProgress(void *userdata, curl_off_t, curl_off_t, curl_off_t, curl_off_t)
	{
		return static_cast<HttpWorkers *>(userdata)->stopping ? 1 : 0;
	}

	void Perform(CURL *curl, HttpJob *j)
	{
		curl_easy_reset(curl);

		struct curl_slist *headers = nullptr;
		headers = curl_slist_append(headers, "Content-Type: application/json");
		headers = curl_slist_append(headers, "Accept: application/json");
		if (!j->secret.empty())
			headers = curl_slist_append(headers, ("X-Anope-Secret: " + j->secret).c_str());

		char errbuf[CURL_ERROR_SIZE] = "";
		curl_easy_setopt(curl, CURLOPT_URL, j->url.c_str());
		curl_easy_setopt(curl, CURLOPT_HTTPHEADER, headers);
		curl_easy_setopt(curl, CURLOPT_POST, 1L);
		curl_easy_setopt(curl, CURLOPT_POSTFIELDS, j->body.c_str());
		curl_easy_setopt(curl, CURLOPT_POSTFIELDSIZE, static_cast<long>(j->body.size()));
		curl_easy_setopt(curl, CURLOPT_TIMEOUT_MS, j->timeout_ms);
		curl_easy_setopt(curl, CURLOPT_CONNECTTIMEOUT_MS, j->timeout_ms);
		curl_easy_setopt(curl, CURLOPT_NOSIGNAL, 1L); // mandatory in threads
		curl_easy_setopt(curl, CURLOPT_FOLLOWLOCATION, 0L);
#if LIBCURL_VERSION_NUM >= 0x075500
		curl_easy_setopt(curl, CURLOPT_PROTOCOLS_STR, "http,https");
#else
		curl_easy_setopt(curl, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
#endif
		curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, j->verify_tls ? 1L : 0L);
		curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, j->verify_tls ? 2L : 0L);
		curl_easy_setopt(curl, CURLOPT_USERAGENT, "Anope-sql_authplus/1.1");
		curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, OnData);
		curl_easy_setopt(curl, CURLOPT_WRITEDATA, &j->response);
		curl_easy_setopt(curl, CURLOPT_ERRORBUFFER, errbuf);
		curl_easy_setopt(curl, CURLOPT_NOPROGRESS, 0L);
		curl_easy_setopt(curl, CURLOPT_XFERINFOFUNCTION, OnProgress);
		curl_easy_setopt(curl, CURLOPT_XFERINFODATA, this);

		const CURLcode res = curl_easy_perform(curl);
		if (res != CURLE_OK)
			j->error = *errbuf ? errbuf : curl_easy_strerror(res);
		else
			curl_easy_getinfo(curl, CURLINFO_RESPONSE_CODE, &j->status);

		curl_slist_free_all(headers);

		// The body contains the password: do not leave it lying in memory.
		std::fill(j->body.begin(), j->body.end(), '\0');
		std::fill(j->secret.begin(), j->secret.end(), '\0');
	}

	void Worker()
	{
		CURL *curl = curl_easy_init();
		for (;;)
		{
			HttpJob *j;
			{
				std::unique_lock<std::mutex> lock(mtx);
				cv.wait(lock, [this] { return stopping || !todo.empty(); });
				if (stopping)
					break;
				j = todo.front();
				todo.pop_front();
			}

			if (curl)
				Perform(curl, j);
			else
				j->error = "curl_easy_init() failed";

			{
				std::lock_guard<std::mutex> lock(mtx);
				done.push_back(j);
			}
			this->Notify(); // wakes up the main thread (OnNotify)
		}
		if (curl)
			curl_easy_cleanup(curl);
	}

public:
	HttpWorkers(unsigned count)
	{
		for (unsigned i = 0; i < std::max(count, 1U); ++i)
			threads.emplace_back(&HttpWorkers::Worker, this);
	}

	size_t Size() const { return threads.size(); }

	~HttpWorkers() override
	{
		{
			std::lock_guard<std::mutex> lock(mtx);
			stopping = true;
		}
		cv.notify_all();
		// Requests in progress are aborted by OnProgress.
		for (auto &t : threads)
			t.join();

		// Logins still waiting fail (deleting the AuthJob releases the request).
		for (auto *j : todo)
			delete j;
		for (auto *j : done)
			delete j;
	}

	void Submit(HttpJob *j)
	{
		{
			std::lock_guard<std::mutex> lock(mtx);
			todo.push_back(j);
		}
		cv.notify_one();
	}

	void OnNotify() override
	{
		std::deque<HttpJob *> finished;
		{
			std::lock_guard<std::mutex> lock(mtx);
			finished.swap(done);
		}
		for (auto *j : finished)
		{
			CompleteHttp(j);
			delete j;
		}
	}
};

namespace
{
	/** Converts a JSON object into a row. Strings are kept as they are,
	 *  true/false become "true"/"false", numbers their text, null and
	 *  nested arrays/objects are ignored (the column is "missing"). */
	bool JsonToRow(yyjson_val *obj, Row &row)
	{
		if (!yyjson_is_obj(obj))
			return false;

		size_t idx, max;
		yyjson_val *key, *val;
		yyjson_obj_foreach(obj, idx, max, key, val)
		{
			const Anope::string k(yyjson_get_str(key), yyjson_get_len(key));
			if (yyjson_is_str(val))
				row[k] = Anope::string(yyjson_get_str(val), yyjson_get_len(val));
			else if (yyjson_is_bool(val))
				row[k] = yyjson_get_bool(val) ? "true" : "false";
			else if (yyjson_is_uint(val))
				row[k] = Anope::ToString(yyjson_get_uint(val));
			else if (yyjson_is_sint(val))
				row[k] = Anope::ToString(yyjson_get_sint(val));
			else if (yyjson_is_real(val))
				row[k] = Anope::ToString(yyjson_get_real(val));
		}
		return true;
	}

	/** Answer of the webhook:
	 *    200 + {...}        one row
	 *    200 + [{...}, ...] several rows (the first one whose password matches wins)
	 *    200 + null / []    no rows: unknown account or wrong password
	 *    404                same as no rows
	 *    anything else      error (msg_error is sent, the login fails)
	 */
	void ParseAnswer(HttpJob *j)
	{
		AuthJob *auth = j->auth.get();

		if (!j->error.empty())
			return auth->Error("webhook " + Anope::string(j->url) + " unreachable: " + Anope::string(j->error));

		if (j->status == 404)
		{
			Debug("webhook answered 404 for " + auth->GetAccount());
			return auth->Finish({});
		}

		if (j->status != 200)
			return auth->Error("webhook " + Anope::string(j->url) + " answered HTTP " + Anope::ToString(j->status) + " for " + auth->GetAccount());

		yyjson_doc *doc = yyjson_read(j->response.data(), j->response.size(), YYJSON_READ_ALLOW_INVALID_UNICODE);
		if (!doc)
			return auth->Error("webhook " + Anope::string(j->url) + ": the answer is not valid JSON");

		Rows rows;
		bool ok = true;
		yyjson_val *root = yyjson_doc_get_root(doc);
		if (yyjson_is_obj(root))
		{
			rows.emplace_back();
			JsonToRow(root, rows.back());
		}
		else if (yyjson_is_arr(root))
		{
			size_t idx, max;
			yyjson_val *item;
			yyjson_arr_foreach(root, idx, max, item)
			{
				Row r;
				if (JsonToRow(item, r))
					rows.push_back(std::move(r));
			}
		}
		else if (!yyjson_is_null(root))
			ok = false;
		yyjson_doc_free(doc);

		if (!ok)
			return auth->Error("webhook " + Anope::string(j->url) + ": the answer must be a JSON object, an array or null");

		Debug("webhook answered " + Anope::ToString(rows.size()) + " row(s) for " + auth->GetAccount());
		auth->Finish(rows);
	}
}

static void CompleteHttp(HttpJob *j)
{
	ParseAnswer(j);
}

/** Builds the JSON body sent to the webhook. Unknown values are null. */
static std::string BuildWebhookBody(User *u, IdentifyRequest *req, const Anope::string &sasl_uid, const SaslUserInfo *info)
{
	yyjson_mut_doc *doc = yyjson_mut_doc_new(nullptr);
	yyjson_mut_val *root = yyjson_mut_obj(doc);
	yyjson_mut_doc_set_root(doc, root);

	auto str = [&](const char *key, const Anope::string &value) {
		yyjson_mut_obj_add_strncpy(doc, root, key, value.c_str(), value.length());
	};
	auto opt = [&](const char *key, bool known, const Anope::string &value) {
		if (known)
			str(key, value);
		else
			yyjson_mut_obj_add_null(doc, root, key);
	};

	const bool sasl = !u && !sasl_uid.empty();
	const bool userinfo = info && info->userinfo;

	str("source", u ? "identify" : (sasl ? "sasl" : "other"));
	str("module", req->GetOwner() ? req->GetOwner()->name : "");
	str("account", req->GetAccount());
	str("password", req->GetPassword());
	const Anope::string ip = !req->GetAddress().empty() ? req->GetAddress() : (u ? u->ip.addr() : "");
	opt("ip", !ip.empty(), ip);
	opt("uid", u || sasl, u ? u->GetUID() : sasl_uid);
	opt("nick", u || (userinfo && !info->nick.empty()), u ? u->nick : (info ? info->nick : ""));
	opt("ident", u || userinfo, u ? u->GetIdent() : (info ? info->ident : ""));
	opt("host", u, u ? u->host : "");
	opt("realname", u || (userinfo && !info->realname.empty()), u ? u->realname : (info ? info->realname : ""));
	opt("server", u && u->server, u && u->server ? u->server->GetName() : "");
	opt("certfp", u || info, u ? u->fingerprint : (info ? info->certfp : ""));

	if (u || userinfo)
		yyjson_mut_obj_add_bool(doc, root, "webirc", u ? webirc_uids.count(u->GetUID()) > 0 : info->webirc);
	else
		yyjson_mut_obj_add_null(doc, root, "webirc");

	if (u)
		yyjson_mut_obj_add_bool(doc, root, "tls", u->IsSecurelyConnected());
	else if (userinfo && info->tls >= 0)
		yyjson_mut_obj_add_bool(doc, root, "tls", info->tls == 1);
	else
		yyjson_mut_obj_add_null(doc, root, "tls");

	size_t len = 0;
	char *json = yyjson_mut_write(doc, YYJSON_WRITE_ALLOW_INVALID_UNICODE, &len);
	std::string out = json ? std::string(json, len) : std::string("{}");
	if (json)
	{
		std::fill(json, json + len, '\0');
		free(json);
	}
	yyjson_mut_doc_free(doc);
	return out;
}

class ModuleSQLAuthPlus final
	: public Module
{
	// Snapshot taken before a command to detect what it changed.
	struct Snapshot final
	{
		Reference<NickCore> nc;
		Anope::string pass, email, plain;
		bool active = false;
	} snap;

	static NickCore *TargetOf(CommandSource &source, Command *command, const std::vector<Anope::string> &params)
	{
		if (command->name.find("/saset/") != Anope::string::npos)
		{
			if (params.empty())
				return nullptr;
			NickAlias *na = NickAlias::Find(params[0]);
			return na ? *na->nc : nullptr;
		}
		if (command->name == "nickserv/confirm/email" && !params.empty() && params[0][0] == '@')
		{
			NickAlias *na = NickAlias::Find(params[0].substr(1));
			return na ? *na->nc : nullptr;
		}
		return source.GetAccount();
	}

	/** Worker threads of the webhook (created when webhook_url is set). */
	std::unique_ptr<HttpWorkers> http;

public:
	ModuleSQLAuthPlus(const Anope::string &modname, const Anope::string &creator)
		: Module(modname, creator, THIRD)
	{
		me = this;
		ModuleManager::SetPriority(this, I_OnUserLogin, PRIORITY_LAST);
		this->SetAuthor("Madrix");
		this->SetVersion("1.1.0");
		curl_global_init(CURL_GLOBAL_DEFAULT);
	}

	~ModuleSQLAuthPlus() override
	{
		// Stops the threads and fails the logins still waiting, while the
		// IdentifyRequests are still valid.
		http.reset();
		curl_global_cleanup();
	}

	void OnReload(Configuration::Conf &conf) override
	{
		const auto &b = conf.GetModule(this);
		AuthConfig c;

		c.engine          = b.Get<const Anope::string>("engine");
		c.query           = b.Get<const Anope::string>("query");
		c.query_register  = b.Get<const Anope::string>("query_register");
		c.query_confirm   = b.Get<const Anope::string>("query_confirm");
		c.query_password  = b.Get<const Anope::string>("query_password");
		c.query_email     = b.Get<const Anope::string>("query_email");
		c.query_drop      = b.Get<const Anope::string>("query_drop");
		c.query_identify  = b.Get<const Anope::string>("query_identify");
		c.query_display   = b.Get<const Anope::string>("query_display");

		c.webhook_url        = b.Get<const Anope::string>("webhook_url");
		c.webhook_secret     = b.Get<const Anope::string>("webhook_secret");
		c.webhook_timeout    = b.Get<time_t>("webhook_timeout", "5s");
		c.webhook_threads    = b.Get<unsigned>("webhook_threads", "2");
		c.webhook_verify_tls = b.Get<bool>("webhook_verify_tls", "yes");
		c.field_deny         = b.Get<const Anope::string>("field_deny", "deny");
		if (c.webhook_timeout <= 0)
			c.webhook_timeout = 5;
		if (c.webhook_threads < 1 || c.webhook_threads > 32)
			throw ConfigException("sql_authplus: webhook_threads must be between 1 and 32");

		const bool writes = !c.query_register.empty() || !c.query_confirm.empty() || !c.query_password.empty()
			|| !c.query_email.empty() || !c.query_drop.empty() || !c.query_identify.empty() || !c.query_display.empty();

		if (c.webhook_url.empty())
		{
			if (c.engine.empty())
				throw ConfigException("sql_authplus: the engine option is required (or set webhook_url)");
			if (c.query.empty())
				throw ConfigException("sql_authplus: the query option is required (or set webhook_url)");
		}
		else
		{
			if (c.webhook_url.find_ci("http://") != 0 && c.webhook_url.find_ci("https://") != 0)
				throw ConfigException("sql_authplus: webhook_url must start with http:// or https://");
			if (writes && c.engine.empty())
				throw ConfigException("sql_authplus: the query_* write queries need the engine option");
		}

		// Password check methods: password { field = "..."; hash = "..." }
		for (const auto &[_, blk] : b.GetBlocks("password"))
		{
			const auto field = blk.Get<const Anope::string>("field");
			const auto hash = blk.Get<const Anope::string>("hash", "plain");
			if (field.empty())
				throw ConfigException("sql_authplus: a password{} block has no field option");
			c.passwords.emplace_back(field, hash);
		}

		// Compatibility with password_hash / password_field from sql_authentication.
		const auto legacy_hash = b.Get<const Anope::string>("password_hash");
		if (!legacy_hash.empty())
			c.passwords.emplace_back(b.Get<const Anope::string>("password_field", "password"), legacy_hash);

		// Access conditions: require { field = "..."; equals = "..."; message = "..." }
		for (const auto &[_, blk] : b.GetBlocks("require"))
		{
			AccessRule rq;
			rq.field = blk.Get<const Anope::string>("field");
			if (rq.field.empty())
				throw ConfigException("sql_authplus: a require{} block has no field option");

			static const std::pair<const char *, AccessRule::Op> ops[] = {
				{ "equals", AccessRule::EQUALS }, { "not_equals", AccessRule::NOT_EQUALS },
				{ "match", AccessRule::MATCH },   { "not_match", AccessRule::NOT_MATCH },
			};
			int found = 0;
			for (const auto &[name, op] : ops)
			{
				const auto &items = blk.GetItems();
				if (items.find(name) != items.end())
				{
					rq.op = op;
					rq.value = blk.Get<const Anope::string>(name);
					++found;
				}
			}
			const auto is = blk.Get<const Anope::string>("is");
			if (!is.empty())
			{
				++found;
				if (is.equals_ci("empty"))          rq.op = AccessRule::EMPTY;
				else if (is.equals_ci("not_empty")) rq.op = AccessRule::NOT_EMPTY;
				else if (is.equals_ci("true"))      rq.op = AccessRule::TRUE_;
				else if (is.equals_ci("false"))     rq.op = AccessRule::FALSE_;
				else throw ConfigException("sql_authplus: require{} is = \"" + is + "\" is unknown (empty, not_empty, true, false)");
			}
			if (found != 1)
				throw ConfigException("sql_authplus: the require{} block on \"" + rq.field + "\" must have exactly one of equals, not_equals, match, not_match, is");

			rq.message = blk.Get<const Anope::string>("message");
			spacesepstream(blk.Get<const Anope::string>("except_ident")).GetTokens(rq.except_ident);
			rq.except_webirc = blk.Get<bool>("except_webirc", "no");
			const auto sasl = blk.Get<const Anope::string>("except_sasl", (rq.except_ident.empty() && !rq.except_webirc) ? "no" : "ident");
			if (sasl.equals_ci("ident") || sasl.equals_ci("later"))
			{
				if (rq.except_ident.empty() && !rq.except_webirc)
					throw ConfigException("sql_authplus: require{} on \"" + rq.field + "\": except_sasl = ident only makes sense with except_ident or except_webirc");
				rq.except_sasl = AccessRule::SASL_IDENT;
			}
			else if (sasl.equals_ci("no") || sasl.equals_ci("non") || sasl.equals_ci("false") || sasl == "0")
				rq.except_sasl = AccessRule::SASL_CHECK;
			else
				throw ConfigException("sql_authplus: require{} on \"" + rq.field + "\": except_sasl = \"" + sasl + "\" is not accepted (valid values: no, ident). Exempting SASL altogether is not possible.");
			c.rules.push_back(rq);
		}

		c.write_hash = b.Get<const Anope::string>("write_hash", legacy_hash.equals_ci("plain") ? "" : legacy_hash);

		c.field_account        = b.Get<const Anope::string>("field_account", "account");
		c.field_email          = b.Get<const Anope::string>("field_email", "email");
		c.field_vhost          = b.Get<const Anope::string>("field_vhost", "vhost");
		c.field_language       = b.Get<const Anope::string>("field_language", "language");
		c.field_suspended      = b.Get<const Anope::string>("field_suspended", "suspended");
		c.field_suspend_reason = b.Get<const Anope::string>("field_suspend_reason", "suspend_reason");
		c.field_confirmed      = b.Get<const Anope::string>("field_confirmed", "confirmed");

		c.create_accounts = b.Get<bool>("create_accounts", "yes");
		c.sync_email      = b.Get<bool>("sync_email", "yes");
		c.sync_vhost      = b.Get<bool>("sync_vhost", "yes");
		c.sync_language   = b.Get<bool>("sync_language", "yes");
		c.sync_confirmed  = b.Get<bool>("sync_confirmed", "yes");
		c.clear_vhost     = b.Get<bool>("clear_vhost", "no");
		c.cache_password  = b.Get<bool>("cache_password", "no");
		c.protect_expire  = b.Get<bool>("protect_expire", "yes");
		c.oper_bypass     = b.Get<bool>("oper_bypass", "no");
		c.debug           = b.Get<bool>("debug", "no");
		c.vhost_creator   = b.Get<const Anope::string>("vhost_creator", "SQL");

		c.msg_created   = b.Get<const Anope::string>("msg_created", "Your account \002{account}\002 has been successfully created.");
		c.msg_email     = b.Get<const Anope::string>("msg_email", "Your email address has been updated to \002{email}\002.");
		c.msg_vhost     = b.Get<const Anope::string>("msg_vhost", "");
		c.msg_language  = b.Get<const Anope::string>("msg_language", "");
		c.msg_suspended = b.Get<const Anope::string>("msg_suspended", "This account is suspended: {reason}");
		c.msg_error     = b.Get<const Anope::string>("msg_error", "");
		c.msg_denied    = b.Get<const Anope::string>("msg_denied", "You are not allowed to log in to this account.");

		// Compatibility with the sql_authentication options.
		const auto legacy = b.Get<const Anope::string>("disable_reason");
		if (!legacy.empty())
		{
			c.blocked["nickserv/register"] = legacy;
			c.blocked["nickserv/group"] = legacy;
		}
		const auto legacy_email = b.Get<const Anope::string>("disable_email_reason");
		if (!legacy_email.empty())
			c.blocked["nickserv/set/email"] = legacy_email;

		// block { command = "..."; reason = "..." }
		for (const auto &[_, blk] : b.GetBlocks("block"))
		{
			const auto cmd = blk.Get<const Anope::string>("command");
			if (cmd.empty())
				throw ConfigException("sql_authplus: a block{} block has no command option");
			c.blocked[cmd] = blk.Get<const Anope::string>("reason", "This command is disabled.");
		}

		cfg = std::move(c);
		sqlprov.SetServiceName(cfg.engine);

		if (!cfg.webhook_url.empty() && !http)
			http = std::make_unique<HttpWorkers>(cfg.webhook_threads);
		else if (http && http->Size() != cfg.webhook_threads)
			Log(this) << "sql_authplus: webhook_threads changed, it takes effect at the next MODRELOAD";
		if (!cfg.write_hash.empty())
			writehash.SetServiceName(cfg.write_hash);
	}

	// ---- Authentication ------------------------------------------------

	void OnCheckAuthentication(User *u, IdentifyRequest *req) override
	{
		// SASL: what is known about the session (sasl-userinfo, certfp).
		const SaslUserInfo *sinfo = nullptr;
		if (!u && !current_sasl_uid.empty())
		{
			auto it = sasl_userinfo.find(current_sasl_uid);
			if (it != sasl_userinfo.end() && Anope::CurTime - it->second.when <= PENDING_TTL)
				sinfo = &it->second;
		}
		// Only the "I" message makes the ident known.
		const SaslUserInfo *info = sinfo && sinfo->userinfo ? sinfo : nullptr;
		if (info)
			Debug("SASL of " + req->GetAccount() + ": ident \"" + info->ident + "\"" + (info->webirc ? ", through WEBIRC" : ""));

		if (!cfg.webhook_url.empty())
		{
			if (!http)
				return;

			auto *j = new HttpJob();
			j->url = cfg.webhook_url.str();
			j->secret = cfg.webhook_secret.str();
			j->timeout_ms = static_cast<long>(cfg.webhook_timeout) * 1000;
			j->verify_tls = cfg.webhook_verify_tls;
			j->body = BuildWebhookBody(u, req, u ? "" : current_sasl_uid, sinfo);
			j->auth = std::make_unique<AuthJob>(u, req, info);
			http->Submit(j);
			Debug("checking authentication of " + req->GetAccount() + " with the webhook");
			return;
		}

		if (!sqlprov)
		{
			Log(this) << "sql_authplus: SQL engine " << cfg.engine << " not found";
			return;
		}

		Vars v;
		AddUser(v, u);
		v['a'] = req->GetAccount();
		v['p'] = req->GetPassword();
		v['i'] = req->GetAddress().str();
		if (info)
			v['u'] = info->ident;

		sqlprov->Run(new SQLAuthResult(new AuthJob(u, req, info)), Build(cfg.query, v));
		Debug("checking authentication of " + req->GetAccount());
	}

	// ---- Command blocking and change detection ------------------------

	EventReturn OnPreCommand(CommandSource &source, Command *command, std::vector<Anope::string> &params) override
	{
		auto it = cfg.blocked.find(command->name);
		if (it != cfg.blocked.end() && !(cfg.oper_bypass && source.IsServicesOper()))
		{
			source.Reply(it->second);
			return EVENT_STOP;
		}

		snap = Snapshot();
		const bool pw = command->name == "nickserv/set/password" || command->name == "nickserv/saset/password";
		const bool tracked = pw
			|| command->name == "nickserv/set/email" || command->name == "nickserv/saset/email"
			|| command->name == "nickserv/confirm/email";

		if (tracked && (!cfg.query_password.empty() || !cfg.query_email.empty()))
		{
			NickCore *nc = TargetOf(source, command, params);
			if (nc)
			{
				snap.nc = nc;
				snap.pass = nc->pass;
				snap.email = nc->email;
				snap.active = true;
				if (pw && !params.empty())
					snap.plain = params.back();
			}
		}
		return EVENT_CONTINUE;
	}

	void OnPostCommand(CommandSource &source, Command *command, const std::vector<Anope::string> &params) override
	{
		if (!snap.active || !snap.nc)
			return;

		NickCore *nc = *snap.nc;
		User *u = source.GetUser();

		if (!cfg.query_password.empty() && nc->pass != snap.pass)
		{
			Vars v;
			AddUser(v, u);
			v['a'] = nc->display;
			v['p'] = snap.plain;
			v['H'] = HashForWrite(snap.plain);
			v['x'] = nc->pass;
			v['o'] = source.GetNick();
			RunWrite("query_password", Build(cfg.query_password, v));
		}

		if (!cfg.query_email.empty() && nc->email != snap.email)
		{
			Vars v;
			AddUser(v, u);
			v['a'] = nc->display;
			v['e'] = nc->email;
			v['E'] = snap.email;
			v['o'] = source.GetNick();
			RunWrite("query_email", Build(cfg.query_email, v));
		}

		snap = Snapshot();
	}

	// ---- Write queries to the database --------------------------------

	void OnNickRegister(User *u, NickAlias *na, const Anope::string &pass) override
	{
		if (creating_account || cfg.query_register.empty())
			return;

		Vars v;
		AddUser(v, u);
		v['a'] = na->nick;
		v['p'] = pass;
		v['H'] = HashForWrite(pass);
		v['x'] = na->nc->pass;
		v['e'] = na->nc->email;
		v['c'] = na->nc->HasExt("UNCONFIRMED") ? "0" : "1";
		RunWrite("query_register", Build(cfg.query_register, v));
	}

	void OnNickConfirm(User *u, NickCore *nc) override
	{
		if (cfg.query_confirm.empty())
			return;

		Vars v;
		AddUser(v, u);
		v['a'] = nc->display;
		v['e'] = nc->email;
		RunWrite("query_confirm", Build(cfg.query_confirm, v));
	}

	void OnNickDrop(CommandSource &source, NickAlias *na) override
	{
		if (cfg.query_drop.empty())
			return;

		Vars v;
		AddUser(v, source.GetUser());
		v['a'] = na->nick;
		v['d'] = na->nc->display;
		v['g'] = na->nick.equals_ci(na->nc->display) && na->nc->aliases->size() <= 1 ? "1" : "0";
		v['o'] = source.GetNick();
		RunWrite("query_drop", Build(cfg.query_drop, v));
	}

	void OnNickIdentify(User *u) override
	{
		if (cfg.query_identify.empty() || !u->Account())
			return;

		Vars v;
		AddUser(v, u);
		v['a'] = u->Account()->display;
		RunWrite("query_identify", Build(cfg.query_identify, v));
	}

	void OnChangeCoreDisplay(NickCore *nc, const Anope::string &newdisplay) override
	{
		if (cfg.query_display.empty())
			return;

		Vars v;
		AddUser(v, nullptr);
		v['a'] = newdisplay;
		v['d'] = nc->display;
		RunWrite("query_display", Build(cfg.query_display, v));
	}

	// ---- Deferred ident check after a SASL login ------------------------
	//
	// Without sasl-userinfo, Anope does not know the ident during SASL. It is
	// checked when the IRC server introduces the user, BEFORE Anope logs them
	// in: if not exempt, the user arrives logged out (so no +r, no vhost, no
	// autojoin) and the IRC server is told about the logout.

	/** Removes and returns the pending SASL login for this account. */
	static bool TakePending(const Anope::string &account, const Anope::string &ip, PendingIdent &out)
	{
		auto it = pending_ident.find(account);
		if (it == pending_ident.end())
			return false;

		auto &list = it->second;
		list.erase(std::remove_if(list.begin(), list.end(), [](const PendingIdent &p) {
			return Anope::CurTime - p.when > PENDING_TTL;
		}), list.end());

		auto match = std::find_if(list.begin(), list.end(), [&ip](const PendingIdent &p) {
			return ip.empty() || p.ip.empty() || p.ip == ip;
		});
		const bool found = match != list.end();
		if (found)
		{
			out = std::move(*match);
			list.erase(match);
		}
		if (list.empty())
			pending_ident.erase(it);
		return found;
	}

	/** First deferred condition this ident is not exempted from. */
	static const AccessRule *FirstUnexempted(const PendingIdent &p, const Anope::string &ident, bool webirc)
	{
		for (const auto &rq : p.rules)
		{
			if (!IsExempt(rq, ident, webirc))
				return &rq;
		}
		return nullptr;
	}

	struct Rejected final
	{
		Anope::string account, field, message;
	};
	Anope::map<Rejected> rejected; // by UID, until the user is created

	void Reject(User *u, const Rejected &r)
	{
		Log(this) << "sql_authplus: " << u->GetMask() << " logged in to account " << r.account
			<< " with SASL but the condition on \"" << r.field << "\" is not met and the ident is not exempt: login refused";
		IRCD->SendLogout(u);

		// When SASL succeeded, Anope already sent the account's vhost to the IRC
		// server: remove it so the refused user gets their normal host back.
		NickAlias *na = NickAlias::Find(r.account);
		if (na && na->HasVHost() && !u->vhost.empty() && u->vhost.equals_ci(na->GetVHostHost()))
		{
			IRCD->SendVHostDel(u);
			u->vhost.clear();
			u->UpdateHost();
		}

		Notify(u, r.message, { { "account", r.account }, { "field", r.field } });
	}

	EventReturn OnMessage(MessageSource &source, Anope::string &command, std::vector<Anope::string> &params, Anope::map<Anope::string> &tags) override
	{
		current_sasl_uid.clear();

		// SASL <services> <uid> <type> <data...>
		if (command.equals_cs("SASL") && params.size() >= 3)
		{
			if (params[2] == "I" && params.size() >= 4)
			{
				// Message from the UnrealIRCd module sasl-userinfo: keep it to ourselves.
				// I <ident|*> <webirc 0|1> [<tls 0|1> <nick|*> :<realname>]
				PurgeSaslInfo();
				auto &info = sasl_userinfo[params[1]];
				info.userinfo = true;
				info.ident = params[3] == "*" ? "" : params[3];
				info.webirc = params.size() >= 5 && params[4] == "1";
				info.tls = params.size() >= 6 ? (params[5] == "1" ? 1 : 0) : -1;
				info.nick = params.size() >= 7 && params[6] != "*" ? params[6] : "";
				info.realname = params.size() >= 8 ? params[7] : "";
				info.when = Anope::CurTime;
				return EVENT_STOP;
			}
			// Standard UnrealIRCd message: S <mechanism> [<certfp>]
			if (params[2] == "S" && params.size() >= 5 && !params[4].empty())
			{
				PurgeSaslInfo();
				auto &info = sasl_userinfo[params[1]];
				info.certfp = params[4];
				if (!info.when)
					info.when = Anope::CurTime;
			}
			current_sasl_uid = params[1];
			if (params[2] == "D")
				sasl_userinfo.erase(params[1]);
			return EVENT_CONTINUE;
		}

		// UnrealIRCd: WEBIRC status (s2s-md/webirc tag on UID, or MD client <uid> webirc).
		if (command.equals_cs("UID") && params.size() >= 12)
		{
			if (tags.find("s2s-md/webirc") != tags.end())
				webirc_uids.insert(params[5]);
		}
		else if (command.equals_cs("MD") && params.size() >= 3 && params[0].equals_cs("client") && params[2].equals_cs("webirc"))
		{
			if (params.size() >= 4 && !params[3].empty())
				webirc_uids.insert(params[1]);
			else
				webirc_uids.erase(params[1]);
		}

		if (pending_ident.empty())
			return EVENT_CONTINUE;

		// UnrealIRCd: UID nick hops ts ident host uid account umodes vhost cloak ip :realname
		if (command.equals_cs("UID") && params.size() >= 12)
		{
			Anope::string &account = params[6];
			if (account == "0" || account == "*" || account.is_pos_number_only())
				return EVENT_CONTINUE;

			NickAlias *na = NickAlias::Find(account);
			PendingIdent p;
			if (!na || !TakePending(na->nc->display, "", p))
				return EVENT_CONTINUE;

			const bool webirc = webirc_uids.count(params[5]) > 0;
			const AccessRule *rq = FirstUnexempted(p, params[3], webirc);
			if (!rq)
			{
				Debug("ident " + params[3] + " checked after SASL for " + na->nc->display + ": access granted");
				return EVENT_CONTINUE;
			}

			rejected[params[5]] = { na->nc->display, rq->field, rq->message.empty() ? cfg.msg_denied : rq->message };
			account = "0"; // Anope will introduce the user logged out
			return EVENT_CONTINUE;
		}

		// InspIRCd: METADATA <uid> accountname :<account>  (sent after UID)
		if (command.equals_cs("METADATA") && params.size() >= 3 && params[1].equals_cs("accountname") && !params[2].empty())
		{
			User *u = User::Find(params[0]);
			NickAlias *na = NickAlias::Find(params[2]);
			PendingIdent p;
			if (!u || !na || !TakePending(na->nc->display, u->ip.addr(), p))
				return EVENT_CONTINUE;

			const AccessRule *rq = FirstUnexempted(p, u->GetIdent(), webirc_uids.count(u->GetUID()) > 0);
			if (!rq)
			{
				Debug("ident of " + u->GetMask() + " checked after SASL: access granted");
				return EVENT_CONTINUE;
			}

			Reject(u, { na->nc->display, rq->field, rq->message.empty() ? cfg.msg_denied : rq->message });
			return EVENT_STOP; // Anope ignores the login
		}

		return EVENT_CONTINUE;
	}

	static void PurgeSaslInfo()
	{
		for (auto it = sasl_userinfo.begin(); it != sasl_userinfo.end(); )
		{
			if (Anope::CurTime - it->second.when > PENDING_TTL)
				it = sasl_userinfo.erase(it);
			else
				++it;
		}
	}

	void OnUserQuit(User *u, const Anope::string &msg) override
	{
		webirc_uids.erase(u->GetUID());
	}

	void OnUserConnect(User *u, bool &exempt) override
	{
		auto it = rejected.find(u->GetUID());
		if (it == rejected.end())
			return;
		const Rejected r = it->second;
		rejected.erase(it);
		Reject(u, r);
	}

	/** Safety net for other protocols: check after the fact.
	 *  This handler runs LAST (see the constructor) so that other modules
	 *  never see a null account. */
	void OnUserLogin(User *u) override
	{
		PendingIdent p;
		if (!TakePending(u->Account()->display, u->ip.addr(), p))
			return;

		const AccessRule *rq = FirstUnexempted(p, u->GetIdent(), webirc_uids.count(u->GetUID()) > 0);
		if (!rq)
		{
			Debug("ident of " + u->GetMask() + " checked after SASL: access granted");
			return;
		}

		Reject(u, { u->Account()->display, rq->field, rq->message.empty() ? cfg.msg_denied : rq->message });
		u->Logout();
		BotInfo *NickServ = Config->GetClient("NickServ");
		if (NickServ && u->HasMode("REGISTERED"))
			u->RemoveMode(NickServ, "REGISTERED");
	}

	// ---- Expiry ---------------------------------------------------------

	void OnPreNickExpire(NickAlias *na, bool &expire) override
	{
		// If the display nick of a group expired, a ghost account would remain
		// that nobody could identify to any more.
		if (cfg.protect_expire && na->nick == na->nc->display && na->nc->aliases->size() > 1)
			expire = false;
	}
};

MODULE_INIT(ModuleSQLAuthPlus)
