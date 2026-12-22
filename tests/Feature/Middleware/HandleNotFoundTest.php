<?php

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Rias\StatamicRedirect\Contracts\RedirectRepository;
use Rias\StatamicRedirect\Data\Error;
use Rias\StatamicRedirect\Data\Hit;
use Rias\StatamicRedirect\Enums\MatchTypeEnum;
use Rias\StatamicRedirect\Exceptions\GoneHttpException;
use Rias\StatamicRedirect\Facades\Redirect;
use Rias\StatamicRedirect\Http\Middleware\HandleNotFound;
use Rias\StatamicRedirect\Jobs\CleanErrorsJob;
use Statamic\Facades\Site;

beforeEach(function () {
    $this->middleware = app(HandleNotFound::class);
});

it('does nothing if the response is not a 404', function () {
    $this->middleware->handle(Request::create('/abc'), function () {
        return new Response('', 200);
    });

    expect(Error::query()->count())->toEqual(0);
});

it('does nothing if redirect is not enabled', function () {
    config()->set('statamic.redirect.enable', false);

    $request = Request::create('/abc');
    $request->headers->add([
        'referer' => 'some-referer',
    ]);

    $response = $this->middleware->handle($request, function () {
        return new Response('', 404);
    });

    expect(Error::query()->count())->toEqual(0);
});

it('prepares the 404 for static caching before redirecting', function () {
    Redirect::make()->source('/abc')->destination('/def')->save();

    $status = null;
    Event::listen(ResponsePrepared::class, function (ResponsePrepared $event) use (&$status) {
        $status = $event->response->getStatusCode();
    });

    $response = $this->middleware->handle(Request::create('/abc'), fn () => new Response('', 404));

    expect($status)->toBe(404)
        ->and($response->isRedirect())->toBeTrue();
});

it('creates an error when the response is 404 and saves metadata', function () {
    Carbon::setTestNow(now());

    $request = Request::create('/abc');
    $request->headers->add([
        'referer' => 'some-referer',
    ]);

    $response = $this->middleware->handle($request, function () {
        return new Response('', 404);
    });

    expect(Error::query()->count())->toEqual(1);
    expect($response->status())->toEqual(404);
    tap(Error::findByUrl('/abc'), function (Error $error) {
        expect($error->site)->toEqual(Site::default()->handle());
        expect($error->url)->toEqual('/abc');
        expect(count($error->hits))->toEqual(1);
        expect($error->lastSeenAt)->toEqual(now()->timestamp);
        expect($error->hits[0]['data']['userAgent'])->toEqual('Symfony');
        expect($error->hits[0]['data']['ip'])->toEqual('127.0.0.1');
        expect($error->hits[0]['data']['referer'])->toEqual('some-referer');
    });
});

it('logs the same error separately for each site', function () {
    Site::setSites([
        'default' => [
            'name' => 'English',
            'url' => '/',
            'locale' => 'en_US',
        ],
        'nl' => [
            'name' => 'Dutch',
            'url' => '/nl/',
            'locale' => 'nl_NL',
        ],
    ]);

    foreach (['/missing', '/nl/missing'] as $url) {
        $this->middleware->handle(Request::create($url), fn () => new Response('', 404));
    }

    expect(Error::query()->count())->toBe(2)
        ->and(Error::findByUrl('/missing', 'default')->site)->toBe('default')
        ->and(Error::findByUrl('/missing', 'nl')->site)->toBe('nl');
});

it('truncates long error urls before logging them', function () {
    $url = '/'.str_repeat('a', Error::MAX_URL_LENGTH + 100);

    $response = $this->middleware->handle(Request::create($url), function () {
        return new Response('', 404);
    });

    $error = Error::query()->first();

    expect($response->status())->toEqual(404);
    expect(Error::query()->count())->toEqual(1);
    expect(strlen($error->url))->toEqual(Error::MAX_URL_LENGTH);
    expect(Error::findByUrl($url)->is($error))->toBeTrue();
});

it('redirects and sets handled if a redirect is found', function (string $source, string $destination, string $requestUrl, string $result) {
    Redirect::make()
        ->source($source)
        ->destination($destination)
        ->save();

    $response = $this->middleware->handle(Request::create($requestUrl), function () {
        return new Response('', 404);
    });

    expect(Error::query()->count())->toEqual(1);
    tap(Error::findByUrl($source), function (Error $error) use ($destination) {
        expect($error->handled)->toEqual(true);
        expect($error->handledDestination)->toEqual($destination);
    });

    expect($response->isRedirect(url($result)))->toBeTrue();
})->with('provideRedirects');

it('redirects and sets handled if a redirect is found with eloquent', function (string $source, string $destination, string $requestUrl, string $result) {
    config()->set('statamic.redirect.redirect_connection', 'redirect-sqlite');

    DB::setDefaultConnection('redirect-sqlite');
    Schema::dropIfExists('redirects');
    require_once __DIR__.'/../../../database/migrations/create_redirect_redirects_table.php.stub';
    (new CreateRedirectRedirectsTable)->up();
    require_once __DIR__.'/../../../database/migrations/add_description_to_redirect_redirects_table.php.stub';
    (new AddDescriptionToRedirectRedirectsTable)->up();
    require_once __DIR__.'/../../../database/migrations/increase_redirect_redirects_table_url_length.php.stub';
    (new IncreaseRedirectRedirectsTableUrlLength)->up();
    include_once __DIR__.'/../../../database/migrations/version_4_upgrade.php.stub';
    (new Version4UpgradeMigration)->up();

    app()->singleton(RedirectRepository::class, function () {
        return new Rias\StatamicRedirect\Eloquent\Redirects\RedirectRepository(app('stache'));
    });
    Redirect::clearResolvedInstances();

    Redirect::make()
        ->source($source)
        ->destination($destination)
        ->save();

    $response = $this->middleware->handle(Request::create($requestUrl), function () {
        return new Response('', 404);
    });

    expect(Error::query()->count())->toEqual(1);
    tap(Error::findByUrl($source), function (Error $error) use ($destination) {
        expect($error->handled)->toEqual(true);
        expect($error->handledDestination)->toEqual($destination);
    });

    expect($response->isRedirect(url($result)))->toBeTrue();
})->with('provideRedirects');

dataset('provideRedirects', function () {
    return [
        ['/abc', '/def', '/abc', '/def'],
        ['/abc', '/def', 'abc', '/def'],
        ['/abc', '/def', '/abc/', '/def'],
        ['/abc', '/def', 'abc/', '/def'],
    ];
});

it('handles 410 redirects', function () {
    Redirect::make()
        ->source('/abc')
        ->type(410)
        ->save();

    try {
        $this->middleware->handle(Request::create('/abc'), function () {
            return new Response('', 404);
        });
    } catch (GoneHttpException $e) {
        expect($e->getStatusCode())->toEqual(410);
    }

    expect(Error::query()->count())->toEqual(1);
    expect(Error::findByUrl('/abc'))->not->toBeNull();
    expect(Error::findByUrl('/abc')->handled)->toEqual(true);
});

it('handles query parameters', function () {
    Redirect::make()
        ->source('/abc?lang=nl')
        ->destination('/nl')
        ->save();

    Redirect::make()
        ->source('/abc?lang=fr')
        ->destination('/fr')
        ->save();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['lang' => 'nl']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/nl')))->toBeTrue();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['lang' => 'fr']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/fr')))->toBeTrue();
});

it('can preserve query strings', function () {
    config()->set('statamic.redirect.preserve_query_strings', true);

    Redirect::make()
        ->source('/abc?lang=nl')
        ->destination('/nl')
        ->save();

    Redirect::make()
        ->source('/abc?lang=fr')
        ->destination('/fr')
        ->save();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['lang' => 'nl']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/nl?lang=nl')))->toBeTrue();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['lang' => 'fr']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/fr?lang=fr')))->toBeTrue();
});

it('merges query strings', function () {
    config()->set('statamic.redirect.preserve_query_strings', true);

    Redirect::make()
        ->source('/abc?another=value')
        ->destination('/fr?lang=fr')
        ->save();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['another' => 'value']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/fr?another=value&lang=fr')))->toBeTrue();
});

it('merges query strings on urls without path', function () {
    config()->set('statamic.redirect.preserve_query_strings', true);

    Redirect::make()
        ->source('/abc?another=value')
        ->destination('?lang=fr')
        ->save();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['another' => 'value']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('?another=value&lang=fr')))->toBeTrue();
});

it('merges query strings on urls with fragment', function () {
    config()->set('statamic.redirect.preserve_query_strings', true);

    Redirect::make()
        ->source('/abc?another=value')
        ->destination('/abc?lang=fr#some-fragment?with=fragment_param')
        ->save();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['another' => 'value']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/abc?another=value&lang=fr#some-fragment?with=fragment_param')))->toBeTrue();
});

it('merges query strings on urls without path with fragment', function () {
    config()->set('statamic.redirect.preserve_query_strings', true);

    Redirect::make()
        ->source('/abc?another=value')
        ->destination('?lang=fr#some-fragment?with=fragment_param')
        ->save();

    $response = $this->middleware->handle(Request::create('/abc', 'GET', ['another' => 'value']), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('?another=value&lang=fr#some-fragment?with=fragment_param')))->toBeTrue();
});

it('can redirect to external urls', function () {
    Redirect::make()
        ->source('/abc/(.*)')
        ->destination('https://google.com?s=$1')
        ->matchType(MatchTypeEnum::REGEX)
        ->save();

    $response = $this->middleware->handle(Request::create('/abc/a'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect('https://google.com?s=a'))->toBeTrue();
});

it('can redirect correctly with regex', function () {
    Redirect::make()
        ->source('/notfound*')
        ->destination('/')
        ->matchType(MatchTypeEnum::REGEX)
        ->save();

    $response = $this->middleware->handle(Request::create('/notfound2'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/')))->toBeTrue();
});

it('can redirect correctly with regex placeholder', function () {
    Redirect::make()
        ->source('/notfound(.*)')
        ->destination('/$1')
        ->matchType(MatchTypeEnum::REGEX)
        ->save();

    $response = $this->middleware->handle(Request::create('/notfound2'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/2')))->toBeTrue();
});

it('can redirect the homepage', function () {
    Redirect::make()
        ->source('/')
        ->destination('/blog')
        ->matchType(MatchTypeEnum::EXACT)
        ->save();

    $response = $this->middleware->handle(Request::create('/'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/blog')))->toBeTrue();
});

it('handles trailing slashes', function () {
    Redirect::make()
        ->source('/foo')
        ->destination('/bar')
        ->matchType(MatchTypeEnum::EXACT)
        ->save();

    $response = $this->middleware->handle(Request::create('/foo/'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/bar')))->toBeTrue();
});

it('handles if the source has a trailing slash', function () {
    Redirect::make()
        ->source('/foo/')
        ->destination('/bar')
        ->matchType(MatchTypeEnum::EXACT)
        ->save();

    $response = $this->middleware->handle(Request::create('/foo'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/bar')))->toBeTrue();
});

it('matches an exact redirect when a trailing slash precedes a query string', function () {
    Redirect::make()
        ->source('/foo')
        ->destination('/bar')
        ->matchType(MatchTypeEnum::EXACT)
        ->save();

    $response = $this->middleware->handle(Request::create('/foo/?utm_source=x'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/bar')))->toBeTrue();
});

it('keeps the query string when normalizing a trailing slash', function () {
    Redirect::make()
        ->source('/foo?lang=nl')
        ->destination('/nl')
        ->matchType(MatchTypeEnum::EXACT)
        ->save();

    $response = $this->middleware->handle(Request::create('/foo/?lang=nl'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/nl')))->toBeTrue();
});

it('does not cache redirects requested with query strings', function () {
    Cache::forget('statamic.redirect.redirects');

    Redirect::make()
        ->source('/foo')
        ->destination('/bar')
        ->matchType(MatchTypeEnum::EXACT)
        ->save();

    $firstResponse = $this->middleware->handle(Request::create('/foo?utm_source=one'), function () {
        return new Response('', 404);
    });
    $secondResponse = $this->middleware->handle(Request::create('/foo?utm_source=two'), function () {
        return new Response('', 404);
    });

    expect($firstResponse->isRedirect(url('/bar')))->toBeTrue()
        ->and($secondResponse->isRedirect(url('/bar')))->toBeTrue()
        ->and(Cache::get('statamic.redirect.redirects', []))->toBe([]);
});

it('cleans if config is set to clean', function () {
    config()->set('statamic.redirect.clean_errors', true);
    config()->set('statamic.redirect.clean_errors_on_save', true);
    config()->set('statamic.redirect.keep_unique_errors', 1);

    Error::create(['url' => 'url1'])->addHit(now()->timestamp);
    Error::create(['url' => 'url2'])->addHit(now()->timestamp);
    Error::create(['url' => 'url3'])->addHit(now()->timestamp);

    $request = Request::create('/abc');

    $this->middleware->handle($request, function () {
        return new Response('', 404);
    });

    expect(Error::count())->toEqual(1);
});

it('doesnt log errors if log errors is false', function () {
    config()->set('statamic.redirect.log_errors');

    $request = Request::create('/abc');
    $request->headers->add([
        'referer' => 'some-referer',
    ]);

    $response = $this->middleware->handle($request, function () {
        return new Response('', 404);
    });

    expect(Error::query()->count())->toEqual(0);
    expect($response->status())->toEqual(404);
});

it('doesnt log hits if log hits is false', function () {
    config()->set('statamic.redirect.log_errors', true);
    config()->set('statamic.redirect.log_hits', false);

    $request = Request::create('/abc');

    $response = $this->middleware->handle($request, function () {
        return new Response('', 404);
    });

    expect(Error::query()->count())->toEqual(1);
    expect(count(Error::findByUrl('/abc')->hits ?? []))->toEqual(0);
    expect(Error::findByUrl('/abc')->hitsCount)->toEqual(1);
    // Still add count
    expect($response->status())->toEqual(404);
});

it('delivers redirects even when tracking fails', function (string $failureAt, bool $cached, int $status) {
    Exceptions::fake();
    $failure = new RuntimeException('Tracking unavailable');
    $redirect = Redirect::make()->source('/abc')->destination('/def')->type($status);
    $redirect->save();

    if ($cached) {
        Cache::put('statamic.redirect.redirects', [Site::default()->handle() => [
            '/abc' => ['id' => $redirect->id(), 'destination' => '/def', 'type' => $status],
        ]]);
    }

    $dispatcher = Error::getEventDispatcher();
    Error::setEventDispatcher(clone $dispatcher);
    $repository = Redirect::getFacadeRoot();

    try {
        match ($failureAt) {
            'error' => Error::creating(fn () => throw $failure),
            'hit' => Hit::creating(fn () => throw $failure),
            'cleanup' => app()->bindMethod([CleanErrorsJob::class, 'handle'], fn () => throw $failure),
            'handled' => Error::saving(function (Error $error) use ($failure) {
                if ($error->handled) {
                    throw $failure;
                }
            }),
            'last_used' => Redirect::swap(tap(Mockery::mock($repository), function ($mock) use ($failure) {
                $mock->shouldReceive('save')->andThrow($failure);
            })),
        };

        $handle = fn () => $this->middleware->handle(Request::create('/abc'), fn () => new Response('', 404));

        if ($status === 410) {
            expect($handle)->toThrow(GoneHttpException::class);
        } else {
            $response = $handle();
            expect($response->getStatusCode())->toBe($status)
                ->and($response->headers->get('Location'))->toBe(url('/def'));
        }

        Exceptions::assertReported(fn (RuntimeException $e) => $e === $failure);
    } finally {
        Error::setEventDispatcher($dispatcher);
        Redirect::swap($repository);
    }
})->with(['error', 'hit', 'cleanup', 'handled', 'last_used'])->with([false, true])->with([301, 302, 410]);

it('rolls back failed hit writes without changing the original 404', function (bool $existing) {
    config()->set('statamic.redirect.clean_errors_on_save', false);
    Exceptions::fake();

    if ($existing) {
        Error::create(['site' => Site::default()->handle(), 'url' => '/abc'])
            ->addHit(now()->subDay()->timestamp);
    }

    $before = Error::findByUrl('/abc')?->getAttributes();
    $dispatcher = Hit::getEventDispatcher();
    Hit::setEventDispatcher(clone $dispatcher);

    try {
        Hit::creating(fn () => throw new RuntimeException('Hit unavailable'));
        $original = new Response('Not found', 404);

        $response = $this->middleware->handle(Request::create('/abc'), fn () => $original);

        expect($response)->toBe($original)
            ->and(Error::findByUrl('/abc')?->getAttributes())->toBe($before)
            ->and(Hit::count())->toBe($existing ? 1 : 0);
    } finally {
        Hit::setEventDispatcher($dispatcher);
    }
})->with([false, true]);

it('prepends the site prefix to the redirect destination in multisite', function () {
    Site::setSites([
        'default' => [
            'name' => 'English',
            'url' => '/',
            'locale' => 'en_US',
        ],
        'nl' => [
            'name' => 'Dutch',
            'url' => '/nl/',
            'locale' => 'nl_NL',
        ],
    ]);

    Redirect::make()
        ->site('nl')
        ->source('/old-page')
        ->destination('/new-page')
        ->save();

    $response = $this->middleware->handle(Request::create('/nl/old-page'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/nl/new-page')))->toBeTrue();
});

it('does not double-prefix the destination when it already includes the site prefix', function () {
    Site::setSites([
        'default' => [
            'name' => 'English',
            'url' => '/',
            'locale' => 'en_US',
        ],
        'nl' => [
            'name' => 'Dutch',
            'url' => '/nl/',
            'locale' => 'nl_NL',
        ],
    ]);

    Redirect::make()
        ->site('nl')
        ->source('/old-page')
        ->destination('/nl/new-page')
        ->save();

    $response = $this->middleware->handle(Request::create('/nl/old-page'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/nl/new-page')))->toBeTrue();
});

it('does not prefix a destination for another site', function () {
    Site::setSites([
        'de' => [
            'name' => 'German',
            'url' => '/de/',
            'locale' => 'de_DE',
        ],
        'fr' => [
            'name' => 'French',
            'url' => '/fr/',
            'locale' => 'fr_FR',
        ],
    ]);

    Redirect::make()
        ->site('de')
        ->source('/test-redirect')
        ->destination('/fr/target-page')
        ->save();

    $response = $this->middleware->handle(Request::create('/de/test-redirect'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect(url('/fr/target-page')))->toBeTrue();
});

it('does not prefix external URLs in multisite', function () {
    Site::setSites([
        'default' => [
            'name' => 'English',
            'url' => '/',
            'locale' => 'en_US',
        ],
        'nl' => [
            'name' => 'Dutch',
            'url' => '/nl/',
            'locale' => 'nl_NL',
        ],
    ]);

    Redirect::make()
        ->site('nl')
        ->source('/old-page')
        ->destination('https://external.com/page')
        ->save();

    $response = $this->middleware->handle(Request::create('/nl/old-page'), function () {
        return new Response('', 404);
    });

    expect($response->isRedirect('https://external.com/page'))->toBeTrue();
});

/** @test * */
function it_will_not_find_redirects_from_different_sites()
{
    Redirect::make()
        ->site('some-different-site')
        ->source('/abc')
        ->destination('/def')
        ->save();

    $response = $this->middleware->handle(Request::create('/abc'), function () {
        return new Response('', 404);
    });

    expect($response->isNotFound())->toBeTrue();
    expect(Error::query()->count())->toEqual(1);
}
