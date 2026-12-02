<?php

declare(strict_types=1);

require __DIR__ . '/_cli.php';

$username = cli_username($argv);
try {
    $user = cli_users()->create($username, cli_password($argv));
} catch (InvalidArgumentException $error) {
    cli_fail($error->getMessage());
}
echo 'Created user ' . $user['username'] . PHP_EOL;
