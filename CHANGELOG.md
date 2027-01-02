# Changelog

All notable changes to `laravel-tenancy` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2027-01-02

The first stable release. Nothing to change when upgrading from 0.11. Breaking changes now only come in a new major version.

### Changed
- The README's comparison is checked against Tenancy for Laravel 3.10.1 and Spatie Multitenancy 4.4.0. It now covers PostgreSQL row-level security in Tenancy for Laravel v4, and the session middleware of both packages.
- The README and Boost files explain how to keep global data apart, how `hasManyThrough()` is scoped, and how `cache:clear` affects apps that reuse tenant keys.
- The README says that the package is tested on every server Octane supports, and that `Octane::concurrently()` and `Octane::route()` run with no tenant.

### Fixed
- A tenant key that the column can't hold answers 404 on PostgreSQL instead of 500: a number too large for an `integer` key, text for an integer route key that isn't the primary key, or a tenant header that isn't valid UTF-8.
- `tenant.record` failed on every request that changed the user's current tenant when PHP had the Swoole or Open Swoole extension, such as with Octane on either. Both define a global `defer()`, and the middleware called that one instead of Laravel's.

## [0.11.0] - 2027-01-01

### Changed
- **Breaking:** the `tenant` middleware alias is now `tenant.identify`. It only identified the tenant, so a route with `['auth', 'tenant']` and no `tenant` middleware group let any signed-in user open any tenant. The old name now throws and says what to use. **To upgrade:** nothing to do if you define a `tenant` middleware group, as the README shows. Otherwise use `['tenant.identify', 'tenant.required', 'tenant.member']`. See [UPGRADE](UPGRADE.md).

### Added
- [UPGRADE](UPGRADE.md) lists what to search for and change in your app for each breaking version since 0.8.

## [0.10.0] - 2026-12-31

### Changed
- **Breaking:** `$table->tenant()` now adds an index on the tenant column, as its documentation says. Only MySQL had one, because it indexes every foreign key; on PostgreSQL and SQLite, scoped queries could read the whole table. **To upgrade:** if a migration also has a separate `$table->index('team_id')` for that column, remove it and its `dropIndex()`, or running your migrations from scratch fails with a duplicate index. A chained `$table->tenant()->index()` and composite indexes can stay. Tables you already have don't change: on PostgreSQL and SQLite, run `php artisan tenancy:audit` and add the index it suggests, `$table->index(['team_id', 'created_at'])`, in a new migration. A plain `index('team_id')` there would be a duplicate on a new database.

### Fixed
- `$table->dropTenant()` now drops the index too, so it works on SQLite when the column is indexed.

## [0.9.0] - 2026-12-26

### Changed
- **Breaking:** with `--all`, `tenancy:run` and commands using `InteractsWithTenants` now stop at the first tenant that fails and exit with its code, as they did with `--tenant`. They used to run every tenant and always exit with 0. **To upgrade:** add `--continue-on-error` to a scheduled `--all` command that must reach every tenant.
- **Breaking:** these commands now print an error and exit with code 2 when given neither `--tenant` nor `--all`. They used to do nothing and exit with 0.

### Fixed
- `tenancy:run` can pass arguments and options to the command, as in `tenancy:run "reports:send --force" --all`. It used to fail with a "command not defined" error.
- `--continue-on-error` now covers exceptions, and works with `--all`. The exception is reported and the next tenant runs. The command still exits with a failure code.

## [0.8.7] - 2026-12-26

### Changed
- The package now requires `laravel/framework` instead of single `illuminate/*` packages. It already used parts of Laravel that aren't published on their own, so nothing changes for a Laravel app.

### Fixed
- `assertTenantIsolated()` now checks that a row can't move to another tenant, as the README says it does.

## [0.8.6] - 2026-12-23

### Fixed
- With `tenant.strict-switch`, a form submitted to a tenant that wasn't confirmed kept the form's own URL in `tenancy.intended`, so confirming the switch redirected to a POST-only URL and returned a 405. It now keeps the page the form was on, as Laravel's `redirect()->guest()` does. A JSON request also keeps the page that sent it.

## [0.8.5] - 2026-12-23

### Fixed
- The tenant column, and the current tenant column of a model using `TracksCurrentTenant`, stayed mass assignable on a model with the `#[Unguarded]` or `#[Guarded]` attribute. Both are now guarded however the model sets its guards. A write to another tenant was refused all along.
- A model with `protected $guarded = false` threw a `TypeError` when it used `BelongsToTenant` or `TracksCurrentTenant`.
- A model left with Laravel's default `$guarded = ['*']` accepted every column for the life of an instance created unguarded, as `forceCreate()` and factories do. Such an instance is now totally guarded again, as in Laravel: `update()` with an array throws a `MassAssignmentException`, unless the model lists its `$fillable` columns.

## [0.8.4] - 2026-12-22

### Added
- `tenancy.audit.ignore_tables` is now in the published config and the README. `tenancy:audit` already read it and suggested it.

### Fixed
- `tenancy:audit` crashed when an abstract model used `BelongsToTenant`. It now skips the abstract model and checks the models that extend it.
- `tenancy:audit` missed models in subfolders of `app/Models` and in apps with a root namespace other than `App`, and reported their tables as missing the trait.
- On a connection with a table prefix, `tenancy:audit` never reported a table missing the trait, or a foreign key that leaves out the tenant column.

## [0.8.3] - 2026-12-21

### Fixed
- Deleting a tenant inside a transaction that was rolled back left the tenant in place, but its waiting jobs failed with `TenantNoLongerExists`, even after `queue:retry`, and its `Cache::tenant()` started empty. Both are now dropped only once the delete is committed.
- A `NotTenantAware` job run on the `sync`, `deferred` or `background` connection could see the tenant bound where it ran. It now runs with no tenant, as it does on a worker, and the caller's tenant is restored afterwards. A job that relied on that tenant already had none on a worker.

## [0.8.2] - 2026-12-20

### Fixed
- On PostgreSQL, a tenant route key the tenant key column can't hold, such as `/nope/dashboard` with uuid or integer keys, returned a 500 instead of a 404. The lookup now refuses such a key before querying, as Laravel's route-model binding does for uuid and ulid keys.
- `TENANCY_CACHE_TTL` was ignored, because the environment gives a string and only an integer was accepted.

## [0.8.1] - 2026-12-17

### Fixed
- `whereHas()`, `has()`, `doesntHave()`, `withCount()`, `withSum()` and similar read every tenant's rows when a tenant-scoped model was related to itself, such as a category and its children. Laravel gives the related table an alias in that query, and the tenant condition was applied to the outer table instead. Rows of another tenant were counted when both tenants used the same linking value, such as a category code.

## [0.8.0] - 2026-12-12

### Added
- `Rule::existsInTenant()` and `Rule::uniqueInTenant()` validate ids and unique values against the current tenant's rows. Laravel's `exists` and `unique` rules read every tenant's rows, so a request could reference another tenant's record. The tenant key is bound as a value, and writing the rule into a rule string throws instead of dropping the tenant check.
- `$table->tenantForeign()` adds a foreign key that includes the tenant column, so the database refuses a reference to another tenant's row. `$table->dropTenantForeign()` removes it.
- `tenancy:audit` warns about foreign keys between scoped tables that leave out the tenant column.
- `Tenancy::confirmSwitch()` confirms a `tenant.strict-switch`, for the current tenant or the one passed.

### Fixed
- `tenant.strict-switch` counted the landing preference as confirmation, and `tenant.record` moves the preference on every GET, so a single visit to another tenant let the next request through without confirming. Confirmation is now kept in the session and given only by `Tenancy::confirmSwitch()`. A session starts confirmed for the landing preference it first saw, so a user's own tenant doesn't ask. Apps that confirm by calling `$user->switchTo()` need to call `Tenancy::confirmSwitch()` as well.

## [0.7.0] - 2026-12-10

### Added
- `php artisan tenancy:flush` forgets every cached tenant lookup and `Cache::tenant()` value, for when the tenants table is restored or imported. `migrate:fresh` and `migrate:refresh` now do the same automatically.

### Fixed
- `Cache::tenant()` keys didn't escape the tenant id, so tenants `acme` and `acme:x` could read each other's values. The id is now URL-encoded; integer ids and plain string ids keep their keys.
- A tenant created under a deleted tenant's key, such as a reused string key or an id handed out again, read the deleted tenant's `Cache::tenant()` values and ran its pending queued jobs. Deleting a tenant through the model now gives its successor a fresh `Cache::tenant()` namespace, and the deleted tenant's jobs fail with `TenantNoLongerExists`.
- A cached route-key lookup was trusted without checking the database, so after `migrate:fresh`, or a tenant deleted or renamed by a query, tenant pages returned 404 or served the wrong tenant until the cache expired. A cached tenant is now checked before it's used, and a stale entry is dropped.
- Every unknown route key was cached as a miss for the full TTL, and every spelling the database treats as equal (`01` for `1`, or another letter case) got its own entry. Misses are no longer cached, only a tenant's own route key is, and keys over 255 characters are refused before any query.
- The README and Boost skill showed `tenancy:run "cache:clear" --tenant=acme`, which clears the whole cache store, not one tenant's. The example now runs an app command, and the docs say store-wide commands aren't scoped.

## [0.6.0] - 2026-12-09

### Added
- `Tenancy::routeKeyName()` and `Tenancy::routeKeyFor($tenant)` return the column and value that identify a tenant in URLs, from `tenancy.tenant.route_key`.

### Fixed
- Responses whose tenant a header could choose (`HeaderTenantResolver`, alone or in a chain) didn't vary on that header, so a shared cache keyed on the URL could serve one tenant's response to another. The package now adds the tenant header to `Vary`, merged into a single header line so `HandlePrecognitiveRequests` keeps it.
- Tenant URL defaults, the landing redirect, the switch-confirmation redirect and route-key cache eviction used the model's route key instead of `tenancy.tenant.route_key`, the column tenants are looked up by. With the two set differently, links could lead to another tenant, and evicting a tenant with an integer route key threw a `TypeError`.
- Route-model binding could run before `IdentifyTenant`, `RequireTenant` and `EnsureTenantMember`, letting a non-member tell unknown tenants and records from existing ones. The package now places them ahead of `SubstituteBindings` in the middleware priority.
- `EnsureTenantMember` left the tenant bound while a non-member's 404 rendered. It now ends the tenant first, so the 404 renders as it does for an unknown tenant.
- The `Tenancy::resolveUsing()` closure and `Tenancy::shouldQueueBeTenantAware()` were lost when queue workers or Octane flushed scoped instances, silently falling back to the configured resolver. They are now kept for the life of the process.
- The documented API-key resolver bound a request with no key to a tenant with no key. The README and Boost skill now return `null` for a missing key and look up hashed keys.

## [0.5.0] - 2026-12-08

### Added
- `CrossTenantAccessGranted` carries `$model`, the model whose scope lifted isolation (`null` for `Tenancy::crossTenant()`), and `$target`, the tenant given to `forTenant()`.

### Fixed
- `BelongsToTenant` and `TracksCurrentTenant` made every column of a model left with Laravel's default `$guarded = ['*']` mass assignable, except the tenant column, because adding that column to `['*']` stops Laravel treating the model as fully guarded. Such a model now stays fully guarded.
- `tenant.member` (`EnsureTenantMember`) and `resolveLandingTenant()` treated a user implementing `IsTenant` as the tenant whenever their keys matched, so user 7 passed the membership check for team 7. The user is now the tenant only when it is the same record (same table and connection), and otherwise falls through to the membership check. `Tenancy::is($tenant)` compares records the same way.
- The `acrossTenants()` and `forTenant()` scopes lifted tenant isolation without dispatching `CrossTenantAccessGranted`. They now dispatch it, `forTenant()` only for a tenant other than the current one.

## [0.4.1] - 2026-12-07

### Fixed
- A job on the `sync` connection ended the caller's tenant when it finished, so the rest of the request ran with no tenant: strict mode threw, and lenient mode read and wrote every tenant. The caller now gets its tenant back, even if the job switched or ended it.
- A `sync` job dispatched inside `Tenancy::crossTenant()` ran, and ran `failed()`, with access to every tenant. `sync` jobs now always run isolated, and the caller's `crossTenant()` is still active afterwards.
- A failing `sync` job's `failed()` ran after its tenant had been ended. `failed()` now runs in the job's tenant on every connection, and the tenant is ended or restored only once the job is done.
- A `sync` or `deferred` job whose tenant had been deleted still ran `handle()`. It now fails with `TenantNoLongerExists` without running `handle()`, `failed()` runs with no tenant, and a `sync` dispatch throws the exception.
- Jobs on the `background` connection ran with no tenant, because Laravel builds their payload in a child process. They now run in the tenant that dispatched them.

## [0.4.0] - 2026-12-04

### Fixed
- After-commit jobs on the `sync` connection (`afterCommit()`, `ShouldQueueAfterCommit`, `'after_commit' => true`) ran in the tenant bound when the transaction committed, not the one that dispatched them. A job dispatched inside `runFor()` within a transaction opened under another tenant ran, and wrote, as that other tenant. They now run in the dispatching tenant, once the transaction commits, and never on rollback.
- `Tenancy::runFor($tenant, fn () => dispatch($job))` dispatched the job after `runFor()` had restored the previous tenant, because Laravel only dispatches a returned `PendingDispatch` when it is destroyed. The job was stamped with, and ran as, the previous tenant, or no tenant. `runFor()` now dispatches it while the tenant is bound and returns `null` in its place.
- `defer()` callbacks ran as whatever tenant was bound when Laravel flushed them: with no tenant after a tenant request or a queued job, and as the inner tenant when an `Artisan::call()` inside `runFor()` flushed them. They now run as the tenant they were registered under.
- `app()->terminating()` callbacks and after-response dispatches (jobs and batches) ran with no tenant after a tenant request, and as the request's tenant when registered inside `runFor()`. They now run as the tenant they were registered under. In a queue worker, a tenant job's after-response dispatches run straight away, in its tenant.
- `runFor()` inside `Tenancy::crossTenant()` kept cross-tenant access, so its queries read and wrote every tenant. `runFor()` now always starts isolated.
- `runFor()` now also sends returned broadcasts, and pending dispatches or broadcasts returned in an array or collection, while the tenant is bound. They come back as `null`.
- Inside a tenant request, `route()` kept filling in the request tenant's key inside `runFor()`, `each()` and after `initialize()`. The tenant URL default now follows the bound tenant, and is cleared when the request ends and at the start of the next one.

## [0.3.1] - 2026-12-01

### Fixed
- Builder `insert()`, `insertGetId()`, `insertOrIgnore()`, `insertOrIgnoreReturning()`, `upsert()` and the insert branch of `updateOrInsert()` could write rows into another tenant, or with no tenant. Rows are now stamped with the current tenant, and a row for another tenant throws `CrossTenantWriteDenied`.
- An `upsert()` whose unique key matched another tenant's row overwrote that row. The update clause now only changes the current tenant's rows.
- A multi-row insert or upsert whose rows had different columns could shift a value into the tenant column. Such rows now throw `UnsupportedTenantQuery`.
- A builder `update()`, `increment()` or upsert update clause could move rows to another tenant. It now throws `TenantOwnershipImmutable` unless run inside `Tenancy::crossTenant()` or with `acrossTenants()`.
- `saveQuietly()`, `createQuietly()` and `withoutEvents()` skipped tenant stamping on create.

### Changed
- `insertUsing()` and `insertOrIgnoreUsing()` on a tenant-scoped model are refused unless the query uses `acrossTenants()` or runs inside `Tenancy::crossTenant()`.

## [0.3.0] - 2026-12-01

### Added
- `HasTenantRelations` trait with `belongsToManyInTenant()`, `morphToManyInTenant()` and `morphedByManyInTenant()`. They take Laravel's arguments and only read and write the current tenant's pivot rows: reads, eager loads, `whereHas`, `withCount` and pivot writes.
- `TenantPivot` and `TenantMorphPivot` default pivot models.

### Fixed
- An `OR` in raw SQL (`whereRaw`, condition expressions, raw values) or one added by a later global scope could widen the tenant constraint to other tenants. The tenant predicate is now always applied as `(conditions) AND tenant = ?`.
- `forceDelete()`, `updateOrInsert()`, `updateFrom()`, and writes after `withoutGlobalScopes()` or on `toBase()`/`getQuery()` ran without any tenant constraint.
- An `orWhere()` added to a `toBase()` query, an `OR` from a scope added to one query, and a `toBase()` query held over from another tenant could read other tenants' rows. Scoped queries are now re-checked before they run.
- Saving, reloading (`fresh()`, `refresh()`) or deleting a composite-key pivot could read or change the same key pair in another tenant. Instance writes are now bound to the row's own tenant.
- `tenancy:audit` no longer reports the package's default pivot models as tables to audit.

### Changed
- A tenant-scoped model can no longer override `newBaseQueryBuilder()`; queries on it throw `UnsupportedTenantQuery`. Custom Eloquent builders are unaffected.
- `truncate()` on a tenant-scoped model is refused unless the query uses `acrossTenants()` or runs inside `Tenancy::crossTenant()`.
- Writes after `withoutGlobalScopes()` are constrained to the current tenant, and throw `TenantContextMissing` in strict mode with no tenant. Use `acrossTenants()` or `Tenancy::crossTenant()` to write across tenants.
- `forTenant()` also constrains writes to the given tenant.
- `increment()` and `decrement()` on a model instance update the row's own tenant rather than requiring it to be the current tenant.
- Where clauses of tenant-scoped queries are wrapped in parentheses in the generated SQL.

### Removed
- The `withoutTenancy()` query scope. Use `acrossTenants()`, which does the same thing.

## [0.2.0] - 2026-08-09

### Added
- `switchToDefault()` on `TracksCurrentTenant` — switches the user to their first accessible tenant, or clears the preference if none exist.
- `URL::defaults()` in `IdentifyTenant` middleware — `route()` helper now auto-fills the tenant parameter without manual passing.
- `defaultLandingTenant()` improved with `method_exists` duck-typing — users who forget to override get a sensible default from `tenants()->first()` instead of a hard crash.

### Fixed
- `RedirectToCurrentTenant` no longer causes an infinite redirect loop when applied to the landing route itself.
- Removed redundant `$this->index()` from `tenant()` migration macro — the foreign key already creates an index.
- `tenancy:install` now shows `vendor:publish` output for better install feedback.

## [0.1.1] - 2026-08-09

### Changed
- Internal improvements.

## [0.1.0] - 2026-08-09

### Added

#### Core
- `TenancyManager` — scoped singleton that holds the current tenant. Supports `initialize()`, `end()`, `runFor()` (with automatic restore), `each()` (chunked iteration), and depth-counted `crossTenant()` for nesting. Bound as `scoped()` for Octane safety.
- `Tenancy` facade with `current()`, `currentOrFail()`, `id()`, `idOrFail()`, `initialized()`, `is()`, `crossTenant()`, `runFor()`, `each()`, `resolveUsing()`, and `foreignKey()`.
- `tenant()` and `tenant_id()` global helpers.
- `IsTenant` marker interface — no methods required, any Eloquent model can be a tenant.
- `TenantMembership` contract for models that belong to multiple tenants (team switcher pattern).
- `NotTenantAware` marker interface to opt jobs out of tenant context propagation.
- Laravel `Context` integration — `tenant_id` is added/removed from the context bag on initialize/end.

#### Scoping and Write Guards
- `BelongsToTenant` trait — global scope filtering, auto-stamping on create, `CrossTenantWriteDenied` on wrong-tenant writes, `TenantOwnershipImmutable` on tenant column changes, mass-assignment guard on the foreign key.
- `TenantScope` — qualified-column read filter. Throws `TenantContextMissing` in strict mode, warns once per model in lenient mode, suspended inside `crossTenant()`.
- `withoutTenancy()`, `acrossTenants()`, and `forTenant($tenant)` query scopes on scoped models.
- Per-model `$tenantForeignKey` override for legacy schemas with non-standard column names.

#### Schema and Migrations
- `TenantColumn` — single source of truth for column type inference. Reads config, then checks `HasUuids`/`HasUlids`/key metadata. Never falls back silently.
- `$table->tenant()` Blueprint macro — typed column + index + cascading FK. Returns the column definition so `->nullable()` chains. Accepts an optional custom column name.
- `$table->tenantKey()` — column only, no FK or index.
- `$table->currentTenant()` — nullable + `nullOnDelete` for the landing-preference column.
- `$table->dropTenant()` and `$table->dropCurrentTenant()` — drops FK + index before column for SQLite/MySQL compatibility.

#### Resolution
- `PathTenantResolver` — resolves from a route parameter (default).
- `HeaderTenantResolver` — resolves from an HTTP header (`X-Tenant`).
- `ChainTenantResolver` — tries multiple resolvers, first non-null wins.
- `Tenancy::resolveUsing()` — closure-based resolution for custom strategies.
- `EloquentTenantRepository` with per-request memo, route-key-to-id cache, and negative miss caching.
- `TenantCacheInvalidator` — listens for tenant model updates/deletes and invalidates both old and new route keys.

#### HTTP Middleware
- `IdentifyTenant` — resolves and binds the tenant; hands the model to `SubstituteBindings`; ends context in `terminate()`. Dev-time guard throws if it runs after `SubstituteBindings`.
- `RequireTenant` — returns 404 when no tenant is bound.
- `EnsureTenantMember` — returns 404 (not 403, to avoid customer enumeration) for non-members. Identity path so tenant-is-user apps need no pivot table.
- `RecordsCurrentTenant` — updates the user's landing preference on safe (GET) requests. Fires `TenantContextChanged` synchronously, defers the actual write.
- `RedirectToCurrentTenant` — sends tenant-less requests to the user's last tenant.
- `RequireExplicitSwitch` — opt-in friction gate for hard tenant boundaries; preserves the intended URL in the session.
- Middleware aliases registered automatically: `tenant`, `tenant.required`, `tenant.member`, `tenant.record`, `tenant.landing`, `tenant.strict-switch`.

#### Current Tenant Tracking
- `TracksCurrentTenant` trait — `switchTo()` (via `saveQuietly`), `currentTenantIs()`, `forgetCurrentTenant()`, and self-healing `resolveLandingTenant()` that recovers from deleted tenants and revoked memberships.
- `HasTenants` trait — many-to-many `tenants()` relation and `belongsToTenant()` check.
- `TenantContextChanged` event with `isFirstTenant()` and `isExternalNavigation()` helpers.

#### Queues
- `TenantQueueBinder` — stamps tenant id into every queue payload via `Queue::createPayloadUsing()`. Covers jobs, closures, mailables, notifications, chains, and batches. Restores context on `before`, resets on `after`/`failing`/`exceptionOccurred`/`looping`.
- Jobs whose tenant was deleted between dispatch and processing fail with `TenantNoLongerExists`.
- `NotTenantAware` interface to opt individual jobs out.

#### Console
- `tenancy:run` command — runs any artisan command inside one or more tenant contexts. Supports `--tenant=slug` (repeatable), `--all`, and `--continue-on-error`.
- `InteractsWithTenants` trait for custom commands — adds tenant options automatically, calls `handleForTenant()` per tenant.
- `tenancy:install` — detects the tenant model, publishes config, prints resolved conventions.
- `tenancy:audit` — six checks over live schema and models: missing `BelongsToTenant` trait, non-composite unique indexes, missing leading index, column type drift, missing foreign key, and strict mode status. Supports `--json` and `--fail-on=warn|error` for CI.

#### Cache
- `Cache::tenant()` macro — returns a `TenantCache` decorator that prefixes keys with the tenant id. Never mutates the global cache prefix. Throws `TenantContextMissing` when no tenant is bound.

#### Testing
- `InteractsWithTenancy` trait with `actingAsTenant()` and `assertTenantIsolated()` — verifies read isolation, count isolation, cross-tenant write rejection, and missing-context throw in a single call.

#### Events
- `TenancyInitialized`
- `TenancyEnded`
- `CrossTenantAccessGranted`
- `TenantResolutionFailed`
- `TenantContextChanged`

#### AI / Laravel Boost
- AI guidelines (`resources/boost/guidelines/core.blade.php`) — loaded upfront by Boost with package conventions, key classes, migration macros, and middleware aliases.
- `laravel-tenancy-development` agent skill — on-demand instructions for scoping models, migrations, middleware, resolvers, cross-tenant queries, queues, cache, and console commands.
- `laravel-tenancy-testing` agent skill — on-demand instructions for `actingAsTenant()`, `assertTenantIsolated()`, and writing tenant-aware tests.

#### Exceptions
- `TenancyException` (base)
- `TenantContextMissing`
- `CrossTenantWriteDenied`
- `TenantOwnershipImmutable`
- `TenantNotResolvable`
- `TenantNoLongerExists`
