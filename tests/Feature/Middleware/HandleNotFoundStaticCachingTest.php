<?php

use Illuminate\Support\Facades\View;
use Rias\StatamicRedirect\Facades\Redirect;
use Statamic\Facades\Blink;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\NoCache\Session;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('statamic.static_caching.strategy', 'half');
    config()->set('statamic.static_caching.share_errors', true);

    View::getFinder()->prependLocation(__DIR__.'/../../__fixtures__/views');

    expect(app(Cacher::class))->toBeInstanceOf(ApplicationCacher::class);

    // Request a page without the state an earlier request left in memory.
    $this->visit = function (string $url) {
        Blink::flush();
        app()->forgetInstance(Session::class);

        return $this->get($url);
    };
});

it('does not cache a redirect as the shared 404 page', function (int $type) {
    Redirect::make()->source('/old')->destination('/new')->type($type)->save();

    // The redirected URL has to be the first 404 after the cache is cleared.
    ($this->visit)('/old')->assertStatus($type);

    ($this->visit)('/missing')->assertNotFound()->assertSee('Page not found')->assertHeaderMissing('Location');
    ($this->visit)('/also-missing')->assertNotFound()->assertHeaderMissing('Location');

    // Repeat visits are served from the static cache.
    ($this->visit)('/old')->assertStatus($type);
    ($this->visit)('/missing')->assertNotFound()->assertHeaderMissing('Location');
})->with([301, 302, 410]);

it('applies a redirect that was added after the 404 was cached', function () {
    ($this->visit)('/missing')->assertNotFound();

    Redirect::make()->source('/missing')->destination('/new')->type(302)->save();

    ($this->visit)('/missing')->assertRedirect('/new');
    ($this->visit)('/also-missing')->assertNotFound();
});
