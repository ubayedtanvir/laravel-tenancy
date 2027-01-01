# Upgrade Guide

What to change in your app for each version with breaking changes. Coming from an older version, start at the lowest one that applies and work up.

Composer doesn't cross a version with breaking changes on its own. Before 1.0, that was every new minor version. Ask for the new version:

```bash
composer require ubayedtanvir/laravel-tenancy:^1.0
```

If you use Laravel Boost, run `php artisan boost:update` afterwards, so its guidelines match the version you have.

## Upgrading to 1.0 from 0.11

Nothing to change in your app. Update the constraint as shown above.

## Upgrading to 0.11 from 0.10

### The `tenant` middleware alias is now `tenant.identify`

The alias only identified the tenant. It never checked that the user is a member, although `['auth', 'tenant']` reads as if it did. The old name now throws a `TenancyException` on every request that reaches it.

**Find it.** Look for a `tenant` middleware group in `bootstrap/app.php`, and for the name in your routes, controllers and providers:

```bash
grep -rnE "['\"]tenant['\"]" bootstrap routes app
```

**If you define a `tenant` middleware group,** as the README shows, routes that use it work as before. A group has priority over an alias of the same name. Only the alias inside a group with another name, or in `withoutMiddleware('tenant')`, needs the new name.

**If you don't,** those routes had no membership check unless they also list `tenant.member`. Without it, any signed-in user could open any tenant by changing the URL. Define the group, and leave the routes as they are:

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->group('tenant', [
        'tenant.identify',
        'tenant.required',
        'tenant.member',
    ]);
})
```

Or replace the name on each route:

| Before | After |
|---|---|
| `['auth', 'tenant']` | `['auth', 'tenant.identify', 'tenant.required', 'tenant.member']` |
| `['auth', 'tenant', 'tenant.required', 'tenant.member']` | `['auth', 'tenant.identify', 'tenant.required', 'tenant.member']` |
| `['tenant']`, on a page anyone may see | `['tenant.identify', 'tenant.required']` |

## Upgrading to 0.10 from 0.9

### `$table->tenant()` adds an index

**Find it.** Look for a separate index on the tenant column, with your own column name:

```bash
grep -rnE "(index|dropIndex)\(\[?['\"]team_id['\"]\]?\)" database/migrations
```

**Change it.** In a table that uses `$table->tenant()`, remove the separate `$table->index('team_id')` and its `dropIndex()`. Otherwise running your migrations from scratch, as your tests do, fails with a duplicate index. These can stay:

- a chained `$table->tenant()->index()`
- composite indexes, such as `$table->index(['team_id', 'created_at'])`
- indexes on columns added with `$table->tenantKey()`

**Existing tables don't change.** On PostgreSQL and SQLite they may have no index on the tenant column. Run `php artisan tenancy:audit`, and add the composite index it suggests in a new migration. A plain `index('team_id')` there would be a duplicate on a new database.

## Upgrading to 0.9 from 0.8

### `--all` stops at the first tenant that fails

`tenancy:run` and commands that use `InteractsWithTenants` used to run every tenant and exit with 0, even if some failed. With `--all` they now stop at the first failure and exit with its code.

**Find it.** Look in your scheduler, deploy scripts and cron jobs:

```bash
grep -rn -e "--all" routes app
```

**Change it.** Add `--continue-on-error` where every tenant must be reached:

```php
Schedule::command('tenancy:run "invoices:send-reminders" --all --continue-on-error')->daily();
```

The command still exits with a failure code if a tenant failed.

### `--tenant` or `--all` is required

The same commands now print an error and exit with code 2 when given neither. They used to do nothing and exit with 0. Add the option you meant.
