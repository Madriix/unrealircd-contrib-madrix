/*
 * ns_info_realname - Show the real name (GECOS) in /NickServ INFO
 * For Anope 2.1.x (tested against 2.1.29)
 *
 * Author: Madrix - https://github.com/Madriix/unrealircd-contrib-madrix
 *
 * - If the nick owner is online and identified: shows their current real name.
 * - Otherwise: shows the last known real name (stored in the database).
 *
 * Configuration (modules.conf):
 *
 *   module
 *   {
 *       name = "ns_info_realname"
 *
 *       # If "yes", only the nick owner and opers with the
 *       # nickserv/auspex privilege can see the real name.
 *       # Default: "no" (visible to everyone).
 *       hidden = no
 *   }
 */

#include "module.h"

class NSInfoRealname final
	: public Module
{
	/* Last known real name, stored on the NickAlias and saved to the database */
	SerializableExtensibleItem<Anope::string> last_realname;

	/* Store the user's real name on their nick if they are its identified owner */
	void Store(User *u)
	{
		if (!u || u->realname.empty())
			return;

		NickAlias *na = NickAlias::Find(u->nick);
		if (!na || na->nc != u->Account())
			return;

		last_realname.Set(na, u->realname);
	}

public:
	NSInfoRealname(const Anope::string &modname, const Anope::string &creator)
		: Module(modname, creator, THIRD)
		, last_realname(this, "ns_last_realname")
	{
		this->SetAuthor("Madrix");
		this->SetVersion("1.0.0");
	}

	void OnNickIdentify(User *u) override
	{
		Store(u);
	}

	void OnUserLogin(User *u) override
	{
		Store(u);
	}

	void OnUserNickChange(User *u, const Anope::string &oldnick) override
	{
		Store(u);
	}

	void OnUserQuit(User *u, const Anope::string &msg) override
	{
		Store(u);
	}

	void OnNickInfo(CommandSource &source, NickAlias *na, InfoFormatter &info, bool show_hidden) override
	{
		bool hidden = Config->GetModule(this).Get<bool>("hidden", "no");
		if (hidden && !show_hidden)
			return;

		/* Is the owner online? If so, show the current real name */
		User *u = User::Find(na->nick, true);
		if (u && u->Account() == na->nc && !u->realname.empty())
		{
			last_realname.Set(na, u->realname);
			info[_("Real name")] = u->realname;
			return;
		}

		const Anope::string *rn = last_realname.Get(na);
		if (rn && !rn->empty())
			info[_("Last real name")] = *rn;
	}
};

MODULE_INIT(NSInfoRealname)
