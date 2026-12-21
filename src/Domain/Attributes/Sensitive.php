<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Domain\Attributes;

use Attribute;

/**
 * Marks an entity or aggregate property whose values the audit log must not
 * store: its old and new values are written as a placeholder, in child
 * entities too. On a promoted constructor property PHP applies the attribute
 * to the parameter and the property, hence both targets.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class Sensitive {}
