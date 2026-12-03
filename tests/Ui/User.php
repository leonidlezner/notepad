<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Notebook\UserRepository;

final class User
{
    public function __construct(public readonly int $id, public readonly string $username)
    {
    }

    public static function create(string $username, string $password): self
    {
        $row = (new UserRepository(Db::pdo()))->create($username, $password);
        return new self($row['id'], $row['username']);
    }
}
