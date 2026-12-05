<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Notebook\Tests\TestUsers;
use Notebook\Username;

final class User
{
    public function __construct(public readonly int $id, public readonly string $username)
    {
    }

    public static function create(string $username, string $password): self
    {
        $name = Username::normalize($username) ?? throw new \InvalidArgumentException('invalid username');
        return new self(TestUsers::insert(Db::pdo(), $name, $password), $name);
    }
}
