<?php

declare(strict_types=1);

namespace Notebook;

use RuntimeException;

/** The request data is invalid; the API answers 400. */
final class ValidationFailed extends RuntimeException
{
}
