<?php

namespace Rias\StatamicRedirect\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Facades\Cache;
use Rias\StatamicRedirect\Contracts\Redirect as RedirectContract;
use Rias\StatamicRedirect\Data\Error;
use Rias\StatamicRedirect\Exceptions\GoneHttpException;
use Rias\StatamicRedirect\Facades\Redirect;
use Rias\StatamicRedirect\Jobs\CleanErrorsJob;
use Statamic\Facades\Site;
use Statamic\Sites\Site as StatamicSite;
use Statamic\Support\Str;

class HandleNotFound
{
    private array $cachedRedirects;

    public function handle(Request $request, Closure $next)
    {
        /** @var Response $response */
        $response = $next($request);

        if ($response->getStatusCode() !== 404 || ! config('statamic.redirect.enable', true)) {
            return $response;
        }

        // Statamic's static cache reads the status and headers of a page from this
        // event. Fire it while the response is still a 404, otherwise a redirect
        // is stored in its place and, with shared errors, served for every 404.
        event(new ResponsePrepared($request, $response));

        try {
            $site = Site::findByUrl($request->url()) ?? Site::default();
            $requestUri = $request->getRequestUri();
            $hasQueryString = str_contains($requestUri, '?');
            $queryString = $hasQueryString ? Str::after($requestUri, '?') : null;
            $uri = Str::before($requestUri, '?');

            // Remove site URI
            $siteUri = Str::after($site->url(), '/');
            if (! empty($siteUri) && str_contains($uri, $siteUri)) {
                $uri = Str::after($uri, $site->url());
            }
            // Make sure it starts with '/'
            $uri = Str::start($uri, '/');
            // Make sure we remove any trailing slash
            $uri = Str::chopEnd($uri, '/');

            if ($hasQueryString) {
                $uri = "{$uri}?{$queryString}";
            }

            $error = null;

            if (config('statamic.redirect.log_errors', true)) {
                $error = rescue(fn () => $this->createError($request, $site->handle(), $uri));
                rescue(function () {
                    CleanErrorsJob::dispatchIf(config('statamic.redirect.clean_errors_on_save'));
                });
            }

            $this->cachedRedirects = $hasQueryString
                ? []
                : Cache::get('statamic.redirect.redirects', []);

            if (isset($this->cachedRedirects[$site->handle()][$uri])) {
                rescue(fn () => $this->markRedirectUsed($this->cachedRedirects[$site->handle()][$uri]['id']));

                if ($error) {
                    rescue(fn () => $this->markErrorHandled($error, $this->cachedRedirects[$site->handle()][$uri]['destination']));
                }

                if ((string) $this->cachedRedirects[$site->handle()][$uri]['type'] === '410') {
                    throw new GoneHttpException;
                }

                $destination = $this->cachedRedirects[$site->handle()][$uri]['destination'];

                if (! is_null($destination)) {
                    return redirect(
                        $this->mergeQuery($request, $this->prependSitePrefix($site, $destination)),
                        $this->cachedRedirects[$site->handle()][$uri]['type'],
                    );
                }
            }

            if (! $redirect = Redirect::findByUrl($site->handle(), $uri)) {
                return $response;
            }

            rescue(fn () => $this->markRedirectUsed($redirect->id()));

            if (! $hasQueryString) {
                $this->cacheNewRedirect($site, $redirect, $uri);
            }

            if ($error) {
                rescue(fn () => $this->markErrorHandled($error, $redirect->destination()));
            }

            if ((string) $redirect->type() === '410') {
                throw new GoneHttpException;
            }

            return redirect(
                $this->mergeQuery($request, $this->prependSitePrefix($site, $redirect->destination())),
                $redirect->type()
            );
        } catch (\Exception $e) {
            if ($e instanceof GoneHttpException) {
                throw $e;
            }

            // Preserve the original 404 if resolving the redirect itself fails.
            report($e);

            return $response;
        }
    }

    private function createError(Request $request, string $site, string $url): Error
    {
        $connection = (new Error)->getConnection();

        return $connection->transaction(function () use ($connection, $request, $site, $url) {
            // SQLite ignores lockForUpdate and starts transactions deferred, so two
            // requests that both read first deadlock when they upgrade to write, and
            // one fails at once with "database is locked". An UPDATE takes the write
            // lock even when it matches no rows, so the other request waits instead.
            if ($connection->getDriverName() === 'sqlite') {
                Error::query()->whereRaw('0 = 1')->update(['lastSeenAt' => 0]);
            }

            // A current, locking read also protects existing errors from cleanup
            // until their counter and hit have both been saved.
            $error = Error::findByUrl($url, $site, lockForUpdate: true);

            if (! $error) {
                $error = new Error(['site' => $site, 'url' => $url]);
            }

            $error->lastSeenAt = now()->timestamp;
            $error->save();

            $error->addHit(now()->timestamp, [
                'userAgent' => $request->userAgent(),
                'ip' => $request->ip(),
                'referer' => $request->header('referer'),
            ]);

            return $error;
        }, 3);
    }

    private function markErrorHandled(Error $error, ?string $destination): void
    {
        $error->handled = true;
        $error->handledDestination = $destination;
        $error->save();
    }

    private function markRedirectUsed($id): void
    {
        if (! config('statamic.redirect.log_last_used_at', true)) {
            return;
        }

        $redirect = Redirect::find($id);

        if (! $redirect) {
            return;
        }

        $redirect->lastUsedAt(now());
        $redirect->save();
    }

    /**
     * @param  \Rias\StatamicRedirect\Data\Redirect  $redirect
     */
    private function cacheNewRedirect(StatamicSite $site, RedirectContract $redirect, string $url): void
    {
        $this->cachedRedirects[$site->handle()][$url] = [
            'id' => $redirect->id(),
            'destination' => $redirect->destination(),
            'type' => $redirect->type(),
        ];

        Cache::put('statamic.redirect.redirects', $this->cachedRedirects);
    }

    private function prependSitePrefix(StatamicSite $site, string $destination): string
    {
        if (Str::startsWith($destination, ['http://', 'https://'])) {
            return $destination;
        }

        $siteUrl = rtrim($site->url(), '/');

        if (empty($siteUrl) || $siteUrl === '/' || Str::startsWith($siteUrl, ['http://', 'https://'])) {
            return $destination;
        }

        $hasSitePrefix = Site::all()->contains(function (StatamicSite $site) use ($destination) {
            $siteUrl = rtrim($site->url(), '/');

            return ! empty($siteUrl)
                && $siteUrl !== '/'
                && (Str::startsWith($destination, $siteUrl.'/') || $destination === $siteUrl);
        });

        if ($hasSitePrefix) {
            return $destination;
        }

        return $siteUrl.'/'.ltrim($destination, '/');
    }

    public function mergeQuery(Request $request, string $destination): string
    {
        if (! config('statamic.redirect.preserve_query_strings')) {
            return $destination;
        }

        if (! $request->getQueryString()) {
            return $destination;
        }

        $destination_parsed = parse_url($destination);
        $destination_query = [];

        if (isset($destination_parsed['query'])) {
            parse_str($destination_parsed['query'], $destination_query);
        }
        // in case of duplicate keys, the destination ones take precedence
        $query = array_merge($request->query(), $destination_query);

        ksort($query);

        if (count($query)) {
            // make sure to preserve fragment if specified in destination
            $fragment = isset($destination_parsed['fragment']) ? '#'.$destination_parsed['fragment'] : '';
            if (($urlBeforeFragment = strstr($destination, '#', true)) === false) {
                $urlBeforeFragment = $destination;
            }
            if (($urlBeforeQuery = strstr($urlBeforeFragment, '?', true)) === false) {
                $urlBeforeQuery = $destination;
            }

            $destination = $urlBeforeQuery.'?'.http_build_query($query).$fragment;
        }

        return $destination;
    }
}
