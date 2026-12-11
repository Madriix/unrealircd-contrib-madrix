/*
 * Sets a value on a user through the third/userdata module,
 * then reads the user's JSON back with user.get.
 */

// irc-framework / PHP
client.on('registered', async (event) => {
    await fetch('https://site.net/userdata.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ nick: event.nick, value: { ipv4: 'x.x.x.x', ipv6: 'x:x:x:x:x:x:x:x' } }),
    });
});


// irc-framework / unrealircd-rpc-node
const { UnrealIRCdRpc, unrealircdRpc } = require('unrealircd-rpc-node');
UnrealIRCdRpc.address = "wss://ApiUser:api-user-password@127.0.0.1:8600/";

client.on('registered', async (event) => {
    const urpc = await UnrealIRCdRpc.getInstance();
    if (urpc) {
        console.log("UnrealIRCd RPC connected.");
        try {
            const newData = {
                ...(client.ipv4 && { ipv4: client.ipv4 }),
                ...(client.ipv6 && { ipv6: client.ipv6 })
            };

            if (Object.keys(newData).length) {
                const user = await urpc.connection.query('user.get', {nick: sessionIRC.nick});
                const existing = user?.client?.user_data ?? {};

                // Only write if something changes
                const changed = Object.entries(newData).some(([k, v]) => existing[k] !== v);

                if (changed) {
                    await urpc.connection.query('userdata.set', {
                        nick: sessionIRC.nick,
                        value: { ...existing, ...newData } // Keep ctcp_version & co, overwrite ipv4/ipv6
                    });
                }
            }
        } catch (error) {
            console.error("Error :", error);
        }
    }
});


// Another IRC framework, like a bot that monitors "Client connecting" events,
// retrieves the CTCP VERSION, and stores it in "version"
const urpc = await UnrealIRCdRpc.getInstance();
if (urpc) {
    const user = await urpc.connection.query('user.get', { nick });
    const existing = user?.client?.user_data || {};

    if (version && existing.ctcp_version !== version) {
        await urpc.connection.query('userdata.set', {
            nick,
            value: {
                ...existing,        // Keep ipv4 (and ipv6 if available)
                ctcp_version: version
            }
        });
    }
}