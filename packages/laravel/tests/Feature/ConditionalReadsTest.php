<?php

namespace Loupekit\Loupe\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Loupekit\Loupe\Models\Comment;
use Loupekit\Loupe\Support\Inbox;
use Loupekit\Loupe\Tests\TestCase;

/**
 * The polled reads answer 304 while nothing in the list changed, so a visible widget no longer reloads every
 * comment every few seconds, and any change (or one minute) brings a full answer again.
 */
class ConditionalReadsTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function comment(string $id, array $overrides = []): Comment
    {
        return Comment::query()->create(array_merge([
            'id' => $id, 'project_key' => 'app', 'url' => '/p', 'status' => 'open', 'body' => 'hi', 'kind' => 'element',
            'author' => ['id' => '1', 'name' => 'Sara'], 'author_id' => '1',
            'anchor' => ['testid' => null, 'cssPath' => 'div'], 'context' => ['html' => '<div></div>', 'styles' => []],
            'offset' => ['x' => 0, 'y' => 0],
        ], $overrides));
    }

    private function etagOf(string $uri): string
    {
        $response = $this->getJson($uri)->assertOk();
        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));

        return (string) $response->headers->get('ETag');
    }

    private function revalidate(string $uri, string $etag)
    {
        return $this->withHeaders(['If-None-Match' => $etag])->getJson($uri);
    }

    public function test_an_unchanged_list_is_a_304_with_no_body_and_does_not_load_the_rows(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:10');
        $this->actingAsAllowed();
        $this->comment('a');
        $uri = '/loupe/v1/comments?projectKey=app&url=%2Fp';
        $etag = $this->etagOf($uri);

        DB::enableQueryLog();
        $response = $this->revalidate($uri, $etag);
        $queries = array_column(DB::getQueryLog(), 'query');

        $response->assertStatus(304);
        $this->assertSame('', $response->getContent());
        $this->assertSame([], array_values(array_filter($queries, fn ($q) => str_starts_with($q, 'select * from "loupe_comments"'))), 'a 304 loads no comment rows');
    }

    public function test_a_new_an_edited_and_a_deleted_comment_each_bring_a_full_answer(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:10');
        $this->actingAsAllowed();
        $a = $this->comment('a');
        $uri = '/loupe/v1/comments?projectKey=app&url=%2Fp';

        $etag = $this->etagOf($uri);
        Carbon::setTestNow('2026-12-15 10:00:15');
        $this->comment('b');
        $this->assertSame(['b', 'a'], array_column($this->revalidate($uri, $etag)->assertOk()->json(), 'id'));

        $etag = $this->etagOf($uri);
        Carbon::setTestNow('2026-12-15 10:00:20');
        $a->update(['status' => 'done']);
        $this->assertSame('resolved', collect($this->revalidate($uri, $etag)->assertOk()->json())->firstWhere('id', 'a')['status']);

        $etag = $this->etagOf($uri);
        Comment::query()->whereKey('b')->delete();
        $this->assertSame(['a'], array_column($this->revalidate($uri, $etag)->assertOk()->json(), 'id'));
    }

    public function test_a_change_the_marker_cannot_see_still_arrives_within_a_minute(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:10');
        $this->actingAsAllowed();
        $this->comment('a');
        $uri = '/loupe/v1/comments?projectKey=app&url=%2Fp';
        $etag = $this->etagOf($uri);

        // A raw write that leaves the timestamps alone.
        DB::table('loupe_comments')->where('id', 'a')->update(['body' => 'edited outside Eloquent']);
        $this->revalidate($uri, $etag)->assertStatus(304);

        Carbon::setTestNow('2026-12-15 10:01:01');
        $this->assertSame('edited outside Eloquent', $this->revalidate($uri, $etag)->assertOk()->json('0.body'));
    }

    public function test_another_page_or_filter_does_not_reuse_the_etag(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:10');
        $this->actingAsAllowed();
        $this->comment('a', ['url' => '/p']);
        $this->comment('b', ['url' => '/q', 'created_at' => '2026-12-15 10:00:10']);

        $this->assertNotSame(
            $this->etagOf('/loupe/v1/comments?projectKey=app&url=%2Fp'),
            $this->etagOf('/loupe/v1/comments?projectKey=app&url=%2Fq'),
        );
        $this->assertSame(['b'], array_column($this->revalidate('/loupe/v1/comments?projectKey=app&url=%2Fq', 'W/"stale"')->assertOk()->json(), 'id'));
    }

    public function test_authorization_still_comes_first(): void
    {
        $this->getJson('/loupe/v1/comments?projectKey=app')->assertUnauthorized();
        $this->actingAs($this->makeUser());
        $this->withHeaders(['If-None-Match' => '*'])->getJson('/loupe/v1/comments?projectKey=app')->assertForbidden();
    }

    public function test_the_inbox_is_a_304_until_a_notification_arrives_or_is_read(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:10');
        $me = $this->actingAsAllowed();
        Inbox::notify((string) $me->id, 'c1', 'mention', 'One', 'Omar');
        $uri = '/loupe/v1/notifications';

        $etag = $this->etagOf($uri);
        $this->revalidate($uri, $etag)->assertStatus(304);

        Carbon::setTestNow('2026-12-15 10:00:20');
        Inbox::notify((string) $me->id, 'c2', 'reply', 'Two');
        $this->assertCount(2, $this->revalidate($uri, $etag)->assertOk()->json('notifications'));

        $etag = $this->etagOf($uri);
        $this->postJson('/loupe/v1/notifications/read')->assertOk();
        $this->assertNotEmpty($this->revalidate($uri, $etag)->assertOk()->json('notifications.0.readAt'));

        // Someone else's notification does not touch my inbox's ETag.
        $etag = $this->etagOf($uri);
        Inbox::notify('someone-else', 'c3', 'mention', 'Not yours');
        $this->revalidate($uri, $etag)->assertStatus(304);
    }
}
