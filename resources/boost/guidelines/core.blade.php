## Laravel Tenancy

Single-database, shared-schema multi-tenancy for Laravel. Row-level tenant isolation via global scopes, automatic write stamping, immutable tenant columns, and fail-closed defaults.

**Namespace:** `UbayedTanvir\LaravelTenancy`

### Core Concepts

- **`IsTenant`** — marker interface. Any Eloquent model can be a tenant. No methods to implement.
- **`BelongsToTenant`** — trait on scoped models. Adds a global scope, auto-stamps the tenant column on create, guards it from mass assignment, rejects cross-tenant writes, and makes the column immutable after creation.
- **`TenancyManager`** — scoped singleton holding the current tenant. Use the `Tenancy` facade or `tenant()` / `tenant_id()` helpers.

### Conventions

- The tenant foreign key follows Laravel's `getForeignKey()` convention. If the tenant model is `Team`, the column is `team_id`.
- Column type is inferred from the tenant model (`HasUuids` → uuid, `HasUlids` → ulid, otherwise bigInteger).
- Config lives in `config/tenancy.php`. Only the model class is required — everything else is derived.
- Strict mode is on by default. A scoped query without a tenant context throws `TenantContextMissing`.
- Cross-tenant access is always explicit via `Tenancy::crossTenant()`, `acrossTenants()`, or `forTenant($tenant)`, and each dispatches `CrossTenantAccessGranted` for auditing.
- The tenant predicate is applied after the model's other global scopes as `(conditions) AND tenant = ?`, so `orWhere` and raw SQL cannot widen it. Every write is checked before it runs, including `forceDelete`, `updateOrInsert`, `updateFrom` and writes after `withoutGlobalScopes()` or on `toBase()`/`getQuery()`. Instance saves, reloads and deletes target the row's own tenant. Builder inserts and upserts are stamped with the current tenant, an upsert only updates the current tenant's rows, and `insertUsing()` is refused unless tenancy is lifted.

### Key Classes

| Purpose | Class / Trait |
|---|---|
| Tenant model interface | `Contracts\IsTenant` |
| Scope trait for models | `Concerns\BelongsToTenant` |
| Tenant-scoped pivot relations | `Concerns\HasTenantRelations` (`belongsToManyInTenant()`, `morphToManyInTenant()`, `morphedByManyInTenant()`) |
| Multi-tenant membership | `Contracts\TenantMembership`, `Concerns\HasTenants` |
| Current tenant tracking | `Concerns\TracksCurrentTenant` |
| Facade | `Facades\Tenancy` |
| Tenant-scoped cache | `Cache\TenantCache` (via `Cache::tenant()`) |
| Console trait | `Concerns\InteractsWithTenants` |
| Testing trait | `Testing\InteractsWithTenancy` |

### Migration Macros

@verbatim
<code-snippet name="Tenant column macro" lang="php">
$table->tenant();              // foreign key + index + cascade
$table->tenant('account_id');  // custom column name
$table->tenantKey();           // column only, no FK
$table->currentTenant();       // nullable, nullOnDelete (for landing preference)
$table->tenantForeign('post_id'); // (team_id, post_id) -> posts (team_id, id)
</code-snippet>
@endverbatim

### Middleware Aliases

| Alias | Middleware |
|---|---|
| `tenant.identify` | `IdentifyTenant` (doesn't check membership) |
| `tenant.required` | `RequireTenant` |
| `tenant.member` | `EnsureTenantMember` |
| `tenant.record` | `RecordsCurrentTenant` |
| `tenant.landing` | `RedirectToCurrentTenant` |
| `tenant.strict-switch` | `RequireExplicitSwitch` |

`tenant` is not an alias. Define it as a middleware group of `tenant.identify`, `tenant.required` and `tenant.member`; without the group, a route that uses `tenant` throws.

### Common Patterns

- **Resolve from URL path (default):** `PathTenantResolver` reads from a route parameter.
- **Resolve from header:** `HeaderTenantResolver` reads `X-Tenant`.
- **Chain resolvers:** pass an array in config; first non-null wins.
- **Custom resolution:** `Tenancy::resolveUsing(fn (Request $r) => ...)` in a service provider's `boot()`. Return `null` before querying when the credential is missing: `where('api_key', null)` matches every keyless tenant.
- **Tenant-aware queues:** automatic — jobs dispatched in a tenant context restore it on the worker and on `sync`, `deferred` and `background`, through `failed()`. Opt out with `NotTenantAware`.
- **Tenant-scope job keys.** Put `Tenancy::id()` in `uniqueId()` and in `WithoutOverlapping`/`RateLimited` keys; wrap `Concurrency::run()` closures in `Tenancy::runFor()`.
- **Later work keeps its tenant:** `defer()`, `app()->terminating()` and after-response dispatches run as the tenant they were registered under, including inside `Tenancy::runFor()`. Transaction callbacks and `Event::defer()` don't: open the transaction or call `Event::defer()` inside `runFor()`, not around it.
- **Tenant-scoped cache:** `Cache::tenant()->remember('key', $ttl, fn () => ...)`. A tenant re-created under a deleted tenant's key starts empty; delete tenants through the model, not a query.
- **Reset tenant caches:** `migrate:fresh`/`migrate:refresh` do it automatically; after a restore or import, run `php artisan tenancy:flush`. Don't reach for `cache:clear`.
- **Pivot table with a tenant column:** use `HasTenantRelations` on the declaring model and `$this->belongsToManyInTenant(Role::class)->using(RoleUser::class)` (or `morphToManyInTenant()` / `morphedByManyInTenant()`). Same arguments as Laravel's. The pivot model uses `BelongsToTenant`.
- **Validate ids and unique values per tenant:** `Rule::existsInTenant(Post::class, 'id')` and `Rule::uniqueInTenant(Invoice::class)`, passed as objects in an array. Laravel's `exists`/`unique` see every tenant.
- **Strict switch:** `tenant.strict-switch` redirects until `Tenancy::confirmSwitch()` runs in the app's confirmation action (or `Tenancy::confirmSwitch($team)` in a team switcher). Visiting a tenant doesn't confirm it.
- **Run artisan in tenant context:** `php artisan tenancy:run "invoices:send-reminders" --tenant=acme`. Commands that act on a whole store, like `cache:clear`, still affect every tenant.

### Common Pitfalls

- **A `BelongsToTenant` pivot model alone does not scope a relation.** Laravel ignores pivot model scopes in `belongsToMany()` queries; define the relation with `belongsToManyInTenant()` / `morphToManyInTenant()` / `morphedByManyInTenant()`.
- **Custom Eloquent builders need nothing special.** Only overriding `newBaseQueryBuilder()` on a tenant-scoped model is refused (`UnsupportedTenantQuery`).
- **Reads on `getQuery()` and after `withoutGlobalScopes()` are unscoped**, as in Laravel. Writes on them are still checked. Conditions added after `toBase()` and base queries held across tenants are re-scoped automatically.
- **Joins and raw selects aren't scoped** beyond the queried model. A plain foreign key lets a row point at another tenant's row; use `tenantForeign()` and constrain joined tables yourself. `hasManyThrough()` doesn't scope the middle table, so the final model needs `BelongsToTenant`.
- **Global data gets its own table.** Every row in a `BelongsToTenant` table has exactly one tenant; rows without one can't be created or read. Put shared data in a separate table and model without the trait. Never add a second, unscoped model on a tenant table.
- **`truncate()` is refused** on a tenant-scoped model unless the query uses `acrossTenants()` or runs inside `Tenancy::crossTenant()`.

- **Tenant middleware runs before route-model binding.** The package puts `IdentifyTenant`, `RequireTenant` and `EnsureTenantMember` ahead of `SubstituteBindings` in the middleware priority; keep them there if you redefine the priority.
- **Tenant 404s stay uniform.** Missing context and non-membership both return a plain 404 so tenants can't be enumerated. Never redirect them or give them their own page, and keep error pages tenant-agnostic.
- **Throttle tenant routes when tenant keys are private.** An existing tenant takes slightly longer to refuse than an unknown one (the membership check runs), so response timing can reveal which keys exist. Add `throttle` to tenant route groups, or use UUID/ULID route keys.
- **Header-resolved responses are per tenant.** With `HeaderTenantResolver` the package adds the tenant header to `Vary`; still prefer `Cache-Control: private`/`no-store`. Keep the proxy dropping underscore header names (nginx `underscores_in_headers off`): PHP treats `X_Tenant` as `X-Tenant`, but `Vary: X-Tenant` does not cover it.
- **The tenant route parameter is reserved.** `IdentifyTenant` replaces the `tenancy.route_parameter` parameter with the resolved tenant. Give any other parameter of the tenant model its own name.
- **Nested custom-key bindings are scoped.** On a nested `{model:field}` parameter, Laravel resolves the child through a relation on the previous parameter (`{user}` then `{team:id}` uses `$user->teams()`). If that relation is missing or unrelated the route 404s: add `->withoutScopedBindings()` and authorize explicitly.
- **Tenant-aware services use `scoped()`, never `singleton()`.** Octane and queue workers reuse the container; a singleton, static property or constructor-captured tenant leaks into the next request or job. Read `Tenancy::current()` at the point of use.
- **Impersonate through the auth guard.** Swap the authenticated user; never use `crossTenant()`/`initialize()` or a staff bypass on `tenant.member`. Skip `tenant.record` and `switchTo()` while impersonating so the user's landing preference is untouched, and pass the impersonator's id explicitly to audits and jobs.
