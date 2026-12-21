<?php

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/**
 * Horizon runs the queue workers (the `horizon` service in docker-compose.yml; supervisors in
 * config/horizon.php) and serves the dashboard at /horizon on the API host.
 */
class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Who may open /horizon: admins only (the `admin` Gate), in every environment. Horizon's
     * default also lets everyone in when APP_ENV is local, which is what the dev stack and CI
     * run; the dashboard shows job payloads (order ids, recipients), so it is not opened up.
     * Guests and customers get 403. The dashboard uses the `web` session, the same session
     * cookie the SPA logs in with.
     */
    protected function authorization(): void
    {
        Horizon::auth(fn (Request $request): bool => Gate::forUser($request->user())->allows('admin'));
    }
}
