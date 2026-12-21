<?php

declare(strict_types=1);

return [
    'bounded_contexts_root_namespace' => env('BOUNDED_CONTEXTS_ROOT_NAMESPACE', 'App\\BoundedContexts'),
    'bounded_contexts_without_own_layers' => env('BOUNDED_CONTEXTS_WITHOUT_OWN_LAYERS', true),

    'filters' => [
        /*
         * Custom filter types (e.g. '$branchScope') that Filter\Builder::fromArray()
         * accepts in addition to the built-in operators. Register the same types as
         * FilterMethods in `eloquent-filtering.custom_filters`; each model still gates
         * them through allowedFilters().
         */
        'custom_types' => [],
    ],

    'audit' => [
        /*
         * Table of the audit log (repositories that implement
         * Infrastructure\Contracts\AuditedRepository). A database-backed
         * repository writes it on the connection of the aggregate's model, so
         * every connection you audit needs the table (publish the migration with
         * the tag `ddd-migrations`).
         */
        'table' => 'audit_log',

        /*
         * Local connection an audited ApiRepository writes its audit rows on;
         * null means the default connection. Name an entry of its own (it may
         * point at the same database) if the rows must survive a rollback of a
         * transaction the caller has open.
         */
        'api_connection' => null,
    ],
];
