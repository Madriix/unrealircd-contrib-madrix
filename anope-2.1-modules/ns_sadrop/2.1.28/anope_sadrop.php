<?php
require_once __DIR__ . '/anoperpc/jsonrpc.php'; // available here: https://github.com/Madriix/unrealircd-contrib-madrix/blob/main/anoperpc/jsonrpc.php

$nick        = 'Toto';          // nickname to drop
$all         = true;            // true = drop the whole group
$operAccount = 'AdminAccount';  // account with the nickserv/sadrop privilege

$rpc = new AnopeRPC('http://127.0.0.1:8080/jsonrpc', 'CHANGE_ME_TOKEN');

// A nickname never contains spaces: refuse anything that could add parameters.
if ($nick === '' || preg_match('/[\s\x00-\x1F]/', $nick)) {
    die('Invalid nickname');
}

$params = ['SADROP', $nick];
if ($all) {
    $params[] = 'ALL';
}

$messages = (array) $rpc->run('anope.command', $operAccount, 'NickServ', ...$params);
$success  = (bool) preg_grep('/has been dropped/i', $messages);

echo ($success ? '[OK] ' : '[FAILED] ') . implode("\n", $messages);
