<?php

declare(strict_types=1);

namespace Notebook;

use RuntimeException;

/** The item does not exist or belongs to someone else; the API answers 404 either way. */
final class NotFound extends RuntimeException
{
}
