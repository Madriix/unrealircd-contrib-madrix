<?php
/*
 * Sets a value on a user through the third/userdata module,
 * then reads the user's JSON back with user.get.
 */

// --- Configuration ---
$rpc_url  = 'https://127.0.0.1:8600/api';
$rpc_user = 'apiuser';
$rpc_pass = 'password';

function unreal_rpc(string $method, array $params = [])
{
    global $rpc_url, $rpc_user, $rpc_pass;

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'method'  => $method,
        'params'  => $params,
        'id'      => random_int(1, 1000000),
    ]);

    $ch = curl_init($rpc_url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_USERPWD        => "$rpc_user:$rpc_pass",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        // IRCd uses a self-signed certificate: only do this for localhost.
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);

    $response = curl_exec($ch);
    if ($response === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['error' => "cURL: $err"];
    }
    curl_close($ch);

    return json_decode($response, true);
}

$nick = 'YourNick';

// The value can be a string...
// $value = 'test';
// ...or an associative array (sent as a JSON object):
$value = [
    'ipv6'  => '2001:db8::1',
    'ctcp_version' => 'test',
];

header('Content-Type: text/plain; charset=utf-8');

// 1. Set the value (replaces any previous value)
echo "== userdata.set ==\n";
print_r(unreal_rpc('userdata.set', ['nick' => $nick, 'value' => $value]));

// Add or update some keys without touching the others:
// print_r(unreal_rpc('userdata.set', [
//     'nick'  => $nick,
//     'value' => ['other' => 'updated'],
//     'merge' => true,
// ]));

// 2. Read the user back: the "user_data" field should be there
echo "\n== user.get ==\n";
$user = unreal_rpc('user.get', ['nick' => $nick]);
echo "user_data = ";
print_r($user['result']['client']['user_data'] ?? '(missing)');
echo "\n\n";
print_r($user);

// Remove a single key:
// print_r(unreal_rpc('userdata.del', ['nick' => $nick, 'key' => 'other']));

// Remove everything:
// print_r(unreal_rpc('userdata.del', ['nick' => $nick]));
