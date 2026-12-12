<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

use Illuminate\Database\QueryException;
use JsonException;
use Padosoft\LaravelFlow\Graph\Exceptions\DefinitionLifecycleException;
use Padosoft\LaravelFlow\Graph\Exceptions\DefinitionNotFoundException;
use Padosoft\LaravelFlow\Graph\Exceptions\DefinitionSignatureException;
use Padosoft\LaravelFlow\Graph\Exceptions\InvalidGraphException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\StoredDefinition;

/**
 * Versioned storage for {@see GraphDefinition} graphs: draft versions are
 * created explicitly, published versions are immutable, and archiving is
 * terminal. There is no update-graph API — a change is always a new draft
 * version via {@see self::createDraft()}.
 *
 * When definition signing is enabled (`laravel-flow.definitions.signing_secret`),
 * every method returning a {@see StoredDefinition} verifies the stored
 * graph's signature and throws {@see DefinitionSignatureException} on
 * mismatch.
 *
 * @api
 */
interface DefinitionRepository
{
    /**
     * Creates version = max(existing)+1 (or 1) for $name, in status 'draft'.
     *
     * @throws DefinitionSignatureException
     * @throws JsonException when $graph cannot be JSON-encoded to compute
     *                       its content checksum (e.g. non-UTF-8 values)
     * @throws QueryException when the persistence connection or the
     *                        `flow_definitions` table is unavailable
     */
    public function createDraft(string $name, GraphDefinition $graph): StoredDefinition;

    /**
     * Creates a new draft ONLY when $graph's checksum differs from the
     * latest stored version of $name; returns null when skipped. Unlike a
     * caller-side dedupe (read {@see self::latest()}, compare, then call
     * {@see self::createDraft()}), the comparison and the insert run
     * inside the SAME name-group lock, so two callers registering the
     * same unchanged definition concurrently cannot both pass the check
     * and each create a duplicate draft version.
     *
     * @throws DefinitionSignatureException
     * @throws JsonException when $graph cannot be JSON-encoded to compute
     *                       its content checksum (e.g. non-UTF-8 values)
     * @throws QueryException when the persistence connection or the
     *                        `flow_definitions` table is unavailable
     */
    public function createDraftIfChanged(string $name, GraphDefinition $graph): ?StoredDefinition;

    /**
     * @throws DefinitionNotFoundException
     * @throws DefinitionSignatureException
     */
    public function find(string $name, int $version): StoredDefinition;

    /**
     * Find one version row by its primary key (`flow_definitions.id`).
     *
     * @throws DefinitionNotFoundException
     */
    public function findById(int $id): StoredDefinition;

    /**
     * Latest version by number; optionally constrained to a status.
     * Null when no matching version exists.
     *
     * @throws DefinitionSignatureException
     * @throws QueryException when the persistence connection or the
     *                        `flow_definitions` table is unavailable
     */
    public function latest(string $name, ?string $status = null): ?StoredDefinition;

    /**
     * draft -> published; archives any previously published version of
     * the same name. The stored graph is rebuilt and semantically
     * validated against the current node catalog before the transition;
     * a draft may be semantically incomplete, but a published definition
     * must be executable.
     *
     * @throws DefinitionLifecycleException when the version is not a draft
     * @throws InvalidGraphException when the stored graph fails semantic validation
     * @throws DefinitionSignatureException
     */
    public function publish(string $name, int $version): StoredDefinition;

    /**
     * draft|published -> archived.
     *
     * @throws DefinitionLifecycleException when the version is already archived
     * @throws DefinitionSignatureException
     */
    public function archive(string $name, int $version): StoredDefinition;

    /**
     * @return list<StoredDefinition> all versions of $name, ascending
     *
     * @throws DefinitionSignatureException
     */
    public function versions(string $name): array;
}
