<?php

namespace Loupekit\Loupe\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Loupekit\Loupe\Tests\TestCase;

/**
 * config('loupe.middleware.blobs') set: the screenshot route needs a signed-in person
 * who may use Loupe, and the answer is never cached.
 */
class ProtectedBlobTest extends TestCase
{
    /** A 1x1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M8AAAMCAoK1kX0AAAAASUVORK5CYII=';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // The route reads this when it is registered, so it is set before the provider boots.
        $app['config']->set('loupe.middleware.blobs', ['web', 'loupe.auth']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('loupe.disk', 'local');
        Storage::disk('local')->put('loupe/screenshots/shot.png', base64_decode(self::PNG));
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $this->get('/loupe/v1/blobs/shot.png')->assertRedirect('/login');
        $this->getJson('/loupe/v1/blobs/shot.png')->assertUnauthorized();
    }

    public function test_a_signed_in_person_who_may_not_use_loupe_is_refused(): void
    {
        config()->set('loupe.authorize.use', fn () => false);
        $this->actingAs($this->makeUser());

        $this->get('/loupe/v1/blobs/shot.png')->assertForbidden();
    }

    public function test_a_person_who_may_use_loupe_gets_the_file_uncached(): void
    {
        $this->actingAsAllowed();

        $response = $this->get('/loupe/v1/blobs/shot.png')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame(base64_decode(self::PNG), $response->getContent());
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);
    }

    public function test_the_check_comes_before_the_lookup(): void
    {
        // A missing file and an existing one look the same to a guest.
        $this->getJson('/loupe/v1/blobs/missing.png')->assertUnauthorized();
    }
}
