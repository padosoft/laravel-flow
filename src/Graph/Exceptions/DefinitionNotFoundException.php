<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Graph\Exceptions;

use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use RuntimeException;

/**
 * Thrown when a flow definition name/version pair has no matching row
 * in the {@see DefinitionRepository}.
 *
 * @api
 */
final class DefinitionNotFoundException extends RuntimeException
{
    public function __construct(public readonly string $name, public readonly int $version, ?string $message = null)
    {
        parent::__construct($message ?? "Flow definition [{$name}] version [{$version}] was not found.");
    }

    public static function forId(int $id): self
    {
        return new self('', 0, "Flow definition row [{$id}] was not found.");
    }

    public static function noPublishedVersion(string $name): self
    {
        return new self($name, 0, "Flow definition [{$name}] has no published version.");
    }
}
