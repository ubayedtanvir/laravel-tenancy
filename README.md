<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="art/logo-horizontal-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="art/logo-horizontal.svg">
    <img src="art/logo-horizontal.svg" alt="Laravel Tenancy — Single-database multi-tenancy for Laravel" width="420">
  </picture>
</p>

<p align="center">
  <strong>Single-database multi-tenancy for Laravel that fails closed.</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/ubayedtanvir/laravel-tenancy"><img src="https://img.shields.io/packagist/v/ubayedtanvir/laravel-tenancy.svg?style=flat-square" alt="Latest Version on Packagist"></a>
  <a href="https://github.com/ubayedtanvir/laravel-tenancy/actions/workflows/tests.yml?query=branch%3Amain"><img src="https://img.shields.io/github/actions/workflow/status/ubayedtanvir/laravel-tenancy/tests.yml?branch=main&label=tests&style=flat-square" alt="GitHub Tests Action Status"></a>
  <a href="https://phpstan.org/"><img src="https://img.shields.io/badge/PHPStan-level%2010-brightgreen.svg?style=flat-square" alt="PHPStan Level 10"></a>
  <a href="https://packagist.org/packages/ubayedtanvir/laravel-tenancy"><img src="https://img.shields.io/packagist/dt/ubayedtanvir/laravel-tenancy.svg?style=flat-square" alt="Total Downloads"></a>
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/ubayedtanvir/laravel-tenancy.svg?style=flat-square" alt="License"></a>
</p>

---

Laravel Tenancy adds single-database multi-tenancy to Laravel the way you'd expect a first-party feature to work — implement a marker interface on your tenant model, add a trait to scoped models, and the package handles query filtering, write stamping, foreign keys, and middleware. It follows Laravel conventions so there's almost nothing to configure if your app already follows them.

Where it differs from existing packages: this one is built specifically for shared-schema tenancy, and it **fails closed**. A query without a tenant context throws an exception, a write to the wrong tenant is rejected, and the tenant column is immutable after creation. You catch the bug in your test suite, not in a customer's data.

```php
final class Team extends Model implements IsTenant {}

final class Invoice extends Model
{
    use BelongsToTenant;
}

// migration
$table->tenant();   // uuid, ulid, or bigint — figured out from your model
```

> [spatie/laravel-multitenancy](https://github.com/spatie/laravel-multitenancy) and [stancl/tenancy](https://github.com/archtechx/tenancy) are great if you need a database per tenant. This package does shared-schema only — one database, row-level isolation.

---

## How It Compares

Most shared-schema tenancy packages add a global scope. The difference is what happens at the edges: the queries a global scope doesn't see, and the mistakes it doesn't catch. This package is built around those edges.

| | This package | [Tenancy for Laravel](https://tenancyforlaravel.com) v3 | [Spatie Multitenancy](https://spatie.be/docs/laravel-multitenancy) v4 |
|---|:-:|:-:|:-:|
| **Isolation model** | | | |
| Shared schema, row-level scoping | ✓ | ✓ | ✗ (scope rows yourself) |
| Database per tenant | ✗ | ✓ | ✓ |
| PostgreSQL row-level security | ✗ | ✗ ([v4](#tenancy-for-laravel-v4)) | ✗ |
| **Isolation guarantees** | | | |
| Throws when a scoped query runs with no tenant | ✓ (default) | ✗ (query runs unscoped) | — |
| Rejects writes into another tenant | ✓ | ✗ | — |
| Tenant column immutable and mass-assignment guarded | ✓ | ✗ | — |
| Raw SQL `OR` can't widen the tenant filter | ✓ | ✗ | — |
| `forceDelete`, `updateOrInsert`, `withoutGlobalScopes()` writes stay in the tenant | ✓ | ✗ | — |
| Builder `insert()` and `upsert()` stay in the tenant | ✓ | ✗ | — |
| `truncate()` refused while a tenant is active | ✓ | ✗ | — |
| Tenant-scoped pivot relations | ✓ (`belongsToManyInTenant()`) | ✗ | — |
| Cross-tenant queries are explicit | ✓ | ✓ (`withoutTenancy()`) | — |
| Crossing tenants fires an event you can audit | ✓ | ✗ | — |
| **Tooling** | | | |
| Schema auditor (`tenancy:audit`) | ✓ | ✗ | ✗ |
| Test helper that asserts isolation | ✓ | ✗ | ✗ |
| Laravel Boost support | ✓ (guidelines and skill) | ✗ | ✓ (skill) |
| **The usual features** | | | |
| Tenant-aware queued jobs | ✓ | ✓ | ✓ |
| Tenant-scoped cache | ✓ (`Cache::tenant()`) | ✓ (stores with tags) | ✓ (key prefix) |
| Run artisan commands per tenant | ✓ (`tenancy:run`) | ✓ (`tenants:run`) | ✓ (`tenants:artisan`) |
| Identify tenant by path or header | ✓ | ✓ | Custom finder |
| Identify tenant by domain or subdomain | Custom resolver | ✓ | ✓ (domain) |
| Stops a session from moving to another tenant | Until confirmed (`tenant.strict-switch`) | ✓ (`ScopeSessions`) | ✓ (`EnsureValidTenantSession`) |
| Tenant-aware filesystem | ✗ | ✓ | ✗ |

✓ built in. ✗ not provided. — not applicable, because the package doesn't scope rows.

Checked in January 2027 against the source code and documentation of Tenancy for Laravel 3.10.1 and Spatie Multitenancy 4.4.0. Corrections are welcome.

<a id="tenancy-for-laravel-v4"></a>
**Tenancy for Laravel v4** is in early access and has no tagged release yet. Its model trait scopes queries the way v3 does, but it can also use [PostgreSQL row-level security](https://v4.tenancyforlaravel.com/postgres-rls/). The database then filters the tables it covers for every query a tenant runs, including raw SQL and joins, which this package doesn't scope. Its documentation calls the feature experimental, and says it isn't a security boundary against code running in the tenant context. It needs PostgreSQL. This package works on SQLite, MySQL and PostgreSQL.

**Choose this package** when all tenants share one database and you want isolation enforced for you: a missing tenant, a raw `OR` or a `forceDelete()` on a scoped model can't quietly reach another tenant's rows.

**Choose another package** when you need a database per tenant, built-in domain identification, a tenant-aware filesystem, or row-level security in the database.

---

## Requirements

- PHP 8.4+
- Laravel 13

---

## Installation

```bash
composer require ubayedtanvir/laravel-tenancy
```

```bash
php artisan tenancy:install
```

The install command figures out your tenant model, foreign key, and column type, then tells you what it picked.

---

## Quick Start

### 1. Mark your tenant model

```php
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

final class Team extends Model implements IsTenant
{
    use HasUuids; // or HasUlids, or just auto-increment — doesn't matter
}
```

`IsTenant` is a marker interface. No methods to implement. Any model works — Team, User, Store, whatever your app calls a tenant.
Foreign keys follow Laravel's `getForeignKey()` convention. If you follow the convention, there's nothing to configure.

### 2. Scope your models

```php
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

final class Invoice extends Model
{
    use BelongsToTenant;
}
```

This adds a global scope, auto-stamps the tenant on create, guards the column against mass assignment (a model left with Laravel's default `$guarded = ['*']` stays fully guarded), throws on cross-tenant writes, and makes the tenant column immutable. It also gives you `acrossTenants()` and `forTenant($tenant)` scopes.

### 3. Migration

```php
Schema::create('invoices', function (Blueprint $table) {
    $table->id();
    $table->tenant();   // foreign key, index, cascade — all wired
    $table->string('number');
    $table->timestamps();

    $table->unique(['team_id', 'number']); // unique per tenant, not globally
});
```

`$table->tenant()` looks at your tenant model and picks the right column type. It indexes the column, so don't add a separate `$table->index('team_id')`. Add composite indexes, such as `['team_id', 'created_at']`, where your queries need them. `$table->dropTenant()` removes the column with its foreign key and index.

### 4. Middleware

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->group('tenant', [
        \UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant::class,
        \UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant::class,
        \UbayedTanvir\LaravelTenancy\Http\Middleware\EnsureTenantMember::class,
    ]);
})
```

The package also registers them as aliases, if you'd rather list them on a route: `['tenant.identify', 'tenant.required', 'tenant.member']`. `tenant.identify` alone doesn't check membership, so leave out `tenant.member` only on pages anyone may see. There is no `tenant` alias: without the group above, a route that uses `tenant` throws.

The package adds these three to Laravel's middleware priority, ahead of `SubstituteBindings`, so the tenant is resolved and non-members are refused before route-model binding runs, even though the `web` group comes first. If you replace the priority list with `$middleware->priority([...])`, keep them before `SubstituteBindings`.

### 5. Routes

```php
Route::middleware(['web', 'auth', 'tenant'])
    ->prefix('{tenant}')
    ->as('tenant.')
    ->group(base_path('routes/tenant.php'));
```

Now `/acme/invoices` queries acme's data and `/globex/invoices` queries globex's. No tenant context = exception.

## Tenant Resolution

Three resolvers ship out of the box:

```php
// config/tenancy.php

'resolver' => PathTenantResolver::class,           // /acme/dashboard (default)
// or
'resolver' => HeaderTenantResolver::class,         // X-Tenant: acme
// or
'resolver' => [                                    // chain — first match wins
    HeaderTenantResolver::class,
    PathTenantResolver::class,
],
```

For anything custom, register a closure in a service provider's `boot()` method. It's kept for the life of the process, across queue jobs and Octane requests:

```php
// app/Providers/AppServiceProvider.php, in boot()
Tenancy::resolveUsing(function (Request $request) {
    $token = $request->bearerToken();

    // Never query with a missing key: where('api_key_hash', null)
    // matches every tenant that has no key.
    if (blank($token)) {
        return null;
    }

    return Team::firstWhere('api_key_hash', hash('sha256', $token));
});
```

Store API keys hashed, as above, and look tenants up by the hash.

When a header can choose the tenant (`HeaderTenantResolver`, alone or in a chain), the package adds the tenant header to the response's `Vary` header. A custom resolver is yours to describe: if it reads a header, add it to `Vary` yourself.

The path and header resolvers cache which tenant a route key belongs to, in `tenancy.cache.store` for `tenancy.cache.ttl` seconds. A cached tenant is checked against the database before it's used, so a tenant deleted or renamed outside Eloquent is never served from the cache. Unknown keys aren't cached, and keys over 255 characters are refused without a query.

---

## Cross-Tenant Queries

When you need to reach across tenants, you can — but it's always explicit:

```php
Tenancy::crossTenant(fn () => Invoice::count());

Invoice::query()->forTenant($otherTeam)->get();

Invoice::query()->acrossTenants()->count();
```

Each of them dispatches a `CrossTenantAccessGranted` event, so you can log or audit it. `forTenant()` dispatches it only when you pass a tenant other than the current one. The event carries the current tenant (`$tenant`), the model whose scope lifted isolation (`$model`, `null` for `crossTenant()`), and the tenant `forTenant()` was given (`$target`):

```php
Event::listen(function (CrossTenantAccessGranted $event) {
    Log::notice('Cross-tenant access', [
        'tenant' => $event->tenant?->getKey(),
        'model' => $event->model,
        'target' => $event->target,
    ]);
});
```

To review where your app uses them, search for the names:

```bash
grep -rnE 'crossTenant|acrossTenants|forTenant' app
```

That finds the package's own opt-outs, and only those. Laravel has ways around a model's scopes too, and they dispatch no event, so review these as well:

```bash
grep -rnE 'withoutGlobalScope|getQuery|toBase|DB::' app
```

### How the tenant constraint is applied

The tenant predicate is added after your model's other global scopes, as `(your conditions) AND tenant_id = ?`. An `orWhere()` or a raw `whereRaw("a OR b")` can't widen it, whether it comes from your query or from one of those scopes.

Every write is checked before it runs, including the ones Laravel runs without global scopes: `forceDelete()`, `updateOrInsert()`, `updateFrom()`, writes after `withoutGlobalScopes()`, and writes on `toBase()` or `getQuery()`. If the tenant predicate is missing or no longer last, it's added. To write across tenants on purpose, use `acrossTenants()` or `Tenancy::crossTenant()`. `truncate()` would empty every tenant's rows, so it's refused unless you opt out the same way.

Builder inserts are stamped with the current tenant too: `insert()`, `insertGetId()`, `insertOrIgnore()`, `upsert()` and the insert branch of `updateOrInsert()`. So are quiet saves such as `saveQuietly()` and `createQuietly()`. A row that names another tenant throws `CrossTenantWriteDenied`, and an update that sets another tenant throws `TenantOwnershipImmutable`. An `upsert()` only updates the current tenant's rows. If its unique key matches another tenant's row, that row is left unchanged. Rows passed to one insert must have the same columns. `insertUsing()` is refused, because rows from a subquery can't be checked.

Saving, reloading or deleting a model instance always targets that row's own tenant, whichever tenant is current.

Custom Eloquent builders work as usual: there's nothing to extend. The only thing a tenant-scoped model can't do is replace the base query builder by overriding `newBaseQueryBuilder()`. That throws, rather than run queries the package can't check.

Reads are checked again just before they run. A condition added after the tenant predicate (an `orWhere()` on `toBase()`, or a scope added to one query with `withGlobalScope()`) is grouped, and a base query held over from another tenant is re-scoped to the current one.

`getQuery()` and `withoutGlobalScopes()` stay as Laravel defines them: their reads have no tenant scope. Writes on them are still checked.

---

## Pivot Tables

When a pivot table has a tenant column, for example a global user holding different roles in each tenant, add the `HasTenantRelations` trait and define the relation with `belongsToManyInTenant()` instead of `belongsToMany()`:

```php
use UbayedTanvir\LaravelTenancy\Concerns\HasTenantRelations;

final class User extends Authenticatable
{
    use HasTenantRelations;

    public function roles(): BelongsToMany
    {
        return $this->belongsToManyInTenant(Role::class)->using(RoleUser::class);
    }
}

final class RoleUser extends Pivot
{
    use BelongsToTenant;
}
```

The relation then only reads and writes the current tenant's pivot rows. That covers lazy and eager loads, `whereHas()`, `withCount()`, `attach()`, `sync()`, `toggle()`, `detach()` and `updateExistingPivot()`. The tenant is resolved when the query runs, so a relation built in one tenant and run in another follows the tenant that is current. With no tenant bound in strict mode, it throws.

- `belongsToManyInTenant()`, `morphToManyInTenant()` and `morphedByManyInTenant()` take the same arguments as their Laravel counterparts.
- The pivot model must use `BelongsToTenant`. If the relation doesn't name one, the package's `TenantPivot` (or `TenantMorphPivot`) is used.
- A `BelongsToTenant` pivot model on its own doesn't scope the relation. Laravel doesn't apply a pivot model's scopes to `belongsToMany()` queries, so the relation must be defined with one of these methods.
- `withoutGlobalScopes()` on the relation removes the tenant constraint, as it does on a model query.

## Related Rows and Validation

The tenant scope filters the model you query, not the rows it points at. A `post_id` on a comment is just a number, so tenant A could send tenant B's post id, and a join from comments to posts would then show B's post in A. Laravel's `exists` and `unique` rules have the same gap: they read the table directly, without the model's scope.

Validate ids and unique values against the current tenant with `Rule::existsInTenant()` and `Rule::uniqueInTenant()`. They take the same arguments as `Rule::exists()` and `Rule::unique()`, and every method those rules have:

```php
use Illuminate\Validation\Rule;

$request->validate([
    'post_id' => ['required', Rule::existsInTenant(Post::class, 'id')],
    'number' => ['required', Rule::uniqueInTenant(Invoice::class)->ignore($invoice)],
]);
```

- Given a model, the rule checks that model's tenant column, and the model must use `BelongsToTenant`. Given a table name, it checks the configured tenant column.
- The tenant is read when validation runs. With no tenant bound in strict mode, it throws, as a query would. Inside `Tenancy::crossTenant()` it checks every tenant.
- Pass the rule as an object in an array. Writing it into a rule string (`'required|'.Rule::existsInTenant(...)`) would drop the tenant check, so it throws instead. `Rule::when()`, `Rule::forEach()` and `Rule::anyOf()` work as usual.

To have the database refuse a cross-tenant reference as well, add the foreign key with `tenantForeign()`. It covers the tenant column and the given column, so a row can only point at a row of its own tenant. The parent table needs a unique index on its tenant column and key:

```php
Schema::create('posts', function (Blueprint $table) {
    $table->id();
    $table->tenant();
    $table->unique(['team_id', 'id']);
});

Schema::create('comments', function (Blueprint $table) {
    $table->id();
    $table->tenant();
    $table->foreignId('post_id');
    $table->tenantForeign('post_id')->cascadeOnDelete();
});
```

`tenantForeign()` guesses the table from the column, as `constrained()` does, and returns the foreign key definition. Pass the table, referenced column and tenant column when they differ: `$table->tenantForeign('owner_code', 'owners', 'code')`. Drop it with `$table->dropTenantForeign('post_id')`.

Joins, subqueries and raw selects aren't scoped beyond the model you query. Constrain a joined table yourself, or reach the related rows through a relation, which runs its own scoped query.

`hasManyThrough()` and `hasOneThrough()` join the table in the middle, and Laravel doesn't apply that model's scopes to it. The relation is scoped only if the final model uses `BelongsToTenant`, so add the trait (and the tenant column) there.

---

## Queues

Jobs dispatched inside a tenant context run in that same context when the worker picks them up. This works for jobs, mailables, notifications, listeners, closures, chains, and batches — the tenant id goes into the queue payload via `Queue::createPayloadUsing`.

```php
SendInvoiceEmail::dispatch($invoice);     // runs as the current tenant
Mail::to($user)->queue(new InvoiceMail($invoice));
$user->notify(new InvoicePaid($invoice));
```

A job dispatched inside `Tenancy::runFor()` is stamped with that tenant, including when the closure returns the pending dispatch, as in `Tenancy::runFor($team, fn () => SendInvoiceEmail::dispatch($invoice))`. Laravel only sends a pending dispatch or broadcast when it's destroyed, so `runFor()` sends any it returns, on its own or in an array or collection, before switching back, and returns `null` in its place. Don't keep one inside another object past `runFor()`: it would be sent whenever that object is freed.

On the `sync` connection, a job that waits for the transaction to commit (`afterCommit()`, `ShouldQueueAfterCommit`, or `'after_commit' => true`) runs once the transaction commits and never if it rolls back. It runs in the tenant that dispatched it, even if `runFor()` switched back before the commit.

A job keeps its tenant until it's completely done, `failed()` included. Jobs that run in your own process (the `sync`, `deferred` and `background` connections) work the same way, isolated from any `Tenancy::crossTenant()` around the dispatch. When one finishes, your code is back in the tenant it was in, even if the job switched or ended it. A job whose tenant has since been deleted never runs `handle()`: it fails with `TenantNoLongerExists`, and a `sync` dispatch throws it to the caller. That holds even when a new tenant has since been created under the deleted tenant's key.

Unique jobs share one lock per job class and `uniqueId()` across all tenants, so one tenant's pending job would block another tenant's. Put the tenant in `uniqueId()`:

```php
final class RebuildSearchIndex implements ShouldQueue, ShouldBeUnique
{
    public function uniqueId(): string
    {
        return Tenancy::id().':'.$this->index;
    }
}
```

The same goes for any key a job builds itself, such as one passed to `WithoutOverlapping` or `RateLimited`.

`Concurrency::run()` and `Concurrency::defer()` run each closure in a fresh process with no tenant. Bind it inside the closure:

```php
[$invoices, $orders] = Concurrency::run([
    fn () => Tenancy::runFor($team, fn () => Invoice::count()),
    fn () => Tenancy::runFor($team, fn () => Order::count()),
]);
```

If a job shouldn't be tenant-aware, mark it:

```php
use UbayedTanvir\LaravelTenancy\Contracts\NotTenantAware;

final class SendPlatformDigest implements ShouldQueue, NotTenantAware {}
```

It runs with no tenant on every queue connection, `sync` included.

---

## Work That Runs Later

Work you leave for later runs as the tenant it was registered under, not the one bound when Laravel gets to it:

```php
use function Illuminate\Support\defer;

Tenancy::runFor($team, function () {
    defer(fn () => Report::generate());                  // runs as $team
    SendInvoiceEmail::dispatch($invoice)->afterResponse(); // runs as $team
    app()->terminating(fn () => Audit::flush());          // runs as $team
});
```

This covers `defer()`, `app()->terminating()` callbacks and after-response dispatches (jobs and batches), in requests, commands and queued jobs. Work registered with no tenant runs with no tenant. Inside a queue worker, a tenant job's after-response dispatches run straight away, in its tenant, because a worker has no response to wait for.

Import `defer()` as above. The Swoole and Open Swoole extensions have a global `defer()` of their own, which fails in a request.

`runFor()` always starts isolated: inside `Tenancy::crossTenant()`, the callback and the work it leaves for later see only that tenant. Call `crossTenant()` inside the callback if it really needs every tenant.

While a request has a tenant, `route()` fills in the tenant parameter for whichever tenant is bound, so links built inside `runFor()` point at that tenant.

Two kinds of later work follow the tenant bound when they run, so register them inside `runFor()`:

- **Transaction callbacks.** `DB::afterCommit()`, `afterRollBack()`, after-commit listeners and model events run when the transaction ends. Open the transaction inside `runFor()`, not around it.
- **Deferred events.** Events held by `Event::defer()` are dispatched when its callback returns. Call `Event::defer()` inside `runFor()`, not around it.

---

## Console Commands

Run any artisan command inside a tenant context:

```bash
php artisan tenancy:run "invoices:send-reminders" --tenant=acme
php artisan tenancy:run "invoices:send-reminders --overdue" --all
```

Quote the command together with its own arguments and options.

The tenant is bound while the command runs, so its queries, `Cache::tenant()` calls and dispatched jobs are scoped to that tenant. Framework commands that act on a whole store aren't: `tenancy:run "cache:clear" --tenant=acme` still clears the entire cache, for every tenant.

After restoring or importing the tenants table, run `tenancy:flush`. It forgets every cached tenant lookup and `Cache::tenant()` value, and leaves the rest of the cache alone. `migrate:fresh` and `migrate:refresh` do the same for you:

```bash
php artisan tenancy:flush
```

For your own commands, there's a trait:

```php
use UbayedTanvir\LaravelTenancy\Concerns\InteractsWithTenants;

#[Signature('reports:rebuild')]
final class RebuildReports extends Command
{
    use InteractsWithTenants;

    protected function handleForTenant(IsTenant $tenant): int
    {
        Report::query()->stale()->each->rebuild();

        return self::SUCCESS;
    }
}
```

```bash
php artisan reports:rebuild --tenant=acme
php artisan reports:rebuild --all --continue-on-error
```

Both `tenancy:run` and commands using the trait follow the same rules:

- `--tenant` takes a tenant's route key and can be repeated. `--all` runs for every tenant. With neither, the command prints an error and exits with code 2.
- The first tenant that fails stops the run, whether it returns a failure code or throws. The command exits with that code, so a scheduler or deploy script sees the failure.
- With `--continue-on-error`, the other tenants still run. Exceptions are reported, and the command exits with the code of the last failure.

The trait adds `--tenant`, `--all`, and `--continue-on-error` options automatically.

---

## Tenant-Scoped Cache

`Cache::tenant()` returns a decorator that prefixes keys with the current tenant. The global cache stays untouched:

```php
Cache::tenant()->remember('kpis', 300, fn () => $this->computeKpis());
Cache::get('feature-flags');   // still global
```

A tenant created under the key of a deleted tenant, such as a reused string key or an id handed out again, starts with an empty `Cache::tenant()`. The package only sees deletions made through the model, so delete tenants with `$team->delete()` rather than a query. Your own tables keyed by tenant (`$table->tenantKey()`) aren't cleared: remove their rows when you delete a tenant.

What tells the two tenants apart is a marker in `tenancy.cache.store`. If your app reuses tenant keys, don't let `cache:clear` delete it: jobs the old tenant left in the queue could then run as the new one. Give the package a store of its own, with its own table or its own Redis database. A second store on the same table or Redis database is cleared along with the first:

```php
// config/cache.php, in 'stores'
'tenancy' => [
    'driver' => 'database',
    'table' => 'tenancy_cache',   // same columns as Laravel's cache table
],
```

```dotenv
TENANCY_CACHE_STORE=tenancy
```

`Cache::tenant()` uses that store too, so clear it with `php artisan tenancy:flush` instead.

---

## Schema Auditor

```bash
php artisan tenancy:audit
```

```
  Tenant .............................................. App\Models\Team (uuid)
  Foreign key ........................................................ team_id
  Strict mode ........................................................ enabled
  Scoped models ............................................................ 3

  ERROR ......................................................................
  Table [audit_logs] has a [team_id] column but no model uses BelongsToTenant. Every query against it returns all tenants' rows.
  → Add `use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;` to its model, or add [audit_logs] to tenancy.audit.ignore_tables if it is a pivot.

  ERROR ......................................................................
  Unique index on [invoices] (number) is not composite with [team_id]; those values are globally unique instead of per-tenant — a leak and a bug.
  → Make it unique on ['team_id', number].

  WARN .......................................................................
  Foreign key on [invoices] (customer_id) references scoped table [customers] without the tenant column, so a row can point at another tenant's row.
  → Use `$table->tenantForeign('customer_id', 'customers', 'id');`, and add `$table->unique(['team_id', 'id']);` to [customers].
```

Checks for missing traits, non-composite unique indexes, column type mismatches, missing foreign keys, missing tenant indexes, foreign keys between scoped tables that leave out the tenant column, and strict mode. It fails on errors. Add `--fail-on=warn` to fail on warnings too, or `--json` for machine-readable output. You can run it in CI:

```bash
php artisan tenancy:audit --fail-on=warn
```

A pivot table without a model of its own, such as the one between users and tenants, is reported as missing the trait. List it in `config/tenancy.php`:

```php
'audit' => [
    'ignore_tables' => ['team_user'],
],
```

---

## Testing

The package ships an `InteractsWithTenancy` trait with an `assertTenantIsolated` helper that checks read isolation, write rejection, ownership immutability, and the missing-context exception:

```php
use UbayedTanvir\LaravelTenancy\Testing\InteractsWithTenancy;

it('isolates invoices between tenants', function () {
    $this->assertTenantIsolated(
        Invoice::class,
        Team::factory()->create(),
        Team::factory()->create(),
    );
});
```

There's also `actingAsTenant($tenant)` for when you need to set up the context manually in your tests.

---

## Current Tenant Tracking

For team switchers and "redirect to last visited tenant" flows:

```php
final class User extends Authenticatable implements TenantMembership
{
    use HasTenants;
    use TracksCurrentTenant;
}
```

```php
// migration
$table->currentTenant();   // nullable, nullOnDelete
```

Add `RecordsCurrentTenant` to your middleware stack to keep the preference up to date on each GET request. Use the `tenant.landing` middleware on your landing route to redirect users to their last tenant (self-heals if that tenant was deleted or the user lost access). When a tenant is deleted, switch affected users to their next available tenant:

```php
Route::middleware(['auth', 'tenant.landing'])
    ->get('/dashboard', fn () => abort(404))
    ->name('dashboard');
```

```php
// When a tenant is deleted, reassign its members:
$team->members->each(fn ($user) => $user->switchToDefault());
```

This preference is only used for landing — never for scoping or authorization. The URL is always authoritative.

### Confirming a switch

When tenants are hard security or legal boundaries, the `tenant.strict-switch` middleware makes users confirm before they work in a tenant other than the one their session started in. Until the switch is confirmed, it redirects to the `tenancy.switch_confirmation_route` route (`tenant.switch.confirm` by default) and keeps the requested URL in the session as `tenancy.intended`. For a form submission or a JSON request, it keeps the URL of the page that sent it instead. The submitted data isn't kept, so the user submits the form again.

Confirm the switch with `Tenancy::confirmSwitch()` in the action the user submits:

```php
Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('/{tenant}/switch', fn () => view('tenants.switch'))
        ->name('tenant.switch.confirm');

    Route::post('/{tenant}/switch', function (Request $request) {
        Tenancy::confirmSwitch();

        return redirect($request->session()->pull('tenancy.intended', '/'));
    });
});

Route::middleware(['auth', 'tenant', 'tenant.record', 'tenant.strict-switch'])->group(function () {
    // ...
});
```

- A session starts confirmed for the user's landing preference as it was when the session first reached a tenant route. A session that starts with no preference asks for its first tenant.
- Visiting a tenant doesn't confirm it, even though `tenant.record` makes it the landing preference. Only `Tenancy::confirmSwitch()` does.
- A session confirms one tenant at a time. Going back to the previous tenant asks again.
- A team switcher is a deliberate choice as well: call `Tenancy::confirmSwitch($team)` there with the chosen tenant, after checking the user is a member.

---

## Custom Foreign Key

If a table uses a non-standard column name:

```php
final class LegacyOrder extends Model
{
    use BelongsToTenant;

    protected string $tenantForeignKey = 'account_id';
}
```

```php
$table->tenant('account_id');
```

---

## API Reference

```php
tenant()                             // ?IsTenant
tenant_id()                          // int|string|null
Tenancy::current()                   // ?IsTenant
Tenancy::currentOrFail()             // IsTenant or throws
Tenancy::initialized()               // bool
Tenancy::is($tenantOrId)             // bool

Tenancy::initialize($tenant)
Tenancy::end()
Tenancy::runFor($tenant, fn () => …) // runs callback (and its later work) as $tenant
Tenancy::each(fn ($t) => …)          // all tenants, chunked

Tenancy::confirmSwitch($tenant = null) // confirm a tenant.strict-switch

Tenancy::crossTenant(fn () => …)     // suspends scope
Model::query()->acrossTenants()
Model::query()->forTenant($tenant)

$user->switchTo($tenant)             // record landing preference
$user->switchToDefault()             // switch to first accessible tenant
$user->forgetCurrentTenant()         // clear landing preference
$user->resolveLandingTenant()        // ?IsTenant — self-heals stale prefs

Rule::existsInTenant(Post::class, 'id')
Rule::uniqueInTenant(Invoice::class)->ignore($invoice)

Cache::tenant()->get($key)
Cache::tenant()->put($key, $value)
Cache::tenant()->remember($key, $ttl, $callback)
```

## Middleware Aliases

| Alias | Class | Purpose |
|---|---|---|
| `tenant.identify` | `IdentifyTenant` | Resolves and binds the tenant from the request. Doesn't check membership |
| `tenant.required` | `RequireTenant` | Returns 404 when no tenant is bound |
| `tenant.member` | `EnsureTenantMember` | Returns 404 if the user isn't a member |
| `tenant.record` | `RecordsCurrentTenant` | Saves the tenant as the user's landing preference |
| `tenant.landing` | `RedirectToCurrentTenant` | Redirects to the user's last-visited tenant |
| `tenant.strict-switch` | `RequireExplicitSwitch` | Requires explicit confirmation to switch tenants |

---

## Common Pitfalls

These aren't enforced by the package, but each one comes up in real applications.

### Keep global data in its own table

Every row in a tenant-scoped table belongs to exactly one tenant. A `BelongsToTenant` model can't create a row without a tenant, and never returns one. Put data that all tenants share, such as default templates or app branding, in its own table, with a model that doesn't use the trait.

Don't add a second model without the trait on the same table. It would read and delete every tenant's rows, from inside any tenant.

### Name nested route parameters carefully

The tenant route parameter (`tenancy.route_parameter`, `tenant` by default) is reserved. `IdentifyTenant` always replaces it with the resolved tenant. If a route needs a second instance of your tenant model, give that parameter its own name.

Laravel also scopes a nested route binding to the parameter before it when the nested parameter uses a custom key (`{team:id}`) or the route calls `scopeBindings()`. It finds the child through a relation guessed from the parameter name, so on the route below Laravel looks the team up through `$user->teams()`. If that relation doesn't exist, or means something else, the route returns 404.

Turn the scoping off for that route and authorize explicitly instead, because the scoping was acting as your ownership check:

```php
Route::get('/members/{user}/teams/{team:id}', ShowMemberTeam::class)
    ->withoutScopedBindings()
    ->can('view', 'team');
```

If the custom key is the model's route key anyway, `{team}` without `:id` avoids the scoping altogether.

### Use `scoped()`, not `singleton()`, for anything tenant-aware

Octane and queue workers keep the application in memory between requests and jobs. A `singleton()` that holds the current tenant, or anything derived from it, keeps the first tenant and serves it to the next one. Laravel resets `scoped()` bindings between requests and jobs, which is why the package registers its own services that way.

```php
$this->app->scoped(TenantBilling::class);    // fresh for every request and job
$this->app->singleton(TenantBilling::class); // leaks one tenant into the next
```

The same applies to static properties and to values captured in the constructor of a long-lived service: read `Tenancy::current()` when you need it, not when the object is built. Larastan's `checkOctaneCompatibility` option flags many of these cases.

The package itself is tested under sustained load on every server Octane supports: FrankenPHP, Swoole, Open Swoole and RoadRunner. Closures passed to `Octane::concurrently()` run with no tenant on Swoole and Open Swoole, because they run in a separate task worker. Bind it inside the closure with `Tenancy::runFor()`. Routes added with `Octane::route()` skip middleware, so they have no tenant either.

### Keep tenant 404s uniform

When a request has no tenant, or the user isn't a member, the package returns a plain 404. That's deliberate: an unknown tenant and one you can't access must look identical, or the response tells an outsider which tenants exist. Keep it that way in your exception handling:

- Don't turn tenant 404s into a redirect with a flash message, or give them their own page. Any difference from your normal 404 gives away which tenants exist.
- Keep your error pages tenant-agnostic. Don't read the current tenant, query tenant-scoped models, or call `route()` for a tenant route without passing the tenant explicitly. `tenant.member` ends the tenant before it throws, so a non-member's 404 renders with no tenant, as an unknown tenant's does.

### Rate-limit tenant routes if tenant keys are private

The 404 body is identical either way, but a tenant that exists takes slightly more database work to refuse than one that doesn't, because the membership check only runs once a tenant is found. If your tenant route keys aren't public, someone could time responses to learn which keys exist. If tenant keys aren't meant to be public, throttle the routes that resolve a tenant:

```php
Route::middleware(['web', 'auth', 'throttle:60,1', 'tenant'])
    ->prefix('{tenant}')
    ->group(base_path('routes/tenant.php'));
```

Another option is unguessable route keys, such as UUIDs or ULIDs (`tenancy.tenant.route_key`). If your tenant slugs are already public, for example in URLs that users share, there is nothing to hide.

### Don't share cached responses across tenant headers

With `HeaderTenantResolver`, one URL serves a different tenant for each value of the tenant header (`tenancy.header`, `X-Tenant` by default). A shared cache, such as a CDN, reverse proxy or `Cache-Control: public` response, keys on the URL. Unless it also keys on the header, it can serve one tenant's response to another.

- The package sends `Vary: X-Tenant` (or your configured header) on every response when a header can choose the tenant, merged into any `Vary` your app sets. A cache that honours `Vary` keeps one copy per tenant.
- Still prefer `Cache-Control: private` or `no-store` for header-resolved responses, since not every cache honours `Vary`.
- Make your proxy drop request headers with underscores in their names. PHP reads `X-Tenant` and `X_Tenant` as the same header, but a cache may treat them as different names, and then `Vary: X-Tenant` doesn't cover `X_Tenant`. nginx drops such headers by default, so leave `underscores_in_headers` off. Apache 2.4 also keeps them out of PHP's environment by default.

### Impersonating users

Impersonate by logging in as the user, the way impersonation packages swap the authenticated user on the guard. Then the tenant still comes from the URL and membership is still checked against the impersonated user, so staff see exactly what that user sees and nothing more. Don't use `Tenancy::crossTenant()` or `Tenancy::initialize()` to impersonate, and don't add a staff bypass to `tenant.member`.

A few things to handle in your app:

- **Don't change the user's landing preference.** `tenant.record` saves the current tenant as the user's preference on every page view, so browsing as the user moves their landing tenant. Skip recording while impersonating:

  ```php
  final class RecordsCurrentTenantUnlessImpersonating
  {
      public function __construct(private RecordsCurrentTenant $recorder) {}

      public function handle(Request $request, Closure $next): Response
      {
          if ($request->session()->has('impersonated_by')) {   // your impersonation check
              return $next($request);
          }

          return $this->recorder->handle($request, $next);
      }
  }
  ```

  The same goes for calls to `switchTo()` in your own code, such as a team switcher.

- **Start and stop impersonation outside tenant routes.** After starting, redirect to your `tenant.landing` route so the user's own landing tenant is picked. After stopping, redirect to a staff page. Returning to the tenant URL you were on gives the staff member a 404 unless they're a member.

- **A confirmed tenant stays confirmed.** With `tenant.strict-switch`, the confirmation belongs to the session, so it carries over if your impersonation keeps the session. Membership is still checked for the impersonated user.

- **Record who really acted.** While impersonating, `$request->user()` is the impersonated user, and queued jobs carry the tenant but not the impersonator. If an audit trail or a job needs to know who acted, pass the impersonator's id along explicitly.

---

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for recent changes, and [UPGRADE](UPGRADE.md) for what to change in your app between versions.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

If you discover a security vulnerability, please email **ubayedtanvir@yahoo.com** instead of using the issue tracker.

Please see [SECURITY](SECURITY.md) for our full security policy.

## Credits

- [Ubayed Tanvir](https://github.com/ubayedtanvir)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.
