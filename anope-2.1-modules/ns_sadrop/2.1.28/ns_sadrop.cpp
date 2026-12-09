/*
 * ns_sadrop 1.0 - Anope 2.1.x - Tested on Anope 2.1.28
 *
 * Allows a Services Operator to drop a nickname, or a whole group
 * (NickServ account + all grouped nicknames), without a confirmation code.
 *
 *   /msg NickServ SADROP <nick>        -> drops only this nickname
 *   /msg NickServ SADROP <nick> ALL    -> drops the nickname's whole group
 *
 * Configuration (nickserv.conf or modules.conf):
 *
 *   module { name = "ns_sadrop" }
 *   command { service = "NickServ"; name = "SADROP"; command = "nickserv/sadrop"; permission = "nickserv/sadrop"; }
 *
 * Privileges (in opertype, services.conf):
 *   nickserv/sadrop        -> use the command
 *   nickserv/sadrop/oper   -> allowed to drop a Services Operator's account
 *
 */

#include "module.h"

class CommandNSSADrop final
	: public Command
{
public:
	CommandNSSADrop(Module *creator)
		: Command(creator, "nickserv/sadrop", 1, 2)
	{
		this->SetDesc(_("Forcefully drop a nickname or a whole group"));
		this->SetSyntax(_("\037nickname\037 [ALL]"));
	}

	void Execute(CommandSource &source, const std::vector<Anope::string> &params) override
	{
		const Anope::string &nick = params[0];
		const bool all = params.size() > 1 && params[1].equals_ci("ALL");

		if (params.size() > 1 && !all)
		{
			this->OnSyntaxError(source, params[1]);
			return;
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
			const bool last = nc->aliases->size() <= 1;

			FOREACH_MOD(OnNickDrop, (source, na));
			Log(LOG_ADMIN, source, this) << "to drop nickname " << dropped
				<< " (group: " << nc->display << ")" << (last ? " [last nickname of the group]" : "");

			delete na;
			source.Reply(_("Nickname \002%s\002 has been dropped."), dropped.c_str());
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
		for (auto *a : aliases)
			list += (list.empty() ? "" : ", ") + a->nick;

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
			"Examples:\n"
			"    \002SADROP Foo\002\n"
			"        Drops only the nickname Foo.\n"
			"    \002SADROP Foo ALL\002\n"
			"        Drops Foo's group and all of its nicknames."));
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
		this->SetVersion("1.0.0");
	}
};

MODULE_INIT(NSSADrop)
