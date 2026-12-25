<?php

declare(strict_types=1);

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use UbayedTanvir\LaravelTenancy\Facades\Tenancy;
use UbayedTanvir\LaravelTenancy\Http\Middleware\IdentifyTenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Post;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Models\Tenant;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\DeferredWorkJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Queues\RecordTenantJob;
use UbayedTanvir\LaravelTenancy\Tests\Fixtures\Support\TenantProbe;

/*
 * Work Laravel runs later must run in the tenant context it was registered
 * in: that tenant (or none), isolated from any enclosing crossTenant(), with
 * the tenant URL default pointing at it.
 */

beforeEach(function (): void {
    TenantProbe::reset();
    RecordTenantJob::$runs = [];

    $this->a = Tenant::query()->create(['slug' => 'a']);
    $this->b = Tenant::query()->create(['slug' => 'b']);
});

/**
 * Flush deferred callbacks the way a finished Artisan command does.
 */
function finishCommand(): void
{
    event(new CommandFinished('some:command', new ArrayInput([]), new NullOutput, 0));
}

describe('defer()', function (): void {
    it('runs a callback in the tenant it was registered in when a nested runFor() flushes', function (): void {
        Tenancy::initialize($this->a);

        defer(fn () => TenantProbe::record('deferred'));

        Tenancy::runFor($this->b, finishCommand(...));

        expect(TenantProbe::tenant('deferred'))->toBe($this->a->getKey())
            ->and(Tenancy::id())->toBe($this->a->getKey());
    });

    it('runs a callback registered in runFor() in that tenant when flushed outside it', function (): void {
        Tenancy::initialize($this->a);

        Tenancy::runFor($this->b, fn () => defer(fn () => TenantProbe::record('deferred')));

        finishCommand();

        expect(TenantProbe::tenant('deferred'))->toBe($this->b->getKey())
            ->and(Tenancy::id())->toBe($this->a->getKey());
    });

    it('runs a callback registered with no tenant with no tenant', function (): void {
        defer(fn () => TenantProbe::record('deferred'));

        Tenancy::initialize($this->a);
        finishCommand();

        expect(TenantProbe::$seen['deferred']['tenant'])->toBeNull()
            ->and(Tenancy::id())->toBe($this->a->getKey());
    });

    it('scopes queries and writes in the callback to its tenant', function (): void {
        Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'a-row']));
        Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b-row']));

        Tenancy::initialize($this->a);

        defer(function (): void {
            Cache::put('titles', Post::query()->pluck('title')->all());
            Post::query()->create(['title' => 'written']);
        });

        Tenancy::runFor($this->b, finishCommand(...));

        expect(Cache::get('titles'))->toBe(['a-row'])
            ->and(Post::query()->where('title', 'written')->exists())->toBeTrue();
    });

    it('keeps the name and the always flag', function (): void {
        Tenancy::initialize($this->a);

        defer(fn () => TenantProbe::record('forgotten'), 'named');
        defer(fn () => TenantProbe::record('always'))->always();
        defer()->forget('named');

        event(new CommandFinished('some:command', new ArrayInput([]), new NullOutput, 1));

        expect(TenantProbe::$seen)->toHaveKey('always')
            ->not->toHaveKey('forgotten')
            ->and(TenantProbe::tenant('always'))->toBe($this->a->getKey());
    });

    it('runs in the tenant through a real Artisan::call()', function (): void {
        // As a booted app does: Artisan fires CommandFinished for called commands.
        $kernel = resolve(ConsoleKernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);

        Artisan::command('tenancy:probe-noop', fn (): int => 0);

        Tenancy::initialize($this->a);

        defer(fn () => TenantProbe::record('deferred'));

        Tenancy::runFor($this->b, fn (): int => Artisan::call('tenancy:probe-noop'));

        expect(TenantProbe::tenant('deferred'))->toBe($this->a->getKey());
    });
});

describe('crossTenant() isolation', function (): void {
    it('does not carry crossTenant() into runFor()', function (): void {
        Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'a-row']));
        Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b-row']));

        $titles = Tenancy::crossTenant(fn () => Tenancy::runFor($this->a, fn (): array => [
            'titles' => Post::query()->pluck('title')->all(),
            'cross' => Tenancy::crossTenantEnabled(),
        ]));

        expect($titles)->toBe(['titles' => ['a-row'], 'cross' => false]);
    });

    it('restores crossTenant() after runFor() returns inside it', function (): void {
        $after = Tenancy::crossTenant(function (): bool {
            Tenancy::runFor($this->a, fn (): null => null);

            return Tenancy::crossTenantEnabled();
        });

        expect($after)->toBeTrue()
            ->and(Tenancy::crossTenantEnabled())->toBeFalse();
    });

    it('keeps writes in runFor() inside crossTenant() to that tenant', function (): void {
        $bPost = Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b-row']));

        Tenancy::crossTenant(fn () => Tenancy::runFor($this->a, fn (): int => Post::query()->whereKey($bPost->getKey())->update(['title' => 'moved'])));

        expect(Tenancy::crossTenant(fn () => Post::query()->whereKey($bPost->getKey())->value('title')))->toBe('b-row');
    });

    it('runs deferred work registered in crossTenant() isolated', function (): void {
        Tenancy::initialize($this->a);

        Tenancy::crossTenant(function (): void {
            defer(fn () => TenantProbe::record('deferred'));

            finishCommand();
        });

        expect(TenantProbe::$seen['deferred'])->toBe(['tenant' => $this->a->getKey(), 'cross' => false]);
    });
});

describe('terminating callbacks', function (): void {
    it('runs a terminating callback registered in runFor() in that tenant', function (): void {
        Tenancy::initialize($this->a);

        Tenancy::runFor($this->b, fn () => app()->terminating(fn () => TenantProbe::record('terminating')));

        app()->terminate();

        expect(TenantProbe::tenant('terminating'))->toBe($this->b->getKey())
            ->and(Tenancy::id())->toBe($this->a->getKey());
    });

    it('binds nested runFor() callbacks to the innermost tenant', function (): void {
        $c = Tenant::query()->create(['slug' => 'c']);

        Tenancy::runFor($this->a, function () use ($c): void {
            app()->terminating(fn () => TenantProbe::record('outer'));

            Tenancy::runFor($c, fn () => app()->terminating(fn () => TenantProbe::record('inner')));
        });

        app()->terminate();

        expect(TenantProbe::tenant('outer'))->toBe($this->a->getKey())
            ->and(TenantProbe::tenant('inner'))->toBe($c->getKey());
    });

    it('still injects dependencies into a bound terminating callback', function (): void {
        Tenancy::runFor($this->a, fn () => app()->terminating(function (Application $application): void {
            TenantProbe::record($application::class);
        }));

        app()->terminate();

        expect(TenantProbe::$seen)->toHaveKey(app()::class);
    });

    it('runs an after-response dispatch from runFor() in that tenant', function (): void {
        config(['queue.default' => 'sync']);

        Tenancy::initialize($this->a);

        Tenancy::runFor($this->b, fn () => dispatch(new RecordTenantJob)->afterResponse());

        expect(RecordTenantJob::$runs)->toBe([]);

        app()->terminate();

        expect(array_column(RecordTenantJob::$runs, 'tenant'))->toBe([$this->b->getKey()]);
    });
});

describe('a tenant request', function (): void {
    it('runs post-response work in the request tenant', function (): void {
        config(['queue.default' => 'sync']);

        Route::middleware(IdentifyTenant::class)->get('/{tenant}/later', function (): string {
            defer(fn () => TenantProbe::record('defer'));
            app()->terminating(fn () => TenantProbe::record('terminating'));
            dispatch(new RecordTenantJob)->afterResponse();

            return 'ok';
        });

        $this->get('/a/later')->assertOk();

        expect(TenantProbe::tenant('defer'))->toBe($this->a->getKey())
            ->and(TenantProbe::tenant('terminating'))->toBe($this->a->getKey())
            ->and(array_column(RecordTenantJob::$runs, 'tenant'))->toBe([$this->a->getKey()])
            ->and(Tenancy::initialized())->toBeFalse();
    });

    it('runs post-response work registered in runFor() in that tenant', function (): void {
        Route::middleware(IdentifyTenant::class)->get('/{tenant}/later', function (): string {
            Tenancy::runFor(Tenant::query()->where('slug', 'b')->firstOrFail(), function (): void {
                defer(fn () => TenantProbe::record('defer'));
                app()->terminating(fn () => TenantProbe::record('terminating'));
            });

            return 'ok';
        });

        $this->get('/a/later')->assertOk();

        expect(TenantProbe::tenant('defer'))->toBe($this->b->getKey())
            ->and(TenantProbe::tenant('terminating'))->toBe($this->b->getKey());
    });

    it('scopes post-response reads to the request tenant in lenient mode', function (): void {
        config(['tenancy.strict' => false]);

        Tenancy::runFor($this->a, fn () => Post::query()->create(['title' => 'a-row']));
        Tenancy::runFor($this->b, fn () => Post::query()->create(['title' => 'b-row']));

        Route::middleware(IdentifyTenant::class)->get('/{tenant}/later', function (): string {
            defer(fn (): bool => Cache::put('titles', Post::query()->pluck('title')->all()));

            return 'ok';
        });

        $this->get('/a/later')->assertOk();

        expect(Cache::get('titles'))->toBe(['a-row']);
    });
});

describe('the tenant URL default', function (): void {
    beforeEach(function (): void {
        Route::get('/{tenant}/doc', fn (): string => 'doc')->name('doc');
    });

    it('follows runFor(), each() and initialize() inside a tenant request', function (): void {
        Route::middleware(IdentifyTenant::class)->get('/{tenant}/links', function (): array {
            $links = ['before' => route('doc')];
            $links['inside'] = Tenancy::runFor(Tenant::query()->where('slug', 'b')->firstOrFail(), fn (): string => route('doc'));
            $links['after'] = route('doc');

            Tenancy::each(function () use (&$links): void {
                $links['each'][] = route('doc');
            });

            Tenancy::initialize(Tenant::query()->where('slug', 'b')->firstOrFail());
            $links['initialized'] = route('doc');

            return $links;
        });

        $this->get('/a/links')->assertExactJson([
            'before' => url('/a/doc'),
            'inside' => url('/b/doc'),
            'after' => url('/a/doc'),
            'each' => [url('/a/doc'), url('/b/doc')],
            'initialized' => url('/b/doc'),
        ]);
    });

    it('builds deferred work URLs for the tenant it was registered in', function (): void {
        Route::middleware(IdentifyTenant::class)->get('/{tenant}/links', function (): string {
            Tenancy::runFor(Tenant::query()->where('slug', 'b')->firstOrFail(), fn () => defer(fn (): bool => Cache::put('link', route('doc'))));

            return 'ok';
        });

        $this->get('/a/links')->assertOk();

        expect(Cache::get('link'))->toBe(url('/b/doc'));
    });

    it('is cleared after a tenant request', function (): void {
        Route::middleware(IdentifyTenant::class)->get('/{tenant}/ping', fn (): string => 'ok');

        $this->get('/a/ping')->assertOk();

        expect(URL::getDefaultParameters()['tenant'] ?? null)->toBeNull();
    });

    it('clears a leftover default when the next request resolves no tenant', function (): void {
        URL::defaults(['tenant' => 'a']);

        Route::middleware(IdentifyTenant::class)->get('/{tenant}/defaults', fn (): array => URL::getDefaultParameters());

        $this->get('/missing/defaults')->assertExactJson(['tenant' => null]);
    });

    it('is not added outside a request, so route() still needs the parameter', function (): void {
        Tenancy::runFor($this->a, fn (): null => null);

        expect(fn (): string => Tenancy::runFor($this->a, fn (): string => route('doc')))
            ->toThrow(UrlGenerationException::class)
            ->and(URL::getDefaultParameters())->not->toHaveKey('tenant');
    });
});

describe('a worker job', function (): void {
    beforeEach(function (): void {
        config([
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'connection' => config('database.default'),
                'table' => 'jobs',
                'queue' => 'default',
                'retry_after' => 90,
                'after_commit' => false,
            ],
        ]);
    });

    it("runs the job's deferred and after-response work in its tenant", function (): void {
        Tenancy::runFor($this->a, fn (): PendingDispatch => dispatch(new DeferredWorkJob));

        Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true]);

        expect(Cache::get('deferred_tenant'))->toBe($this->a->getKey())
            ->and(Cache::get('after_response_tenant'))->toBe($this->a->getKey())
            ->and(Tenancy::initialized())->toBeFalse();
    });
});
