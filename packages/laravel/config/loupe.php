<?php

use Loupekit\Loupe\Models\Comment;

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    | Master switch. When false, the @loupeWidget directive renders nothing and
    | the routes are not registered. Handy to disable in specific environments.
    */
    'enabled' => env('LOUPE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Route path & domain
    |--------------------------------------------------------------------------
    | Everything (the JSON API, the blob endpoint and the dashboard) is nested
    | under this prefix so it never collides with your own routes. The SDK is
    | pointed at url(config('loupe.path')) and appends "/v1/...".
    */
    'path' => env('LOUPE_PATH', 'loupe'),
    'domain' => env('LOUPE_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Asset URL
    |--------------------------------------------------------------------------
    | Base URL that Loupe's OWN published assets (public/vendor/loupe/**) are
    | served from. These files live on the app's own filesystem — never on your
    | CDN — so Loupe resolves them from the app URL, deliberately bypassing
    | Laravel's asset() / ASSET_URL (which would point them at a CDN that doesn't
    | have them, causing 404s and a silently missing widget). Defaults to the app
    | URL. Set this only if you serve public/vendor/loupe from a different origin.
    */
    'asset_url' => env('LOUPE_ASSET_URL'),

    /*
    |--------------------------------------------------------------------------
    | Project key
    |--------------------------------------------------------------------------
    | A single Laravel app is one Loupe "project". Comments are scoped by this
    | key so you can later point several apps at a shared store if you wish.
    */
    'project_key' => env('LOUPE_PROJECT_KEY', 'app'),

    /*
    |--------------------------------------------------------------------------
    | Middleware
    |--------------------------------------------------------------------------
    | The "api" stack protects the JSON API the widget talks to; "dashboard"
    | protects the triage board. Both default to the session guard so identity
    | is the logged-in user. Add Sanctum's stateful middleware here for a
    | cross-subdomain SPA.
    |
    | "blobs" protects the route that serves screenshots and recordings. null
    | (the default) keeps it public: anyone holding a link can open the file.
    | Set a stack such as ['web', 'loupe.auth'] to require a signed-in person
    | who may use Loupe (the "use" ability is added for you), and point "disk"
    | below at a private disk. The answer is then private and never cached.
    | Apps that receive your tickets through Loupe Hub fetch these files
    | without a session, so they can no longer download your screenshots.
    */
    'middleware' => [
        'api' => ['web', 'loupe.auth'],
        'dashboard' => ['web', 'loupe.auth'],
        'blobs' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Guards
    |--------------------------------------------------------------------------
    | Guards Loupe resolves the current user through, in order — the first
    | authenticated one wins. This keeps identity consistent between the widget
    | (author) and the API across apps that use SEPARATE guards for users and
    | admins (e.g. LOUPE_GUARDS=web,admin). Empty (the default) means "use the
    | app's default guard", i.e. identical to auth()->user() — fully backward
    | compatible for single-guard apps.
    */
    'guards' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('LOUPE_GUARDS', ''))),
        fn ($guard) => $guard !== '',
    )),

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    | Decide WHICH users may use the widget ("use") and see the dashboard
    | ("dashboard"). Two mechanisms, checked in this order:
    |   1. A closure here (takes the authenticated user, returns bool).
    |   2. Otherwise the Gate abilities "loupe:use" / "loupe:admin" defined in
    |      the published App\Providers\LoupeServiceProvider.
    | Leave null to use the Gate abilities.
    */
    'authorize' => [
        'use' => null,
        'dashboard' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Frictionless local access
    |--------------------------------------------------------------------------
    | When true (default), any authenticated user may use Loupe and open the
    | dashboard in the `local` environment — so a fresh install "just works" in
    | development without configuring gates. In every other environment access
    | is governed by the closures above / the loupe:use & loupe:admin gates.
    | An explicit `authorize` closure (above) always takes precedence, in all
    | environments. Set false to require authorization even locally.
    */
    'allow_in_local' => true,

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    | The Eloquent model used to persist comments (swap for your own subclass
    | to add relationships/scopes) and the table it lives in.
    */
    'comment_model' => Comment::class,
    'table' => 'loupe_comments',

    /*
    |--------------------------------------------------------------------------
    | User payload
    |--------------------------------------------------------------------------
    | How the @loupeWidget directive describes the current user to the SDK.
    |
    | Prefer a class-string, resolved through the container and called via __invoke:
    |     'user_resolver' => App\Support\LoupeUserResolver::class,
    |
    | A Closure works too, but it is NOT serializable: `php artisan config:cache`
    | would fail with "the value at loupe.user_resolver is non-serializable", and
    | because config:cache boots the providers before serializing, injecting the
    | Closure at runtime does not avoid it either.
    */
    'user_resolver' => null,

    /*
    |--------------------------------------------------------------------------
    | Who can be @mentioned
    |--------------------------------------------------------------------------
    | The widget's mention list (GET {path}/v1/people). By default: the users of
    | each guard in `guards` whose email is in `allowed_emails`, plus everyone who
    | has already written in this project's threads. A class-string resolved
    | through the container and called with no arguments replaces that; it returns
    | a list of ['id' => …, 'name' => …, 'email' => …], ids as describeUser() gives them.
    */
    'people_resolver' => null,

    'allowed_emails' => array_values(array_filter(array_map(
        fn ($email) => strtolower(trim($email)),
        explode(',', (string) env('LOUPE_ALLOWED_EMAILS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Time zone & locale for the widget
    |--------------------------------------------------------------------------
    | Every timestamp the widget shows ("who raised this, and when") is rendered
    | in this IANA time zone — e.g. "Africa/Cairo" — so a team in one place reads
    | one clock whatever a reporter's laptop is set to. Null means the app's own
    | timezone (config('app.timezone')). The locale (BCP 47, e.g. "en-GB" for
    | day-first dates) is the browser's when null.
    */
    'timezone' => env('LOUPE_TIMEZONE'),
    'locale' => env('LOUPE_LOCALE'),

    /*
    |--------------------------------------------------------------------------
    | Screenshot storage
    |--------------------------------------------------------------------------
    | Screenshots are stored on this filesystem disk under "blob_path". The
    | default "public" disk serves them directly; a private disk is streamed
    | through the (unguessable-id) blob route instead. A private disk only
    | keeps files private when "middleware.blobs" above protects that route.
    */
    'disk' => env('LOUPE_DISK', 'public'),
    'blob_path' => 'loupe/screenshots',

    /*
    |--------------------------------------------------------------------------
    | Loupe Hub (optional)
    |--------------------------------------------------------------------------
    | Also send every NEW comment to Loupe Hub, which checks the author belongs
    | to your organization and forwards it to your project's webhook. Off unless
    | all three values are set. Create the project in the Hub dashboard to get
    | its Project ID (prj_…) and Project Secret (psk_…).
    |
    | The request is signed with the Project Secret and carries the logged-in
    | user's email. It runs as a queued job (after the response on the "sync"
    | queue), and a Hub failure is logged — it never breaks comment creation.
    */
    'hub' => [
        'url' => env('LOUPE_HUB_URL'),
        'project_id' => env('LOUPE_PROJECT_ID'),
        'project_secret' => env('LOUPE_PROJECT_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Activity feed
    |--------------------------------------------------------------------------
    | The widget's Activity tab reads its feed from this app: comments added,
    | edited, moved and deleted, and tickets sent to or received from other
    | projects through Loupe Hub. Rows older than "retention_days" are pruned
    | as new ones are written. Needs the loupe_activity migration.
    */
    'activity' => [
        'enabled' => env('LOUPE_ACTIVITY', true),
        'retention_days' => 30,
    ],

];
