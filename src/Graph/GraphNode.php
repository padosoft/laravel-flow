<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Graph;

use InvalidArgumentException;

/**
 * Immutable node instance inside a {@see GraphDefinition}: which node
 * type runs, its per-instance config, and (for Studio) its canvas
 * position. `$position` is presentation metadata only — the engine
 * never reads it.
 *
 * @api
 */
final class GraphNode
{
    /** @var array{x: int|float, y: int|float}|null */
    public readonly ?array $position;

    /**
     * @param  array<string, mixed>  $config
     * @param  array<mixed>|null  $position  must carry int|float `x` and `y`
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly array $config = [],
        ?array $position = null,
    ) {
        if (trim($this->id) === '') {
            throw new InvalidArgumentException('Graph node id must not be empty.');
        }

        if (trim($this->type) === '') {
            throw new InvalidArgumentException('Graph node type must not be empty.');
        }

        if ($position === null) {
            $this->position = null;

            return;
        }

        $x = $position['x'] ?? null;
        $y = $position['y'] ?? null;

        if (! (is_int($x) || is_float($x)) || ! (is_int($y) || is_float($y))) {
            throw new InvalidArgumentException("Graph node [{$this->id}] position must carry int|float x and y.");
        }

        $this->position = ['x' => $x, 'y' => $y];
    }
}
