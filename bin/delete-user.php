<?php

declare(strict_types=1);

require __DIR__ . '/_cli.php';

$users = cli_users();
$user = $users->findByUsername(cli_username($argv)) ?? cli_fail('Unknown user.');
if (!in_array('--yes', $argv, true)) {
    fwrite(STDERR, 'Delete ' . $user['username'] . ' and all their notes and folders? [y/N] ');
    if (strtolower(trim((string) fgets(STDIN))) !== 'y') {
        cli_fail('Aborted.');
    }
}
$users->delete((int) $user['id']);
echo 'Deleted user ' . $user['username'] . PHP_EOL;
