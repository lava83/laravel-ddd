# Changelog

All notable changes to `laravel-ddd` will be documented in this file.

## v1.9.1 - 2026-12-30

This release changes no behaviour. The static analysis of the package passes again with the current releases of Laravel and PHPStan.

### Fixed

- **PHPStan with laravel/framework 13.50 (#83).** `BelongsTo` and `HasOne` name their third template type `TResult` in the doc blocks of `RelationSortJoin` and `RelationSortValue`. PHPStan read the missing type as `mixed` and reported `generics.notSubtype`.
- **PHPStan 2.4.1 (#83).** An inline ignore in `AuditRecorder` that no longer matches an error is removed.

### Upgrade notes

- No action required. Only doc blocks and a comment changed.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.9.0...v1.9.1

## v1.9.0 - 2026-12-21

This release adds an opt-in audit log: every domain event an aggregate raises is recorded together with the state change of the save that carries it, in the same transaction, and a recorder writes the same kind of row for a fact that is no save, such as a login. Repositories that do not opt in are unchanged.

### Added

- **Audit log of domain events and state changes (#79).** A repository that implements the marker interface `Infrastructure\Contracts\AuditedRepository` writes audit rows in the transaction of the aggregate. A row exists if and only if the change was committed.
  
  - `saveEntity()`, `deleteEntity()` and `deleteRelatedEntity()` write one row per domain event, each with the state change of the whole save. Without an event they write one row if the save created the aggregate, changed its state or deleted it. All rows of one save share a `change_set_id`.
  - `Infrastructure\Audit\AggregateTypeMap::map()` gives each audited aggregate class a stable alias for `aggregate_type`, as `Relation::morphMap()` does. An aggregate without one throws `AggregateTypeNotMapped` before anything is written.
  - `Infrastructure\Contracts\AuditContext` supplies the actor (`AuditActor`) and the request context. The package binds a context that returns nothing.
  - The migration is publishable under the tag `ddd-migrations`. The table lives on the connection of the aggregate's model.
  
- **Audit log for API-backed repositories (#79).** An `ApiRepository` that implements `AuditedRepository` writes the row of each event locally after its command returned, on the connection `laravel-ddd.audit.api_connection`. There is no transaction around a remote call: a failing audit write is reported and the save goes on.
  
- **Recording an event without a save (#81).** `Infrastructure\Audit\AuditRecorder::record($aggregateClass, $event, ...$further)` writes one row per event without loading or saving the aggregate. `onConnection($name)` returns a recorder for another connection.
  
  - The rows have the operation `recorded`, and `aggregate_version` and `changes` are null. Alias, actor, context, serialization and redaction are those of a save.
  - The class must extend `Domain\Entities\Aggregate`; anything else throws `NotAnAggregate`.
  - It runs in a transaction of its own, a savepoint inside the caller's on that connection. A failing write throws; wrapped in `rescue()`, the caller's transaction goes on, on PostgreSQL too.
  - It dispatches nothing.
  
- **Redaction (#79).** Values of a property marked `#[Sensitive]` are stored as `[redacted]`, in child entities too, and so are the payload keys an event names through `Domain\Contracts\HasSensitiveData::sensitiveKeys()`. The event the listeners receive keeps its full data.
  
- `Entity::auditState()` (new) returns the identity and the domain state of an entity, raw.
  
- The config keys `laravel-ddd.audit.table` (default `audit_log`) and `laravel-ddd.audit.api_connection` (default: the default connection).
  

### Limits

- A value the serialization rule does not know, such as a pure enum or a plain object, throws `ValueNotAuditable` instead of being stored as `{}`.
- Only top-level payload keys are redacted.
- There is no transaction across connections. A transaction of the caller on another connection than the model's does not enclose the audited save.
- A transaction the caller has open on the audit connection takes the rows of an API-backed save with it when it rolls back, although the calls happened. A connection entry of its own for `api_connection` keeps them.
- An event that an audited repository saves must not be recorded with `AuditRecorder` as well, or it is in the log twice.
- Writes that bypass the repositories are not audited. Relaying events from the table, a read side, retention and purging stay with the application.
- `AuditOperation` may get further cases in a minor release, so a `match` over it needs a default arm.

### Upgrade notes

- No action required. A repository that does not implement `AuditedRepository` issues the same queries as before and opens no transaction of its own.
- To use the audit log, publish and run the migration on every connection whose models are audited, or on which the recorder writes, and map the aggregates.
- An entity that already defines its own `auditState()` conflicts with the new method and has to rename it.
- No new dependency.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.8.0...v1.9.0

## v1.8.0 - 2026-12-10

This release adds two building blocks for list endpoints: a search token can match an integer column exactly, and a relation sort over a large list can be paged through a join that the related table's index drives. Lists that use neither are unchanged.

### Added

- **Exact match per search token (#75).** `TokenSearchFilterMethod::exactIntegerColumns()` (new, default `[]`) names the integer columns a token matches by `=` instead of `LIKE`, e.g. an id pasted into the search box. The comparison joins the OR group of that token, next to the `LIKE` columns, and every token must still match.
  
  - Only a token of ASCII digits within PHP's integer range is compared, and it is bound as an integer. `12abc`, `-12`, `+12`, `1.0`, `1e3` and a digit string beyond `PHP_INT_MAX` add no comparison; the `LIKE` columns still apply to them.
  - The filter decides that, never the database: MySQL and MariaDB compare a number column with the string `'12abc'` numerically and would match 12.
  - Leading zeros do not count: `007` is 7.
  - A column of a relation (`user.id`) is supported and shares the subquery of that relation with its `LIKE` columns, on another connection too.
  - A token that no column can match, e.g. a word in a filter that only has exact columns, matches no row.
  
- **Relation sort through a join (#75).** `AcceptsSort::joinedRelationSortableFields()` (new, default `[]`) names the relation fields that page the list through a join when the list is sorted by them first. The database then reads the related table in the order of its index and stops when the page is full, where the subquery makes it evaluate and sort every row of the list.
  
  - Supported are `BelongsTo` and `HasOne`, on the list's connection or on another one of the same server. A `HasOne` that matches several rows joins the one with the smallest value, once.
  - The order and the cursors are those of the subquery: NULL is the greatest value, ties are broken by the other fields and the key. A cursor of one form works with the other, and cursors issued before stay valid.
  - The related rows are a derived table with columns named after the package, so unqualified columns in filters and scopes of the list stay unambiguous, and the list selects its own columns. On MySQL and MariaDB the list is joined with `STRAIGHT_JOIN`.
  - A page is read in up to five small queries instead of one large one. Eager loads run once per page, and `paginate()` leaves the query it was given untouched.
  - `Sort::withoutJoin()` (new) returns to the subquery for a query that narrows the list to few rows.
  - Measured on MariaDB 11.4 with 1.1 million list rows, 50 per page: a `BelongsTo` sort over all rows takes 2 to 10 ms instead of 2.3 to 3.6 s, a constrained `HasOne` sort 4 to 10 ms instead of 3.2 to 5.3 s.
  
- `Sort::fromArray()` takes the optional `$joined`. `SortField` takes an optional `$joined` and has `isJoined()` and `withoutJoin()`.
  
- `RelationNotSortable` is also thrown when the sort is built with a joined field that is not a relation field. `AcceptsSort` builds the sort on every request, so a wrong name fails on the first one.
  

### Internal

- `Entity::isDirty()` counts the changes instead of calling `isNotEmpty()`, which PHPStan 2.4 reports as always true for a collection whose values may be NULL. The behaviour is the same.
- The order and the cursor constraint of `Sort::paginate()` moved into the internal `Sort\SortQuery`, unchanged.

### Limits

- The join is for the wide list. On a list that filters narrow to few rows it is slower than the subquery, because the related index is read until enough list rows pass the filters: with three rows left, 0.3 s for a `BelongsTo` and 6 s for a constrained `HasOne` in the measurement above, against 1 to 5 ms. The package does not choose the form. Declare a field as joined only for a request that does not narrow the list, or call `withoutJoin()` in the read query.
- The join needs an index on the related column, led by the columns the relation method constrains with `=`, e.g. `identifiers (driver, active, value)`, and an index on the foreign key of the list.
- A value that many list rows share makes each page sort that group by the key. The join pays off for columns with few ties, such as an email.
- The first page descending and the last ascending look for list rows without a value in key order. In a list where every row has one, that reads the whole list once.
- A one-of-many `HasOne`, and a joined field that is not the first of the order, use the subquery.

### Upgrade notes

- No action required. A search filter without exact columns builds the SQL it built before, and a relation field is a subquery unless it is declared as joined.
- A subclass of `TokenSearchFilterMethod` that already defines its own `exactIntegerColumns()`, and a form request that already defines its own `joinedRelationSortableFields()`, conflict with the new methods and have to rename them.
- No config changes, no new dependency.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.7.0...v1.8.0

## v1.7.0 - 2026-11-24

This release lets a list sort by columns that hold NULL and by a column of a to-one relation, also on another connection of the same database server. Lists that sort only by NOT NULL columns of the list model are unchanged.

### Added

- **Sort by columns that hold NULL (#72, #73).** `AcceptsSort::nullableSortableFields()` (new, default `[]`) declares the sortable columns that may hold NULL.
  
  - NULL sorts as the greatest value: last ascending, first descending.
  - The read query pages with `$sort->paginate($query, $perPage)` instead of `$sort->apply($query)->cursorPaginate($perPage)`. `paginate()` builds the cursor constraint itself and walks every row exactly once in both directions, also when NULL rows span a page border.
  - `apply()` throws the new `Sort\Exceptions\SortNotApplicable` for an order with a field that may be NULL, because Laravel's `cursorPaginate()` would silently skip the NULL rows.
  - The cursor carries NULL for a nullable field. `ValidCursor` takes the nullable parameters as an optional second argument, and `PaginatesByCursor` passes them. NULL for any other parameter is still a 422.
  - A unique field that may hold NULL no longer ends the order, so the key follows it.
  
- **Sort by a column of a to-one relation (#72, #73).** `AcceptsSort::relationSortableFields()` (new, default `[]`) maps a public name to `relation.column`, e.g. `['personnel_number' => 'profile.personnel_number']`. The name is listed in `sortableFields()` too. Clients send the name, never the path.
  
  - Supported are `BelongsTo` and `HasOne`. The value is a correlated subquery, `(SELECT MIN(column) FROM related WHERE <relation>)`, built as Laravel's `withMin()` builds it.
  - The constraints of the relation method and the global scopes of the related model apply, so a soft-deleted row counts as missing.
  - A list row without a related row sorts as NULL, so every relation field pages with `paginate()`.
  - A `HasOne` with several matching rows takes the smallest value and duplicates no list row.
  - The list keeps its own columns, `whereHas()` on the same relation and eager loads are untouched, and facet counts never see the sort.
  - **Another connection:** the related model may live on another connection of the same server, readable through the list's connection, which in practice means MySQL or MariaDB. A one-of-many `HasOne` works only on the list's connection.
  
- **`Sort\Exceptions\RelationNotSortable`** (new, `LogicException`):
  
  - A declared path that is not `relation.column` throws when the sort is built. `AcceptsSort` builds the sort on every request, so a wrong path fails on the first one.
  - An unknown relation, a relation that is not a `BelongsTo` or `HasOne` (`HasMany`, `BelongsToMany`, `MorphTo`, …), or a one-of-many `HasOne` on another connection throws when the list is sorted by the field.
  
- **`Pagination\SortedCursorPaginator`** (new) is the page of `Sort::paginate()`, and `ReadModelCursorPaginator::fromPage()` takes it as before.
  
  - It throws `CursorValueIsNull` for a nullable sort column that the list query did not select. A model would read that column as NULL and the cursor would skip rows.
  
- **Select aliases in the cursor.** A sort field that is an alias of the select, such as a `withCount()` column, is compared by its expression in the cursor constraint, as Laravel does. MySQL, MariaDB and PostgreSQL take no alias in `WHERE`.
  
- `Sort::fromArray()` takes the optional `$nullable` and `$relations`, and `Sort::nullableCursorParameters()` is new. `SortField` takes an optional `$nullable` and `$relation` and has `isNullable()`, `relation()` and `reversed()`.
  

### Limits

- SQL Server takes no alias inside an `ORDER BY` expression, so relation fields do not work there.
- An aliased expression with bindings, e.g. a `withCount()` with a bound constraint, cannot be sorted by. This is Laravel's own limit.
- A relation field runs its subquery per row read, in the select and again in the cursor constraint. A `HasOne` wants an index on its foreign key, the column and the constraint columns.
- On MySQL and MariaDB, the NULL-last order of a nullable column cannot come from an index on that column.

### Upgrade notes

- No action required. Lists that sort only by NOT NULL columns of the list model keep `apply()` and `cursorPaginate()` and behave as before.
- `ReadModelCursorPaginator` now extends `SortedCursorPaginator`. For a plain Laravel page nothing changes: every NULL cursor value still throws `CursorValueIsNull`.
- The message of `CursorValueIsNull::forParameter()` changed. It now says to declare the column nullable and page with `Sort::paginate()`. Tests that assert the exact text have to be updated.
- A form request that already defines its own `nullableSortableFields()` or `relationSortableFields()` conflicts with the new methods of `AcceptsSort` and has to rename them.
- No config changes, no new dependency.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.6.0...v1.7.0

## v1.6.0 - 2026-11-23

This release makes saving an aggregate whose row was deleted fail instead of inserting a copy. It also extends the read side: a facet can drop its own custom filter and count an SQL expression, and the token search reaches relations on another connection of the same database server.

### Fixed

- **Saving or removing an aggregate whose row was deleted after it was loaded now fails (#55, #67).** Before, `EntityMapper::findOrCreateModel()` fell back to a fresh model when the row was gone or soft-deleted:
  
  - `save()` inserted a copy: a new auto-increment id for an `Integer` identity, a duplicate-key `QueryException` or a silent resurrection for a `Uuid`.
  - `remove()` failed with the generic `CantDeleteModel`.
  
  Now a loaded aggregate must find its row again, looked up past the soft-delete scope. A deleted row throws `Domain\Exceptions\EntityNotFound`, and a soft-deleted row throws the new `Infrastructure\Exceptions\ModelWasDeleted`. Both are thrown before anything is written or an event is dispatched.
  
- **`Entity::isPersisted()`** (new) tells the two cases apart. It is true for an entity hydrated from a stored row and after its first save. It is false for one built in memory.
  

### Added

- **A facet can drop its own custom filter by type (#66, #68).** `FacetDefinition::column()` and `relation()` take an optional `$filterType`.
  
  - While counting, a facet drops the requested filters on its target. With a filter type, it also drops the custom filters of that type, even when a client sends them without a target. Only the requested filters are reduced; the scope always applies in full.
  - A built-in operator as filter type throws `CustomFilterNotValid`.
  
- **`Filter\Builder::withoutType(string ...$types)`** (new) returns a new builder without the custom filters of these types, whatever their target.
  
- **Facets over an SQL expression (#65, #69).** `FacetDefinition::expression($key, Expression $expression, $filterTarget, $filterType = null, array $bindings = [])` counts the rows of the list per value of an expression, e.g. a `CASE WHEN … END` over several columns.
  
  - The expression is raw SQL. Build it in code, never from client input, and pass varying values as `?` placeholders with `$bindings`.
  - The new getters are `rawExpression()` and `bindings()`. `columnName()` throws a `LogicException` for an expression facet.
  
- **Search through a relation on another connection (#64, #70).** In a `TokenSearchFilterMethod`, the first relation of a search column may now be a `BelongsTo`, `HasOne` or `HasMany` on another connection.
  
  - The column is matched with `whereIn()` and a subquery in which every table carries its database name, nested relations and pivot tables included.
  - The related models keep their global scopes, so soft deletes still apply.
  - Other relation types on another connection throw the new `RelationNotSearchable`.
  - Both databases must be on one server and readable through the list's connection, which in practice means MySQL or MariaDB.
  

### Upgrade notes

- `save()` and `remove()` of an aggregate whose row was deleted meanwhile now throw `EntityNotFound` or `ModelWasDeleted`. Code that relied on the silent insert, or that caught `CantDeleteModel` or a `QueryException` for this case, has to handle the new exceptions.
- The check relies on `hydrate()`. A mapper whose `toEntity()` does not call it leaves its entities new and keeps the old behaviour.
- An entity subclass that already declares a `$persisted` property or an `isPersisted()` method conflicts with the new members and has to rename them.
- A search column through a relation on another connection used to fail, or to read a table of the same name in the list's database. It now works or throws `RelationNotSearchable`. Relations on the list's connection are unchanged.
- No config changes, no new dependency.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.5.0...v1.6.0

## v1.5.0 - 2026-11-23

This release adds `put()` to the HTTP client behind `ApiRepository`, for APIs that offer a write only as PUT.

### Added

- **`ApiClient::put(string $path, array $data = []): Response` (#62).** Built like `patch()`: the payload goes out as JSON, and a failing status maps to the same `ApiException` subclasses as for every other verb. Before, a host could not add the verb in a subclass without copying the token handling and the failure mapping, because `send()` is private.
- **PUT counts as a write and is never retried.** HTTP calls PUT idempotent, but without idempotency keys a repeated write could be applied twice, and the client cannot know whether the API behind it implements PUT idempotently. Only GETs are retried, as before.
- A 401 behaves as for every other verb: with a `RefreshableAuthenticator` the token is dropped and the PUT is repeated once.

### Upgrade notes

- No action required. The change is additive: no other change to the public API, no config, no new dependency.
- A subclass of `ApiClient` that already defines its own `put()` with a different signature conflicts with the new method and has to be aligned or renamed.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.4.3...v1.5.0

## v1.4.3 - 2026-11-20

This release fixes the change tracking of entities and aggregates: a behaviour that changed nothing could make `save()` drop an earlier change of the same instance.

### Fixed

- **Earlier changes are no longer lost (#56).** `collectChanges()` reset the dirty state on every call, so a behaviour without change (e.g. `activate()` on an active aggregate) wiped the changes of an earlier one. `Repository::saveEntity()` then saw a clean aggregate and skipped the write, the event of the lost change was dispatched anyway, and `version()` ran ahead of the row. `dirty()` is now the sum of every change since the entity was last clean (constructed, hydrated or saved): the first `old_*` value of a property stays, the last `new_*` value wins, and a call without change adds nothing and takes nothing away.
- **A → B → A is no change.** A property set back to its first `old_*` value drops out of `dirty()`. Once nothing is left, `version()` returns to `persistedVersion()` and `updatedAt()` to its value at the last clean point, so `save()` writes nothing. The events of those calls are still recorded and dispatched.
- **A rejected update keeps earlier changes.** When an update violates an invariant, only that call is rolled back; the changes of earlier calls stay dirty. Before, the `ValidationException` branch cleared all of them.
- **`hydrate()` ends clean.** After a save, the aggregate is no longer left dirty with the `old_id`/`new_id` of a database-assigned key.

### Unchanged

- The return value of `updateEntity()`, and with it the payload of an event built from `$eventClass` in `updateAggregateRoot()`, is still the diff of that one call.

### Upgrade notes

- No action required for code that changes state through `updateEntity()` / `updateAggregateRoot()`.
- `dirty()` now holds the accumulated changes, not only those of the last call. Code that reads it after several behaviours sees all of them.
- `collectChanges()` (protected) no longer resets and fills the dirty state; it only returns the diff. If you call it directly and rely on that side effect, go through `updateEntity()` instead.
- The workaround of returning early from every behaviour that would change nothing is no longer needed. It is harmless to keep.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.4.2...v1.4.3

## v1.4.2 - 2026-11-20

This release changes no package code. CI now runs on PHP 8.6 as well, and the test suite passes with Scramble 0.13.53 and later.

### Changed

- **CI on PHP 8.6.** The QA workflow runs Pint, PHPStan, Deptrac and Pest on PHP 8.4, 8.5 and 8.6 (#57). `composer.json` already allowed 8.6 through `^8.4`.

### Fixed

- **Spec test for `facets[]` on newer Scramble.** Scramble 0.13.53 documents `facets[]` as `{"type": ["array", "null"], "items": {...}, "uniqueItems": true}` instead of `{"type": "array", "items": {...}}`. The test compared the whole schema and broke; it now asserts that the type contains `array` and that `items` points to the facet schema (#54).

### Upgrade notes

- No action required. If you snapshot your OpenAPI document, expect `facets[]` to change once you are on Scramble 0.13.53 or later. That change comes from Scramble, not from this release.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.4.1...v1.4.2

## v1.4.1 - 2026-11-02

This release fixes the Scramble integration of 1.4.0 for APIs registered in a service provider's `boot()`. There is no change in validation, sorting or filtering.

### Fixed

- **Rule transformers for every API.** 1.4.0 added the rule transformers that document `sort[]` and `filters` to the default API only, after the application had booted. An API registered with `Scramble::registerApi()` in a service provider's `boot()`, as Scramble's docs show for several APIs, was set up before that and never got them: its `sort[]` had no description and an enum on the array, and `filters` was an untyped object. They now go to every API, wherever it is registered (#53).
- **`value` in the `filters` schema** is a schema object with a description. It was an empty schema, which became `[]`, no valid JSON Schema, once the document was decoded to PHP arrays and encoded again.

### Upgrade notes

- No action required. Remove any `withRuleTransformers([SortParameterSchema::class, FiltersParameterSchema::class])` you added as a workaround, or keep it: Scramble runs each transformer once.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.4.0...v1.4.1

## v1.4.0 - 2026-11-02

This release makes the list request blocks of 1.3.0 document themselves correctly in the OpenAPI spec, sorts lists in an order the database can serve from an index, and fixes blank list parameters over HTTP. `dedoc/scramble` is a new dev dependency and a suggestion, not a requirement. The order of ties in a descending sort changes (see upgrade notes).

### Added

#### Scramble integration

With Scramble installed, the package registers extensions for it, so a list endpoint that follows the README documents itself (#52):

- `sort[]`, `facets[]` and `filters` are optional, each with the doc comment of its rule as the description.
- `sort[]` is an array of the sortable fields, with the enum on the items only.
- `filters` is documented as a JSON string or a list of `{type, target, value}` filters.
- The 200 response documents the page with `meta.facets` (`$ref: FacetsResource`) next to the page without, and `FacetsResource` is a component schema.

Scramble alone dropped `sort` and `filters` with their descriptions, marked them required, and could not see the facets that `FacetsResource::addTo()` adds. The extensions are tested against Scramble 0.13.

#### Unique sort fields

`AcceptsSort::uniqueSortableFields()` (none by default) lists the sortable columns that are unique per row, such as `email` with a unique index. A sort ends at the first of them, without the key after it, so the database can serve the order from that index alone. `Sort::fromArray()` takes them as a new optional `unique` parameter.

```php
protected function uniqueSortableFields(): array
{
    return ['email'];
}







```
### Changed

- **The key follows the direction of the last sort field.** `sort[]=-created_at` now orders by `created_at DESC, id DESC`, so an index on `created_at` serves it by reading backwards. Before, the key was always ascending, and MariaDB sorted the whole table on every page.
- **A sort ends at the key.** `sort[]=-id&sort[]=rank` orders by `id DESC` only, since fields after a unique column never decide.
- **Blank element message.** A blank sort field, facet or filter (`sort[]=`) is still a 422 on its field, but reads "must have a value" instead of "is required".

### Fixed

- **Blank list parameters over HTTP.** Laravel's `ConvertEmptyStringsToNull` middleware turns `sort=`, `per_page=`, `cursor=`, `filters=` and `facets=` into `null`, which was a 422. They now count as missing, as documented.

### Upgrade notes

- Ties of a descending sort now come in descending key order. If a client relies on the old order of ties, sort by the key explicitly.
- Cursors issued before the update: a cursor of a sort that now ends earlier (a sort starting with the key, or with a field you declare unique) is a 422 on `cursor` once, and the client starts again from the first page. A cursor of a descending sort still passes, but its next page can repeat or skip ties at the page boundary once.
- To get index scans, declare columns with a unique index in `uniqueSortableFields()`. An index on a sort column serves it in both directions. Declare only columns that are really unique: the next page skips rows that tie with the cursor row.
- No change is needed for the spec: the Scramble extensions register themselves when Scramble is installed. In the spec, `per_page` and `cursor` are now nullable, as `search` already was.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.3.0...v1.4.0

## v1.3.0 - 2026-11-02

This release adds the request side of cursor-paginated read-model lists: request blocks for page size, cursor, filters, sort, search and facets, a sort that works with cursor pagination, and the translation of read-time filter errors into 422. There is no new dependency. One existing behaviour changes: `ReadModelCursorPaginator` now fails on a NULL cursor value instead of paging wrong (see upgrade notes).

### Added

#### Request blocks for list endpoints

Traits for a `FormRequest` in `Infrastructure\Http\Requests\Concerns`, one per concern, each usable without the others (#51):

```php
final class ListUsersRequest extends FormRequest
{
    /** @use AcceptsFacets<UserFacet> */
    use AcceptsFacets;

    use AcceptsFilters;
    use AcceptsSearch;
    use AcceptsSort;
    use PaginatesByCursor;

    public function rules(): array
    {
        return [
            ...$this->cursorPaginationRules(),
            ...$this->filterRules(),
            ...$this->sortRules(),
            ...$this->searchRules(),
            ...$this->facetRules(),
        ];
    }

    protected function listKey(): string { return 'id'; }
    protected function sortableFields(): array { return ['created_at', 'email']; }
    protected function searchFilterType(): string { return UserSearchFilter::type(); }
    protected function facetEnum(): string { return UserFacet::class; }
}








```
- `PaginatesByCursor`: `per_page` (1–200, default 50, overridable) and `cursor`. The cursor must carry exactly the parameters of the order of the list, so a cursor issued for another sort is a 422 on `cursor` instead of an `UnexpectedValueException` in the read query.
- `AcceptsFilters`: `filters` as a JSON string or a bracket-notation query array, read with `filters()`. JSON is decoded before the rules run, so rules of the request on `filters.*` apply to both forms. Where both forms meet, the JSON string wins.
- `AcceptsSort`: `sort[]=-created_at&sort[]=email`. The sortable fields appear in the OpenAPI spec through `Rule::in()`.
- `AcceptsSearch`: `search`, added to `filters()` as the custom search filter, with or without `AcceptsFilters`.
- `AcceptsFacets`: `facets[]`, the values of a string-backed enum.

Every check is a rule, so a request wires in no validation hook. Every error is a 422 on its field.

#### Sorting

`Infrastructure\Models\Sort\Sort` is the order of a list: the requested fields, then the key of the list as the tie-breaker, so the order is unique for cursor pagination. The read query applies it with `$sort->apply($query)` before `cursorPaginate()`. Without a requested sort, the order is the key ascending. Facet counts do not change with the sort.

#### Errors and facets in the response

- **`ClientFilterErrors::translate(Closure $read)`** turns a filter error of eloquent-filtering that only shows up when the read query runs, such as a target the model does not allow, into a 422 on `filters`. Every other exception passes unchanged.
- **`Application\Resources\FacetsResource`** renders facet counts for `meta.facets`. `FacetsResource::addTo()` adds them to a resource collection only if the client asked for facets, so without them no facet query runs.

### Changed

- **`ReadModelCursorPaginator` throws `CursorValueIsNull`** when an order column of a page item holds NULL. Laravel's cursor pagination cannot page over NULL and used to skip or repeat rows silently.

### Upgrade notes

- No action required for lists ordered by their key. If a list orders by a column that can hold NULL, it now fails with `CursorValueIsNull` where it paged wrong before: order only by columns that never hold NULL.
- To switch a consumer to the request blocks, see "List requests" in the README. Register the search type in `eloquent-filtering.custom_filters` only, never in `laravel-ddd.filters.custom_types`. A request that overrides `validationData()` must pass its data through `withDecodedFilters()`.
- Datetime columns used for sorting must store whole seconds: the cursor carries them as `Y-m-d H:i:s`.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.2.0...v1.3.0

## v1.2.0 - 2026-10-30

This release adds free-text search and facet counts for cursor-paginated read-model lists. Both run on the relational database through the existing read side (`Model::filter()` and `ReadModelCursorPaginator`), with no search engine and no new dependency. It is backwards compatible; existing code needs no changes.

### Added

#### Facet counts

`FacetCounter::count()` counts per value of one attribute of a list, for example the status tabs of an admin UI. It uses the same base query the list uses for its page (#50).

```php
use Lava83\LaravelDdd\Infrastructure\Models\Facets\FacetCounter;
use Lava83\LaravelDdd\Infrastructure\Models\Facets\FacetDefinition;

$facets = FacetCounter::count(
    fn (Builder $filter) => $this->baseQuery($filter),
    $scope,      // what the caller may see (tenant, branch), applied in full
    $requested,  // the client's filters; each facet drops its own
    FacetDefinition::column('status', 'status_id'),
    FacetDefinition::relation('services', 'services', 'id'),
);

$facets->first()->toArray();
// [['value' => null, 'count' => 3], ['value' => 1, 'count' => 120], ['value' => 2, 'count' => 7]]









```
- `FacetDefinition::column()` counts the rows per value of a column of the list model. `FacetDefinition::relation()` counts the distinct rows per value of a column of a `HasMany` or `BelongsToMany` relation on the same connection.
- Each facet keeps the whole scope and every requested filter except its own. Pass the scope and the client's filters separately: the scope is never reduced.
- The results are `Domain\ReadModels\Facets\FacetReadModel`s holding `FacetBucketReadModel`s, ordered by value with the null bucket first. A value without rows has no bucket, so a missing value means 0.

#### Search

`TokenSearchFilterMethod` is an abstract eloquent-filtering custom filter for a search over several columns, columns of a relation included:

```php
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Methods\TokenSearchFilterMethod;

final class B2cUserSearchFilter extends TokenSearchFilterMethod
{
    public static function type(): string
    {
        return '$b2cUserSearch';
    }

    protected function columns(): array
    {
        return ['email', 'data.firstname', 'data.lastname'];
    }
}









```
Every token of the phrase must match, in any of the columns. Matching uses `SearchMode::Prefix` (the default) or `SearchMode::Contains`, with at most `maxTokens()` tokens (default 5). `%`, `_` and `!` are literals on MySQL/MariaDB, SQLite and PostgreSQL alike.

#### Removing client filters

- **`Filter\Builder::without(string ...$targets)`** returns a new builder without the filters on the given targets. Use it on client filters only, never on a scope.

### Upgrade notes

No action required. To use the search, register the filter in `eloquent-filtering.custom_filters` and allow it on the model. The README recommends not listing it in `laravel-ddd.filters.custom_types`, and setting it from a dedicated `search` parameter instead.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.1.0...v1.2.0

## v1.1.0 - 2026-10-28

This release fixes the id carried by domain events of integer-keyed aggregates and adds `DomainEvent::withAggregateId()`, which the fix is built on. It is backwards compatible; existing code needs no changes.

### Fixed

#### Domain events carry the persisted id of integer-keyed aggregates

Events recorded before the first save of an aggregate with an `Integer` identity (typically a `…Created` event recorded in a `create()` factory, while `id()` is still `…Id::new()`) were dispatched with the placeholder id `0`. Only the aggregate itself received the key the database assigned, so a listener could not reference the created aggregate by its id (#46).

`Aggregate::idFromPersistence()` now moves every buffered event recorded against the previous id onto the new one. Both save paths reach it through `hydrate()`, so `Repository::saveEntity()` and `ApiRepository::persistCommands()` are fixed alike.

```php
$counter = Counter::create('one');      // records CounterCreated with id 0
$repository->save($counter);

// Listeners now receive CounterCreated with aggregateId() === $counter->id(), e.g. 1










```
`Uuid` identities were not affected: their id is known before the event is recorded.

### Added

- **`DomainEvent::withAggregateId(Id $aggregateId): static`** returns a copy of the event for another identity of the same aggregate. Payload, name, version and `occurredOn` are kept.

### Upgrade notes

No action required.

- A workaround that re-records the creation event with the real id after the insert (for example `clearEventsOfType()` plus `recordEvent()` in an `idFromPersistence()` override) is no longer needed and can be removed.
- Events that implement the `Domain\Contracts\DomainEvent` interface without extending `Domain\Events\DomainEvent` have no `withAggregateId()` and still keep the old id. The interface gains the method in 2.0 (#47).

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v1.0.0...v1.1.0

## v1.0.0 - 2026-10-20

First stable release. From here on the package follows semantic versioning: breaking changes only in a new major version. The domain layer was tightened on the way, so **this release contains breaking changes for value objects, identities and domain events**; the upgrade notes below list every one of them.

`Entity::fromState()` and the `Infrastructure\Models\Model` it receives are a permanent, stable exception to the layering rules and will not be removed.

### Changed

#### Every value object validates itself

`ValueObject` now works like `Entity`: its constructor calls the abstract, protected `validate(): array` and throws a `ValidationException` (built with `ValidationException::fromArray()`) when it returns errors. The errors are keyed by property name.

```php
final class Title extends ValueObject
{
    private function __construct(private readonly string $value)
    {
        parent::__construct();
    }

    public static function fromString(string $value): self
    {
        return new self(trim($value));
    }

    protected function validate(): array
    {
        if ($this->value === '' || mb_strlen($this->value) > 255) {
            return ['value' => ['Title must be between 1 and 255 characters.']];
        }

        return [];
    }
}











```
All 13 built-in value objects use it. An architecture test checks that every concrete value object of the package calls `parent::__construct()` and keeps `validate()` out of its public API.

#### Immutable timestamps in `Entity`

`Entity` no longer touches Laravel's mutable `Carbon`; timestamps are `CarbonImmutable` and the architecture test forbids `Carbon` in the domain. `updatedAt()` returns `createdAt()` until the entity is updated for the first time.

#### Typed domain events

`DomainEvent`, `AggregateRoot` and `Aggregate` carry a `TId` template, so `aggregateId()` is typed. The `DomainEvent` payload may be a `Collection` or an array and is copied into a new `Collection` on the way in and out, so neither the caller nor a reader can change an event. `updateEntity()` and `updateAggregateRoot()` accept `Collection|array` for `$changes` as well.

### Fixed

- **`Id::equals()`** compares the class before the value: `AccountId(1)` no longer equals `B2cUserId(1)`.
  
- **`Money`:** `__toString()` keeps the decimals (`12.50 €`, was `12 €`), `isEqual()` compares cents instead of floats (`0.1 + 0.2` equals `0.3`).
  
- **`Email`:**
  
  - `isCompanyEmail()` and `isGermanProvider()` agree on the providers (`posteo.de`, `mailbox.org` are personal).
  - `isRoleBased()` and `isValidForNotifications()` match whole words (`info.team`, `info-berlin` and `support2` match, `italy` and `bouncer` do not); `bounces` is blocked as well.
  - The blocked domain list is no longer case sensitive.
  - `domainWithoutSubdomain()` knows two-label public suffixes (`example.co.uk`, `example.com.au`, from a curated list, not the full public suffix list).
  - `yahoo.co.uk` and `hotmail.co.uk` count as personal providers.
  
- **`DateRange`:** `singleDay()` no longer mutates its argument, `fromString()` reports why a range is rejected, `businessDays()` and `businessDates()` count the last day, `isBusinessWeek()` is only true for Monday to Friday of one week.
  
- **`Link`:** a URL without a path is accepted, port and userinfo stay in the value.
  
- **`Phonenumber`:** the value is E.164 (US: `+16502530000`), country codes outside `CountryAreaCode` throw a `ValidationException` instead of a `ValueError`.
  
- **`Json`:** `remove()` removes the key (it was a no-op), scalars and `null` are rejected with a `ValidationException`, empty objects stay `{}` through `set()`, `merge()`, `remove()` and `snakeCaseKeys()`, `fromArray([])` is `{}`.
  

Integers beyond the float range (about 2^53) lose precision in `Json`; PHP's `json_decode()` cannot avoid that.

### Upgrade notes

**Own value objects** (this affects every one of them):

- Implement `protected function validate(): array` (messages keyed by property name, `[]` when valid).
- Call `parent::__construct()` in the constructor, after assigning the properties `validate()` reads and before deriving anything from them. Forgetting it silently skips validation.

**Identities:**

- The `Id` hook `validate($value): void` is replaced by `validate(): array`, which reads `$this->value`.
- `Id::equals()` is `false` for an identity of another class, even with the same value.
- `MongoObjectId::equals()` takes an `Id`; anything else raises a `TypeError`.

**Exceptions and error keys:**

- `Color` (was Laravel's `ValidationException`), `Money` and `Integer` (were `InvalidArgumentException`) throw the domain `ValidationException`.
- Error keys are property names: `value` (`Email`, `Color`, `Link`, `Phonenumber`, `Json`, `Id`), `amount` and `currency` (`Money`), `startDate` and `endDate` (`DateRange`), `ids` (`Sqid`).

**Domain events:**

- Subclasses of `DomainEvent` need `@extends DomainEvent<TheId>`, custom `AggregateRoot` implementations `@implements AggregateRoot<TheId>`. With PHPStan level 6 or higher the missing generics are reported otherwise. Runtime behaviour does not change.

**Behaviour changes to check in your code:**

- `Money::__toString()` returns `12.50 €`; `isEqual()` treats amounts that differ by less than half a cent as equal.
- `DateRange::businessDays()` and `businessDates()` include the last day, so counts can grow by one. `isBusinessWeek()` is only true for five days, so `previousPeriod()` and `nextPeriod()` of a longer Monday to Friday range now shift by its length.
- `Phonenumber::value()` is E.164; `localAreaCode` and `number` hold digits only. Unsupported country codes throw.
- `Link::value()` contains port and userinfo.
- `Json::jsonSerialize()` returns `mixed` (the document as `json_decode()` reads it); `json_encode()` output is unchanged except that empty objects stay `{}`. `toArray()` and `data()` still return plain arrays.
- `Email`: addresses on the blocked domain list are rejected whatever their case, and the provider and role heuristics changed as described above.

### Internal

- CI runs the tests in the QA workflow on PHP 8.4 and 8.5 and fails below 90 % coverage on PHP 8.4 (currently 95.7 %).
- The test suite grew from 482 to 866 tests, covering every building block of the package.
- `composer.json`: the description says Laravel 13, `minimum-stability: dev` is gone, the autoload entry for the missing `database/factories/` is removed.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.8.1...v1.0.0

## v0.8.1 - 2026-10-17

This release adds the consuming side of cursor pagination: reading a paginated list from an API and serving it on as a regular cursor page. It is additive; existing code needs no changes.

### Added

#### Cursor pages read from an API

`ReadModelCursorPaginator` serves the producing side, starting from an Eloquent query. An application that reads a list through `ApiClient` has no query and no model, only `data`, `meta` and cursor tokens it must not interpret. Rebuilding the other API's ordering and token format would break as soon as that API changes its sort. The cursors are therefore handed on unchanged.

```php
use Lava83\LaravelDdd\Infrastructure\Pagination\ApiCursorPageMapper;

$pages = new ApiCursorPageMapper;

$response = $api->get('v1/accounts', $pages->query(
    filter: ['status' => 'active'],
    perPage: 50,
    cursor: $request->query('cursor'),
));

return $pages->fromResponse(
    $response,
    path: '/accounts',
    mapItem: fn (array $payload) => AccountReadModel::fromArray($payload),
);












```
- **`RelayedCursorPaginator`:** a `CursorPaginator` subclass built from items, page size and the `next` / `prev` tokens of the neighbouring pages. Nothing is derived from the items, so read models need no sort column. `Resource::collection($page)` produces `data`, `links` and `meta` as usual, with your own URLs.
- **`RelayedCursor`:** keeps the token exactly as received. Laravel's `Cursor::encode()` rebuilds a token from decoded parameters, which is not guaranteed to give the same string back.
- **`ApiCursorPageMapper`:** reads `data` and `meta.{per_page,next_cursor,prev_cursor}` from an `Illuminate\Http\Client\Response` and builds the request query (`per_page`, `cursor`, `filter`, names configurable, unset values left out).
- **Loud failures:** an answer without `data`, `meta`, an integer `meta.per_page` or the two cursor keys, or with a token that is not a Laravel cursor, throws `ApiException`. A broken answer never reads as "last page, no results". An empty cursor string counts as no cursor.
- **Own links:** the page links use the path you pass in, so URLs of the API never leak into your responses. The request query stays in the links.

The mapper expects the shape a Laravel resource collection produces. An API with another shape needs a small mapper of its own that feeds `RelayedCursorPaginator`, which knows no token format.

### Upgrade notes

No action required. Nothing is bound in the container, and `ReadModelCursorPaginator` is unchanged. Applications that built a page value object for API lists themselves can replace it with `ApiCursorPageMapper` and return `Resource::collection($page)` directly.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.8.0...v0.8.1

## v0.8.0 - 2026-10-17

This release adds cursor pagination for read models and opt-in support for aggregates that live behind an HTTP API, and fixes `Entity::hydrate()` for models that do not carry every attribute. It is additive; existing database-backed code needs no changes.

### Added

#### Cursor pagination for read models

New `Infrastructure\Pagination\ReadModelCursorPaginator`, a `CursorPaginator` subclass for pages whose items are read models.

Laravel reads `next_cursor` / `prev_cursor` from the page items under the ORDER BY column name. After mapping a page to read models with `through()`, this fails with `Undefined property` as soon as the sort column (`account_id`) is not a property of the read model (`id`). A SELECT alias does not help, because the cursor `WHERE` clause cannot use one.

```php
use Lava83\LaravelDdd\Infrastructure\Pagination\ReadModelCursorPaginator;

return ReadModelCursorPaginator::fromPage(
    $this->baseQuery($filter)->orderBy('account_id')->cursorPaginate($perPage),
    fn (AccountModel $m) => AccountReadModelMapper::fromAccountModel($m),
);













```
- **Source tracking:** each read model keeps its source model, and the cursor values are read from there. The domain stays free of persistence knowledge.
- **Compatible:** still an `Illuminate\Pagination\CursorPaginator`, so return types and Scramble keep working.
- **Robust:** works with `filter()` / reordering of the collection and with `JsonResource` wrappers.
- **Unchanged Laravel behaviour:** query parameters stay in `links`; a cursor that does not match the ordering still throws `UnexpectedValueException`.
- **Naming:** the factory is called `fromPage`, not `map`. A static `map()` would shadow the paginator's collection forwarding, which Laravel uses when serialising resource collections.

#### API-backed aggregates (opt-in)

Aggregates that live behind an HTTP API instead of a table. Nothing is bound by the package, so pure database users do not notice it.

- **`ApiRepository`:** reads wrap `data` payloads in a `RemoteModel`. Writes are command-based, not diff-based: `commands()` maps each `DomainEvent` to the API call that realises it. All events must be mapped, otherwise `UnmappedDomainEvent` is thrown **before the first call**. Calls run in recording order, the aggregate is hydrated from the last response, and events are published afterwards. The calls are **not atomic**: if one fails, earlier calls have already happened and the events stay on the aggregate.
- **`RemoteModel`:** attribute bag for `fromState()` / `hydrate()`; `save()`, `delete()` and `newQuery()` throw a `LogicException`.
- **`ApiClient` with `ApiClientConfig`:** `get/post/patch/delete`, timeouts, and a status to `ApiException` hierarchy (`Unauthorized`, `Forbidden`, `NotFound`, `ValidationFailed`, `Unavailable`). Only GETs are retried (connection errors and 5xx); writes never are, there are no idempotency keys.
- **Authentication via `ApiAuthenticator`:** `ClientCredentialsAuthenticator` (token cached as a plain string, no `cache.serializable_classes` entry needed) and `StaticBearerAuthenticator`. An authenticator that also implements `RefreshableAuthenticator` gets one repeat after a 401; fixed credentials get none.
- **Loud failures:** responses without a `data` payload and token responses without an `access_token` throw instead of reading as "no results".

The host builds the `ApiClient` in its own service provider, so several APIs can live side by side. See "API-backed aggregates" in the README.

### Fixed

- **`Entity::hydrate()`** no longer crashes on models that do not carry `created_at`, and no longer casts a missing `version` to `0`. The base `Model` casts these columns, so `hasAttribute()` reported them as present even when the source never carried them (an API payload, a partial select). Absent values now leave the entity untouched. `persistedVersion` still comes from the model, so optimistic locking via `updateWithVersionGuard()` is unaffected.

### Upgrade notes

- **`Entity::hydrate()`:** a model that carries no `version` used to yield `persistedVersion() === 0` (and a guaranteed `ConcurrencyException` on update). It now keeps the entity default of `1`. Models loaded from a table with a `version` column are unaffected. If you select columns partially, include `version` before saving.
- **Paginating read models:** replace `->through(...)` on a cursor-paginated page with `ReadModelCursorPaginator::fromPage($page, $mapper)`. If you already have a local copy of this class (e.g. with a static `map()`), switch to the package class and rename the call to `fromPage()`. The return type stays `Illuminate\Pagination\CursorPaginator`.
- **Migrating a project-local API layer to the package:**
  - Replace the local `ApiRepository`, `RemoteModel`, `UnmappedDomainEvent`, HTTP exceptions and token DTO with the package classes (`Infrastructure\Repositories\ApiRepository`, `Infrastructure\Models\RemoteModel`, `Infrastructure\Api\Exceptions\*`).
  - Build the client from `ApiClientConfig` plus an authenticator and alias it as `Lava83\LaravelDdd\Infrastructure\Api\ApiClient`, otherwise the container cannot resolve the repositories (`ApiRepository` type-hints `ApiClient`). A thin subclass of `ApiClient` is fine for the project's own type hints.
  - Pass the token endpoint as `tokenPath` to `ClientCredentialsAuthenticator` (default `oauth/token`).
  - **Do not reuse an old cache key** that still holds a serialized token DTO: the package caches the access token as a plain string and would fail on the stale entry. Leave `cacheKey` unset (the default is derived from base URL and client id) or flush the old key on deploy. The `cache.serializable_classes` entry for the DTO can go.
  - Update `catch` blocks to the new exception classes (`NotFound`, `Forbidden`, `Unauthorized`, `ValidationFailed`, `Unavailable`, base `ApiException`), and any tests that assert on exception messages: they now read `API …` instead of a vendor-specific prefix.
  

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.7.0...v0.8.0

## v0.7.0 - 2026-09-30

### ⚠️ Breaking changes

#### `Entity::validate()` now returns an error bag keyed by property

`validate()` no longer returns a flat `list<string>`. It returns `array<string, list<string>>`: messages keyed by the name of the property they belong to.

```php
// Before
public function validate(): array
{
    return $this->scopes->isEmpty() ? ['Scopes must not be empty'] : [];
}

// After
/**
 * @return array<string, list<string>>
 */
public function validate(): array
{
    return $this->scopes->isEmpty() ? ['scopes' => ['Scopes must not be empty']] : [];
}














```
`isValid()` is unchanged (`validate() === []`).

**Migration:** update every `validate()` override in your entities and aggregates to return the keyed shape. PHP cannot enforce the array shape at runtime, so an override that still returns a plain list will not fail, but its messages end up under integer keys and are useless as field errors. PHPStan will flag it in your code once the return type is declared. The `make:aggregate` stub has been updated accordingly.

#### `ValidationException` carries the error bag

- New `ValidationException::errors(): array<string, list<string>>` returns the bag.
- `ValidationException::fromArray()` now expects the keyed shape and keeps it. `getMessage()` still returns all messages joined with a space, so existing message assertions and `ErrorResource` output are unchanged.
- An exception created directly (`new ValidationException('…')`, as the Value Objects do) has an empty bag: `errors() === []`.

Turning the bag into a `422` with field errors is left to the application, e.g. in your exception handler:

```php
use Illuminate\Validation\ValidationException as LaravelValidationException;
use Lava83\LaravelDdd\Domain\Exceptions\ValidationException as DomainValidationException;

$exceptions->render(function (DomainValidationException $e) {
    return $e->errors() === []
        ? null
        : throw LaravelValidationException::withMessages($e->errors());
});














```
### 🐛 Behaviour changes

#### Updates now enforce invariants and are atomic

Previously only the constructor validated an entity, so an update could leave it in an invalid state without any error.

`Entity::updateEntity()` now runs `validate()` after applying the changes:

- If an invariant is violated, the `old_*` values are written back, `dirty()` is cleared and a `ValidationException` is thrown. Value, `version()` and `updatedAt()` stay exactly as they were.
- `version` and `updatedAt` are only bumped after the check passes.
- This applies to every aggregate automatically, including changes made through `updateAggregateRoot()`. A rejected change records **no** domain event.
- `idFromPersistence()` goes through the same check. For an entity that was valid before, this has no effect.

**Migration:** code that relied on invalid intermediate states being accepted (e.g. building up an entity through several partial updates) will now throw. Either validate only the final state, or apply the related changes in a single `updateEntity()` / `updateAggregateRoot()` call. Guards you added in the application layer to check invariants after an update (`ensureValid()` and similar) can be removed.

#### Known limitation

The `$eventClass` check in `updateAggregateRoot()` still runs after the change was applied. An invalid event class therefore throws a `LogicException` with the state already changed. This is unrelated to the validation above and unchanged.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.14...v0.7.0

## v0.6.14 - 2026-09-29

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.13...v0.6.14

## v0.6.13 - 2026-09-14

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.12...v0.6.13

## v0.6.12 - 2026-09-13

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.11...v0.6.12

## v0.6.11 - 2026-09-02

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.10...v0.6.11

## v0.6.10 - 2026-09-01

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.9...v0.6.10

## v0.6.9 - 2026-09-01

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.8...v0.6.9

## v0.6.8 - 2026-09-01

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.7...v0.6.8

## v0.6.7 - 2026-08-31

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.6...v0.6.7

## v0.6.6 - 2026-08-27

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.5...v0.6.6

## v0.6.5 - 2026-08-23

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.4...v0.6.5

## v0.6.4 - 2026-08-22

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.3...v0.6.4

## v0.6.3 - 2026-08-22

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.2...v0.6.3

## v0.6.2 - 2026-08-12

### What's Changed

* Adds ReadModel and JsonResource for 201 responses by @lava83 in https://github.com/lava83/laravel-ddd/pull/27

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.6.0...v0.6.2

## v0.6.1 - 2026-08-10

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.14...v0.6.1

## v0.6.0 - 2026-08-09

### v0.6.0 - 2026-08-09

A new `make:aggregate` Artisan command scaffolds the core DDD building blocks for a bounded context in one step — the aggregate root, its identity Value Object, and an Eloquent model — with optional repository and entity-mapper generation. The package now also ships a publishable config file that controls the root namespace and how bounded contexts map onto the layer namespaces.

#### Added

- **`make:aggregate` — scaffold an aggregate and its supporting classes.** Given an aggregate name and a bounded context, the command always generates three files and can generate three more on request:
  
  Always:
  
  - the **identity Value Object** `{Name}Id` (in `Domain\…\ValueObjects\Identity`), extending the package's `Uuid` or `Integer` base;
  - the **aggregate root** `{Name}` (in `Domain\…\Aggregates`), typed `@extends Aggregate<{Name}Model, {Name}Id>`, with `create()` / `fromState()` factory methods and a `validate()` hook;
  - the **Eloquent model** `{Name}Model` (in `Infrastructure\…\Models`), extending `Lava83\LaravelDdd\Infrastructure\Models\Model`, with a `#[Table]` attribute derived from the snake-cased plural name and a `#[Fillable('name')]` placeholder.
  
  Optional:
  
  - `--with-repository` adds the **repository contract** `{Name}RepositoryContract` (`findAll`, `findOrFail`, `save`, `remove`) and the **Eloquent implementation** `Eloquent{Name}Repository`, with `save`/`remove` wrapped in a connection-aware transaction;
  - `--with-entity-mapper` adds the **entity mapper** `{Name}Mapper` (`@extends EntityMapper<{Name}, {Name}Model>`) with `toEntity()` / `toModel()` stubs to fill in.
  
- **Choice of identity type — UUID v7 or auto-increment integer.** Pass `--id-type=uuid` (default) or `--id-type=integer`, or pick from the prompt. UUID identities generate a `readonly` id via `{Name}Id::generate()` and add the `HasUuids` trait to the model; integer identities use `{Name}Id::new()`. An invalid `--id-type` fails the command with a clear message.
  
- **Interactive prompts with non-interactive fallback.** Run it bare and it prompts for the aggregate name, bounded context, id type, and whether to also create a repository and mapper (both default to yes). In non-interactive contexts (e.g. CI) it takes everything from arguments and options, defaults the id type to `uuid`, and only scaffolds the repository/mapper when their flags are present.
  
- **Layer-aware namespacing, driven by config.** Namespaces are built from the new `bounded_contexts_root_namespace` and honour `bounded_contexts_without_own_layers`:
  
  - `true` (default) — shared layers: `{Root}\{Layer}\{BoundedContext}\{Sub}`
  - `false` — each context owns its layers: `{Root}\{BoundedContext}\{Layer}\{Sub}`
  
  Target file paths are resolved from your `composer.json` PSR-4 map (longest-prefix match across `autoload` and `autoload-dev`), falling back to a top-level directory named after the root namespace.
  
- **Publishable config file `config/laravel-ddd.php`.** The service provider now registers the config file and the command. Two keys, both env-overridable:
  
  - `bounded_contexts_root_namespace` — default `App\BoundedContexts` (env `BOUNDED_CONTEXTS_ROOT_NAMESPACE`)
  - `bounded_contexts_without_own_layers` — default `true` (env `BOUNDED_CONTEXTS_WITHOUT_OWN_LAYERS`)
  
- **Safe writes and next-step guidance.** Existing files are reported as `SKIPPED (exists)` and left untouched unless you pass `--force`; each written file is listed as `CREATED`. After scaffolding, the command warns if the root namespace isn't autoloaded yet (with the PSR-4 snippet and `composer dump-autoload` to run) and prints the service-provider bindings to register — the mapper via `entity_mapper_resolver()->registerMapper(...)` and the repository via `$this->app->bind(Contract::class, Implementation::class)`.
  

```bash
# Interactive — prompts for everything
php artisan make:aggregate

# Fully specified
php artisan make:aggregate Order OrderProcessing \
    --with-repository --with-entity-mapper --id-type=uuid





























```
The generated files are skeletons: the model and mapper carry a `name` placeholder, and the aggregate's `validate()` and the mapper's `toModel()` are left for you to fill in.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.14...v0.6.0

## v0.5.14 - 2026-08-05

The Eloquent filter `Builder` gains two additions: reconstruct a filter set from a plain array (e.g. an HTTP request payload), and merge two filter sets with explicit control over whether existing filters may be overridden. Both are backward compatible — no breaking changes.

### Added

- **`Builder::fromArray()` — rebuild a filter Builder from an array.** The inverse of `toArray()`: it reconstructs a `Lava83\LaravelDdd\Infrastructure\Models\Filter\Builder` from the operator-array shape (`[['type' => '$eq', 'target' => …, 'value' => …], …]`), so a filter set that arrives over HTTP can be turned straight back into a Builder. Validation is strict — it throws the new `Lava83\LaravelDdd\Infrastructure\Models\Filter\Filters\Exceptions\FilterArrayNotValid` on a missing key, an unknown operator, or a value whose type does not match the operator. Carry the payload as JSON rather than bracket-notation query parameters: query-string values are always strings, which the numeric (`$gt`, `$gte`, `$lt`, `$lte`) and `$null` operators reject. See the new [Filtering](README.md#filtering) section for the request example.
  
- **`Builder::merge()` — combine two filter sets with override control.** Merges another Builder into this one and returns a **new** Builder, mutating neither operand. Behaviour is governed by the new `Lava83\LaravelDdd\Infrastructure\Models\Filter\Enums\MergeStrategy` enum:
  
  - `MergeStrategy::KeepExisting` (default) — appends the incoming filters and never removes an existing one, so default filters (e.g. tenant scoping) always survive.
  - `MergeStrategy::Override` — lets an incoming filter replace existing filters that match on **both** target and operator (type).
  
  This makes it safe to layer request-supplied filters on top of protected defaults: an existing filter can only be replaced when `Override` is passed explicitly.
  

```php
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Builder;
use Lava83\LaravelDdd\Infrastructure\Models\Filter\Enums\MergeStrategy;

$defaults = Builder::make()->eq('tenant_id', $tenantId);
$incoming = Builder::fromArray($decodedRequestFilters);

// Default: the tenant scope is preserved, incoming filters are appended.
$filters = $defaults->merge($incoming);

// Opt in to replacement — only for trusted filter sources.
$filters = $defaults->merge($incoming, MergeStrategy::Override);






























```
**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.13...v0.5.14

## v0.5.13 - 2026-08-03

### v0.5.13

EntityMappers now declare their persistence model **once**, as a static property, instead of threading it through every base-helper call.

#### ⚠️ Breaking

The `string $modelClass` parameter was removed from the protected `findOrCreateModel()` and `findOrCreateModelFillData()` helpers on `EntityMapper`. Mappers that extend the base class must declare the model as a static `$modelClass` property and drop the argument:

```php
// Before
final class ArticleMapper extends BaseMapper implements EntityMapper
{
    public static function toModel(Entity $entity): ArticleModel
    {
        return self::findOrCreateModelFillData($entity, ArticleModel::class, [
            'title' => (string) $entity->title(),
        ]);
    }
}

// After
final class ArticleMapper extends BaseMapper implements EntityMapper
{
    protected static ?string $modelClass = ArticleModel::class;

    public static function toModel(Entity $entity): ArticleModel
    {
        return self::findOrCreateModelFillData($entity, [
            'title' => (string) $entity->title(),
        ]);
    }
}































```
#### Added

- A `protected static ?string $modelClass` property on `EntityMapper`. Subclasses set it once; the base helpers read it via late static binding.
- `Lava83\LaravelDdd\Infrastructure\Mappers\Exceptions\ModelClassNotDefined` (extends `RuntimeException`), thrown when `findOrCreateModel()` / `findOrCreateModelFillData()` run without `$modelClass` set.

#### Fixed

- The default-attribute merge now resolves the primary-key name from the model via `getKeyName()` instead of assuming `'id'`, so mappers backing a model with a custom primary key fill the correct key.

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.12...v0.5.13

## v0.5.12 - 2026-08-03

### What's Changed

Domain Entities can now map themselves to their persistence models, and the package's advertised core — `Entity`, `Aggregate`, and the value-object identity family — gets its first comprehensive test coverage.

#### New features

- **`Entity::toState()` — entities map themselves to models.** A Domain Entity can now convert itself into its `Infrastructure\Models\Model` via its registered `EntityMapper`, alongside a new `entityMapper()` accessor. (`1f83467`)

#### Improvements

- **Centralized `Id` validation.** The base `Id` constructor now calls a protected, overridable `validate()` method, so every identity is validated on construction regardless of which factory method built it. `Integer` and `MongoObjectId` were updated to the new signature. (`27309a1`)
- **`Uuid::fromValue()` accepts more input types** — `UuidInterface`, `int`, and `string`. (`27309a1`)

#### Architecture

- New **`MapperContracts` Deptrac layer** lets the Domain depend on `EntityMapper` contracts, via a deliberate and documented dependency cycle (`MapperContracts` ↔ `Domain` / `InfraModel`) needed to carry entity and model types in mapper signatures. (`1f83467`)

#### Testing

First comprehensive unit coverage for the core building blocks:

- **`Entity`** — construction & validation, identity/equality, timestamps & version accessors, `updateEntity()` change tracking, `hasChanged()` across CarbonImmutable/enums/VOs/nested entities, serialization & hydration. (`c58a989`)
- **`Aggregate`** — event recording, querying & buffer management, `updateAggregateRoot()` event-handling strategies, reconstitution from state, owned-child change detection, and the `private`-property serialization trap. (`14e1d27`)
- **`Uuid` and the full `Id` family** (`Id`, `Integer`, `MongoObjectId`, `Uuid`) — construction, validation, equality, serialization, prefixing, display helpers, and collection operations. New `PlainTestId`, `IntegerTestId`, and `PrefixedTestId` fixtures. (`27309a1`, `fcb3b67`)

#### Documentation

- Consolidated scattered AI-guidance files into a single `CLAUDE.md` covering layering, non-negotiables, known gaps, and testing conventions. (`c58a989`)
- Documented the `Aggregate` serialization trap for `private` subclass properties in `.claude/domain.md` (use `protected` for identity and fields). (`14e1d27`)

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.11...v0.5.12

## v0.5.11 - 2026-07-26

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.10...v0.5.11

## v0.5.10 - 2026-07-14

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.9...v0.5.10

## v0.5.9 - 2026-07-02

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.8...v0.5.9

## v0.5.8 - 2026-06-30

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.7...v0.5.8

## v0.5.7 - 2026-06-30

### What's Changed

* refactor: Unify aggregate ID types to use generic Id VO by @lava83 in https://github.com/lava83/laravel-ddd/pull/26

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.6...v0.5.7

## v0.5.6 - 2026-06-30

### What's Changed

* feat: Add toEntity helper method on models by @lava83 in https://github.com/lava83/laravel-ddd/pull/25

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.5...v0.5.6

## v0.5.5 - 2026-06-29

### What's Changed

* feat: Provide default EntityMapperResolver and bind it by @lava83 in https://github.com/lava83/laravel-ddd/pull/24

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.4...v0.5.5

## v0.5.4 - 2026-06-29

### What's Changed

* Standardizes Eloquent model usage and type hints by @lava83 in https://github.com/lava83/laravel-ddd/pull/23

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.3...v0.5.4

## v0.5.3 - 2026-06-29

### What's Changed

* Adds polymorphic reference value object by @lava83 in https://github.com/lava83/laravel-ddd/pull/21
* Adds Sqid value object by @lava83 in https://github.com/lava83/laravel-ddd/pull/22

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.2...v0.5.3

## v0.5.2 - 2026-06-29

### What's Changed

* Adds integer ID value object by @lava83 in https://github.com/lava83/laravel-ddd/pull/20

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.1...v0.5.2

## v0.5.1 - 2026-06-29

### What's Changed

* refactor: Make Entity::id() return generic Id value object by @lava83 in https://github.com/lava83/laravel-ddd/pull/19

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.5.0...v0.5.1

## v0.5.0 - 2026-06-28

### What's Changed

* Adopts PHPStan, Pint, and Deptrac for QA by @lava83 in https://github.com/lava83/laravel-ddd/pull/17

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.2.0...v0.5.0

## v0.1.4.10 - 2026-03-23

### What's Changed

* Adds Eloquent query filtering capabilities by @lava83 in https://github.com/lava83/laravel-ddd/pull/15

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.9...v0.1.4.10

## v0.1.4.9 - 2026-03-19

### What's Changed

* Extends DateRange with period navigation by @lava83 in https://github.com/lava83/laravel-ddd/pull/14

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.8...v0.1.4.9

## v0.1.4.8 - 2026-03-07

### What's Changed

* Adds float type support to entities and aggregates by @lava83 in https://github.com/lava83/laravel-ddd/pull/13

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.7...v0.1.4.8

## v0.1.4.7 - 2026-02-07

### What's Changed

* Makes country and precision nullable by @lava83 in https://github.com/lava83/laravel-ddd/pull/12

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.6...v0.1.4.7

## v0.1.4.6 - 2026-02-07

### What's Changed

* Adds GeoAddress value object by @lava83 in https://github.com/lava83/laravel-ddd/pull/11

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.5...v0.1.4.6

## v0.1.4.5 - 2026-02-06

### What's Changed

* Fixes mapper return type by @lava83 in https://github.com/lava83/laravel-ddd/pull/10

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.4...v0.1.4.5

## v0.1.4.4 - 2026-02-04

### What's Changed

* Removes start/end of day mutation on DateRange by @lava83 in https://github.com/lava83/laravel-ddd/pull/9

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.3...v0.1.4.4

## v0.1.4.3 - 2026-01-28

### What's Changed

* Makes value objects extend ValueObject by @lava83 in https://github.com/lava83/laravel-ddd/pull/8

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.2...v0.1.4.3

## v0.1.4.2 - 2026-01-28

### What's Changed

* Extends allowed types for entity values by @lava83 in https://github.com/lava83/laravel-ddd/pull/7

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4.1...v0.1.4.2

## v0.1.4.1 - 2026-01-25

### What's Changed

* Fixes entity hydration and optimistic locking by @lava83 in https://github.com/lava83/laravel-ddd/pull/6

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.4...v0.1.4.1

## v0.1.4 - 2026-01-25

### What's Changed

* Fixes entity property handling and ID comparison by @lava83 in https://github.com/lava83/laravel-ddd/pull/3
* Fix/some bugs by @lava83 in https://github.com/lava83/laravel-ddd/pull/5

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.3...v0.1.4

## v0.1.3 - 2026-01-03

**Full Changelog**: https://github.com/lava83/laravel-ddd/compare/v0.1.2...v0.1.3
