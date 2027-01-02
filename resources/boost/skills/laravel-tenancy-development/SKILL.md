---
name: laravel-tenancy-development
description: "Develops single-database multi-tenant Laravel applications with ubayedtanvir/laravel-tenancy. Activates when adding the IsTenant interface or BelongsToTenant trait to models; writing migrations with $table->tenant() or $table->currentTenant() macros; configuring tenant middleware (IdentifyTenant, RequireTenant, EnsureTenantMember); setting up tenant resolvers (path, header, chain, or custom); writing cross-tenant queries with crossTenant(), acrossTenants(), or forTenant(); scoping pivot tables with HasTenantRelations, belongsToManyInTenant(), morphToManyInTenant() or morphedByManyInTenant(); writing raw SQL or using custom Eloquent builders on tenant-scoped models; working with tenant-scoped cache via Cache::tenant(); dispatching tenant-aware queue jobs; running artisan commands in tenant context with tenancy:run or InteractsWithTenants; configuring tenant resolution, strict mode, or landing routes; handling tenant 404 responses; rate limiting tenant routes; caching responses resolved by the tenant header; defining nested route bindings on tenant routes; registering tenant-aware services for Octane or queue workers; implementing user impersonation; or when the user mentions tenancy, multi-tenancy, tenant isolation, tenant scoping, or row-level tenancy in a Laravel project."
license: MIT
metadata:
  author: ubayedtanvir
---

# Laravel Tenancy Development

## When to use this skill

Use when working with `ubayedtanvir/laravel-tenancy` — adding tenancy to models, writing migrations with tenant columns, configuring tenant middleware, setting up resolvers, writing cross-tenant queries, or working with tenant-aware queues, cache, or console commands.

## Tenant Model Setup

Any Eloquent model can be a tenant. Implement the marker interface — no methods required:

```php
use UbayedTanvir\LaravelTenancy\Contracts\IsTenant;

final class Team extends Model implements IsTenant
{
    use HasUuids; // or HasUlids, or plain auto-increment
}
```

Set it in `config/tenancy.php`:

```php
'tenant' => [
    'model' => App\Models\Team::class,
],
```

## Scoping Models

Add `BelongsToTenant` to any model that belongs to a tenant:

```php
use UbayedTanvir\LaravelTenancy\Concerns\BelongsToTenant;

final class Invoice extends Model
{
    use BelongsToTenant;
}
```

This automatically:
- Adds a global scope filtering queries by the current tenant
- Stamps the tenant column on create
- Rejects writes to the wrong tenant (`CrossTenantWriteDenied`)
- Makes the tenant column immutable after creation (`TenantOwnershipImmutable`)
- Guards the tenant column from mass assignment

For legacy tables with non-standard column names:

```php
final class LegacyOrder extends Model
{
    use BelongsToTenant;

    protected string $tenantForeignKey = 'account_id';
}
```

## Migrations

Use the `$table->tenant()` macro. It reads the tenant model and picks the right column type:

```php
Schema::create('invoices', function (Blueprint $table) {
    $table->id();
    $table->tenant();   // foreign key + index + cascadeOnDelete
    $table->string('number');
    $table->timestamps();

    // Unique indexes must include the tenant column:
    $table->unique(['team_id', 'number']);
});
```

It already indexes the column, so don't add `$table->index('team_id')`: the duplicate index makes the migration fail.

Custom column name: `$table->tenant('account_id')`.

Column only (no FK/index): `$table->tenantKey()`.

For the landing-preference column on users: `$table->currentTenant()` (nullable, nullOnDelete).

A foreign key between scoped tables should include the tenant column, so a row can't point at another tenant's row. The parent needs a unique index on its tenant column and key:

```php
// posts
$table->unique(['team_id', 'id']);

// comments
$table->foreignId('post_id');
$table->tenantForeign('post_id')->cascadeOnDelete(); // (team_id, post_id) -> posts (team_id, id)
```

Drop it with `$table->dropTenantForeign('post_id')`.

## Validation

Laravel's `exists` and `unique` rules read the table without the model's scope. Use the tenant versions, with the same arguments and methods:

```php
'post_id' => ['required', Rule::existsInTenant(Post::class, 'id')],
'number' => ['required', Rule::uniqueInTenant(Invoice::class)->ignore($invoice)],
```

- A model must use `BelongsToTenant`; a table name uses the configured tenant column.
- Pass the rule object in an array. Concatenating it into a rule string throws, because the string would drop the tenant check.
- With no tenant bound in strict mode it throws; inside `Tenancy::crossTenant()` it checks every tenant.

## Middleware

Register a middleware group in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->group('tenant', [
        \UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant::class,
        \UbayedTanvir\LaravelTenancy\Http\Middleware\RequireTenant::class,
        \UbayedTanvir\LaravelTenancy\Http\Middleware\EnsureTenantMember::class,
    ]);
})
```

Apply to routes:

```php
Route::middleware(['web', 'auth', 'tenant'])
    ->prefix('{tenant}')
    ->as('tenant.')
    ->group(base_path('routes/tenant.php'));
```

Available aliases: `tenant.identify`, `tenant.required`, `tenant.member`, `tenant.record`, `tenant.landing`, `tenant.strict-switch`.

- `tenant.identify` alone doesn't check membership. Add `tenant.required` and `tenant.member` unless the page is public.
- `tenant` is the group defined above, not an alias. Without the group, a route that uses it throws "The [tenant] middleware alias was renamed to [tenant.identify]". Fix it by defining the group, or by listing the three aliases.

## Tenant Resolution

Three built-in resolvers:

```php
// config/tenancy.php
'resolver' => PathTenantResolver::class,       // /acme/dashboard (default)
'resolver' => HeaderTenantResolver::class,     // X-Tenant: acme
'resolver' => [                                // chain — first match wins
    HeaderTenantResolver::class,
    PathTenantResolver::class,
],
```

Custom resolution in a service provider's `boot()` (kept for the life of the process, across queue jobs and Octane requests). Return `null` for a missing token before querying, and store API keys hashed:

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

## Cross-Tenant Queries

Always explicit. Every call dispatches `CrossTenantAccessGranted` (`forTenant()` only for a tenant other than the current one). The event carries `$tenant` (current), `$model` (`null` for `crossTenant()`) and `$target` (the `forTenant()` argument):

```php
Tenancy::crossTenant(fn () => Invoice::count());

Invoice::query()->forTenant($otherTeam)->get();

Invoice::query()->acrossTenants()->count();

Invoice::query()->acrossTenants()->where('status', 'overdue')->get();
```

### How the constraint is applied

The tenant predicate is added after the model's other global scopes as `(conditions) AND tenant = ?`. `orWhere` and `whereRaw("a OR b")`, in the query or in those scopes, cannot widen it.

- Every write is checked before it runs, including `forceDelete()`, `updateOrInsert()`, `updateFrom()`, and writes after `withoutGlobalScopes()` or on `toBase()`/`getQuery()`. Use `acrossTenants()` or `crossTenant()` to write across tenants.
- `truncate()` is refused unless the query uses `acrossTenants()` or runs inside `crossTenant()`.
- Builder `insert()`, `insertGetId()`, `insertOrIgnore()`, `upsert()` and quiet saves are stamped with the current tenant. Don't pass another tenant's key (`CrossTenantWriteDenied`) or set one in an update (`TenantOwnershipImmutable`). Give every row of one insert the same columns. An `upsert()` leaves other tenants' rows unchanged. `insertUsing()` needs `acrossTenants()` or `crossTenant()`.
- Saving, reloading or deleting a model instance targets the row's own tenant.
- Reads are re-checked before they run: conditions added after `toBase()`, scopes added to one query with `withGlobalScope()`, and base queries held across tenants are re-scoped. Reads on `getQuery()` and after `withoutGlobalScopes()` stay unscoped, as in Laravel; writes on them are still checked.
- Custom Eloquent builders work unchanged. Do not override `newBaseQueryBuilder()` on a tenant-scoped model; it throws `UnsupportedTenantQuery`.

## Pivot Tables

For a pivot table with a tenant column, use `HasTenantRelations` on the model that declares the relation, and a pivot model with `BelongsToTenant`:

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

- Reads, eager loads, `whereHas`, `withCount`, `attach`, `sync`, `toggle`, `detach` and `updateExistingPivot` only touch the current tenant's pivot rows. The tenant is resolved when the query runs.
- `belongsToManyInTenant()`, `morphToManyInTenant()` and `morphedByManyInTenant()` take the same arguments as Laravel's methods.
- Without `using()`, the package's `TenantPivot` (or `TenantMorphPivot`) is used.
- A `BelongsToTenant` pivot model alone does not scope a plain `belongsToMany()`; use the tenant methods.
- `withoutGlobalScopes()` on the relation removes the tenant constraint.

## Facade API

```php
tenant()                             // ?IsTenant — global helper
tenant_id()                          // int|string|null — global helper
Tenancy::current()                   // ?IsTenant
Tenancy::currentOrFail()             // IsTenant or throws
Tenancy::initialized()               // bool
Tenancy::is($tenantOrId)             // bool
Tenancy::initialize($tenant)         // void
Tenancy::end()                       // void
Tenancy::runFor($tenant, fn () => …) // runs callback (and its later work) as $tenant
Tenancy::each(fn ($t) => …)          // all tenants, chunked
Tenancy::crossTenant(fn () => …)     // suspends scope

$user->switchTo($tenant)             // record landing preference
$user->switchToDefault()             // switch to first accessible tenant
$user->forgetCurrentTenant()         // clear landing preference
$user->resolveLandingTenant()        // ?IsTenant — self-heals stale prefs
```

## Queues

Jobs dispatched in a tenant context automatically restore that context on the worker. Covers jobs, closures, mailables, notifications, chains, and batches. After-commit jobs on the `sync` connection run after commit, in the tenant that dispatched them. `Tenancy::runFor($tenant, fn () => Job::dispatch())` dispatches the job in that tenant and returns `null`; the same for a returned broadcast, or an array or collection of them. Never keep a pending dispatch inside another object past `runFor()`.

A job keeps its tenant until it's done, `failed()` included. `sync`, `deferred` and `background` jobs run isolated from any surrounding `crossTenant()`, and the caller gets its own tenant back afterwards. A job whose tenant was deleted never runs `handle()`; it fails with `TenantNoLongerExists`, which a `sync` dispatch throws. This holds even after a new tenant is created under the same key.

Unique job locks, `WithoutOverlapping` and `RateLimited` keys are shared across tenants. Include the tenant:

```php
public function uniqueId(): string
{
    return Tenancy::id().':'.$this->index;
}
```

`Concurrency::run()`/`defer()` closures start in a fresh process with no tenant. Wrap the body: `fn () => Tenancy::runFor($team, fn () => Invoice::count())`.

To opt a job out:

```php
use UbayedTanvir\LaravelTenancy\Contracts\NotTenantAware;

final class SendPlatformDigest implements ShouldQueue, NotTenantAware {}
```

It runs with no tenant on every queue connection, `sync` included.

### Work that runs later

`defer()`, `app()->terminating()` callbacks and after-response dispatches (jobs and batches) run as the tenant they were registered under, in requests, commands and jobs, including inside `Tenancy::runFor()`. Don't re-fetch or re-bind the tenant inside them. Import `use function Illuminate\Support\defer;`, because the Swoole and Open Swoole extensions define a global `defer()` of their own.

- `runFor()` starts isolated, even inside `Tenancy::crossTenant()`. Call `crossTenant()` inside the callback when it truly needs every tenant.
- In a tenant request, `route()` fills the tenant parameter for whichever tenant is bound, including inside `runFor()`.
- Transaction callbacks (`DB::afterCommit()`, `afterRollBack()`, after-commit listeners and model events) and `Event::defer()` follow the tenant bound when they run. Open the transaction, or call `Event::defer()`, inside `runFor()`:

```php
Tenancy::runFor($team, fn () => DB::transaction(function () use ($invoice) {
    $invoice->markPaid();                       // after-commit events run as $team
}));
```

## Cache

`Cache::tenant()` returns a scoped decorator. Keys are prefixed with the tenant id:

```php
Cache::tenant()->remember('kpis', 300, fn () => $this->computeKpis());
Cache::get('feature-flags');   // still global
```

A tenant created under a deleted tenant's key starts with an empty `Cache::tenant()`. The package sees only deletions made through the model, so delete tenants with `$team->delete()`, not a query, and remove the tenant's rows from `$table->tenantKey()` tables yourself. If the app reuses tenant keys, set `tenancy.cache.store` to a store with its own table or Redis database, so `cache:clear` can't delete the marker that tells the two tenants apart.

Tenant lookups by route key are cached and checked against the database on every hit, so they never serve a deleted or renamed tenant. `migrate:fresh` and `migrate:refresh` reset tenant lookups and `Cache::tenant()`; after restoring or importing the tenants table, run `php artisan tenancy:flush`. Don't add `cache:clear` calls to work around stale tenant lookups.

## Console Commands

Run any artisan command in tenant context:

```bash
php artisan tenancy:run "invoices:send-reminders" --tenant=acme
php artisan tenancy:run "invoices:send-reminders --overdue" --all
```

Quote the command together with its own arguments and options.

The tenant is bound while the command runs, so its queries, `Cache::tenant()` calls and dispatched jobs are scoped to that tenant. Framework commands that act on a whole store aren't: `tenancy:run "cache:clear" --tenant=acme` still clears the entire cache, for every tenant.

For custom commands, use `InteractsWithTenants`:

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

The trait adds `--tenant`, `--all`, and `--continue-on-error` options automatically. As with `tenancy:run`, the first tenant that fails or throws stops the run and sets the exit code. For a scheduled `--all` command that must reach every tenant, add `--continue-on-error`: it reports exceptions, carries on, and still exits with a failure code. With neither `--tenant` nor `--all`, the command exits with code 2.

## Team Switcher / Landing

For tracking which tenant a user last visited:

```php
final class User extends Authenticatable implements TenantMembership
{
    use HasTenants;
    use TracksCurrentTenant;
}
```

Migration: `$table->currentTenant()`.

Middleware: add `tenant.record` to record visits, `tenant.landing` to redirect to last tenant.

Key methods on `TracksCurrentTenant`:

```php
$user->switchTo($tenant);         // record landing preference
$user->switchToDefault();         // switch to first accessible tenant (or forget if none)
$user->forgetCurrentTenant();     // clear landing preference
$user->resolveLandingTenant();    // ?IsTenant — self-heals stale preferences
```

When a tenant is deleted, reassign affected users:

```php
$team->members->each(fn ($user) => $user->switchToDefault());
```

### Strict switch

`tenant.strict-switch` redirects to `tenancy.switch_confirmation_route` until the session confirms the request tenant, and stores the requested URL in `tenancy.intended` (for a form or JSON request, the page that sent it; the submitted data isn't kept). Confirm in the action the user submits (behind `tenant.member`):

```php
Route::post('/{tenant}/switch', function (Request $request) {
    Tenancy::confirmSwitch();

    return redirect($request->session()->pull('tenancy.intended', '/'));
});
```

- The session starts confirmed for the landing preference it first saw (none: it asks). Visiting a tenant (`tenant.record`) doesn't confirm it.
- One tenant at a time; going back asks again. A team switcher calls `Tenancy::confirmSwitch($team)` after checking membership.

## Common Pitfalls

### Global data

Every row in a tenant-scoped table belongs to exactly one tenant. A `BelongsToTenant` model can't create a row without a tenant, and never returns one. Put data all tenants share in its own table, with a model that doesn't use the trait. Never add a second, unscoped model on a tenant table: it reads and deletes every tenant's rows.

### Joins and through relations

Joins, subqueries and raw selects aren't scoped beyond the queried model, so constrain joined tables yourself. `hasManyThrough()` and `hasOneThrough()` don't scope the middle table: the final model needs `BelongsToTenant`.

### Tenant 404s

Missing tenant context and non-membership both return a plain 404, so an unknown tenant and a forbidden one look identical. Keep it that way:

- Never convert tenant 404s into a redirect with a flash or toast message, and never give them a different page from the app's normal 404. Any difference reveals which tenants exist.
- Error pages must not read the current tenant, query tenant-scoped models, or call `route()` for tenant routes without an explicit tenant argument.
- The body is identical, but an existing tenant takes slightly more database work to refuse (the membership check runs). When tenant route keys are not public, throttle tenant route groups so timing can't be used to find which keys exist:

```php
Route::middleware(['web', 'auth', 'throttle:60,1', 'tenant'])
    ->prefix('{tenant}')
    ->group(base_path('routes/tenant.php'));
```

UUID or ULID route keys (`tenancy.tenant.route_key`) also work. Public slugs need neither.

### Header resolution and caching

With `HeaderTenantResolver`, one URL returns a different tenant per tenant-header value (`tenancy.header`, `X-Tenant` by default).

- The package adds the tenant header to `Vary` whenever a header can choose the tenant (not for `resolveUsing()` closures). Still prefer `Cache-Control: private` or `no-store` on header-resolved responses.
- Keep the reverse proxy dropping header names with underscores (the nginx default; never enable `underscores_in_headers`). PHP reads `X_Tenant` as `X-Tenant`, but a cache may treat them as different names, and then `Vary: X-Tenant` doesn't cover the underscore spelling.

### Route parameters and scoped bindings

- The tenant route parameter (`tenancy.route_parameter`) is reserved; `IdentifyTenant` replaces it with the resolved tenant. Name any other parameter of the tenant model differently.
- Laravel scopes a nested binding when it uses a custom key (`{team:id}`) or the route calls `scopeBindings()`, resolving it through a relation guessed from the parameter name (`$user->teams()` for `{user}/teams/{team:id}`). If that relation doesn't exist or means something else, the route 404s. Opt out on that route and authorize explicitly:

```php
Route::get('/members/{user}/teams/{team:id}', ShowMemberTeam::class)
    ->withoutScopedBindings()
    ->can('view', 'team');
```

### Long-running processes

Octane and queue workers reuse the container between requests and jobs. Bind anything that holds or derives from the current tenant with `scoped()`, never `singleton()`:

```php
$this->app->scoped(TenantBilling::class);
```

Do not store the current tenant in static properties or capture it in a long-lived constructor. Call `Tenancy::current()` where the value is used.

### Impersonation

Impersonate by swapping the authenticated user on the guard (as impersonation packages do). The tenant then still comes from the URL and `tenant.member` checks the impersonated user's membership, so staff see exactly what that user sees.

- Never impersonate with `Tenancy::crossTenant()` or `Tenancy::initialize()`, and never add a staff bypass to `tenant.member`.
- Skip `tenant.record` while impersonating, or browsing as the user overwrites their landing preference. Wrap the middleware:

```php
final class RecordsCurrentTenantUnlessImpersonating
{
    public function __construct(private RecordsCurrentTenant $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->has('impersonated_by')) {   // the app's impersonation check
            return $next($request);
        }

        return $this->recorder->handle($request, $next);
    }
}
```

- A `tenant.strict-switch` confirmation belongs to the session, so it carries over if impersonating keeps the session.
- Avoid `switchTo()` calls (for example a team switcher) during impersonation for the same reason.
- Start and stop impersonation on non-tenant routes. After starting, redirect to the `tenant.landing` route; after stopping, redirect to a staff page, not the tenant URL.
- `$request->user()` is the impersonated user and queued jobs carry only the tenant. Pass the impersonator's id explicitly to anything that audits who acted.

## Configuration

All config is in `config/tenancy.php`. Only `tenant.model` is required. Everything else derives from Laravel conventions:

- `tenant.foreign_key` — null means use the model's `getForeignKey()`
- `tenant.key_type` — null means infer from `HasUuids`/`HasUlids`/model metadata
- `strict` — `true` by default (queries without tenant throw)
- `resolver` — `PathTenantResolver::class` by default
- `cache.prefix` — `'tenant'` by default
- `cache.ttl` — seconds a route-key lookup stays cached, `3600` by default
- `queue.tenant_aware` — `true` by default
