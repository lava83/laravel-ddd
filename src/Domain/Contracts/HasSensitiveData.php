<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Domain\Contracts;

/**
 * Opt-in for a domain event whose payload holds values the audit log must not
 * store. The listed top-level keys of eventData() are written as a placeholder;
 * the event dispatched to listeners keeps its full data.
 */
interface HasSensitiveData
{
    /**
     * @return list<string>
     */
    public function sensitiveKeys(): array;
}
