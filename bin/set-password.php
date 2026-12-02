<?php

declare(strict_types=1);

require __DIR__ . '/_cli.php';

$users = cli_users();
$user = $users->findByUsername(cli_username($argv)) ?? cli_fail('Unknown user.');
try {
    $users->setPassword((int) $user['id'], cli_password($argv, 'New password: '));
} catch (InvalidArgumentException $error) {
    cli_fail($error->getMessage());
}
echo 'Password changed for ' . $user['username'] . PHP_EOL;
