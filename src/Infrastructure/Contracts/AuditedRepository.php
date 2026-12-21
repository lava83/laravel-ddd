<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Contracts;

/**
 * Opt-in to the audit log. A Repository that implements it writes its saves and
 * deletes in a transaction of its own on the model's connection (a savepoint
 * when the caller already has one) and records one audit row per domain event
 * in it. An ApiRepository records one row per successful command on the
 * connection `laravel-ddd.audit.api_connection`.
 *
 * Repositories that do not implement it behave as before: no transaction of
 * their own, no audit rows.
 */
interface AuditedRepository {}
