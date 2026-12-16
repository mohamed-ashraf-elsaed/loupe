<?php

namespace Loupekit\Loupe\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Loupekit\Loupe\Models\Comment;
use Loupekit\Loupe\Tests\TestCase;

/**
 * `GET /v1/comments?since=` sends only the comments changed since the widget's cursor, with the list's total,
 * so a polled list no longer re-sends every comment each time anything (or the minute) changes.
 */
class IncrementalReadsTest extends TestCase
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

    public function test_since_zero_is_the_whole_list_newest_first_with_total_and_cursor(): void
    {
        $this->actingAsAllowed();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->comment('a');
        Carbon::setTestNow('2026-12-15 10:05:00');
        $this->comment('b');

        $page = $this->getJson('/loupe/v1/comments?projectKey=app&since=0')->assertOk()->json();

        $this->assertSame(['b', 'a'], array_column($page['comments'], 'id'));
        $this->assertSame(2, $page['total']);
        $this->assertSame('2026-12-15 10:05:00', $page['cursor']);
    }

    public function test_a_cursor_returns_only_what_changed_since_and_the_full_total(): void
    {
        $this->actingAsAllowed();
        foreach (range(1, 30) as $i) {
            Carbon::setTestNow(Carbon::parse('2026-12-15 08:00:00')->addMinutes($i));
            $this->comment("old-$i");
        }
        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->comment('last');
        Carbon::setTestNow('2026-12-15 10:00:00');
        $cursor = $this->getJson('/loupe/v1/comments?projectKey=app&since=0')->json('cursor');
        $this->assertSame('2026-12-15 09:00:00', $cursor);

        Carbon::setTestNow('2026-12-15 10:10:00');
        $this->comment('new');
        Comment::query()->whereKey('old-3')->first()->update(['status' => 'done']);

        $page = $this->getJson('/loupe/v1/comments?projectKey=app&since='.urlencode($cursor))->assertOk()->json();

        // `last` is re-sent: the cursor reaches back one minute.
        $this->assertEqualsCanonicalizing(['new', 'old-3', 'last'], array_column($page['comments'], 'id'));
        $this->assertSame(32, $page['total']);
        $this->assertSame('2026-12-15 10:10:00', $page['cursor']);
    }

    public function test_the_cursor_reaches_back_a_minute_for_late_commits(): void
    {
        $this->actingAsAllowed();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->comment('a');
        // Written 30 s before the cursor, committed after the read that produced it.
        $this->comment('late', ['updated_at' => '2026-12-15 09:59:30', 'created_at' => '2026-12-15 09:59:30']);
        $this->comment('old', ['updated_at' => '2026-12-15 09:00:00', 'created_at' => '2026-12-15 09:00:00']);

        $ids = array_column($this->getJson('/loupe/v1/comments?projectKey=app&since='.urlencode('2026-12-15 10:00:00'))->json('comments'), 'id');

        $this->assertEqualsCanonicalizing(['a', 'late'], $ids);
    }

    public function test_a_deletion_shows_as_a_total_below_what_the_widget_holds(): void
    {
        $this->actingAsAllowed();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->comment('a');
        $this->comment('b');
        $cursor = $this->getJson('/loupe/v1/comments?projectKey=app&since=0')->json('cursor');
        Carbon::setTestNow('2026-12-15 10:10:00');
        Comment::query()->whereKey('b')->delete();

        $page = $this->getJson('/loupe/v1/comments?projectKey=app&since='.urlencode($cursor))->json();

        // The widget holds a and b; merging gives 2 against a total of 1, so it reads the list in full.
        $this->assertSame(['a'], array_column($page['comments'], 'id'));
        $this->assertSame(1, $page['total']);
    }

    public function test_filters_and_project_scope_apply_to_the_delta(): void
    {
        $this->actingAsAllowed();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->comment('here', ['url' => '/p']);
        $this->comment('there', ['url' => '/q']);
        $this->comment('other-app', ['project_key' => 'other']);

        $page = $this->getJson('/loupe/v1/comments?projectKey=app&url=%2Fp&since=0')->json();

        $this->assertSame(['here'], array_column($page['comments'], 'id'));
        $this->assertSame(1, $page['total']);
    }

    public function test_an_unchanged_delta_is_a_304_that_loads_no_rows(): void
    {
        $this->actingAsAllowed();
        Carbon::setTestNow('2026-12-15 10:00:10');
        $this->comment('a');
        $uri = '/loupe/v1/comments?projectKey=app&since='.urlencode('2026-12-15 10:00:10');
        $etag = (string) $this->getJson($uri)->assertOk()->headers->get('ETag');

        DB::enableQueryLog();
        $this->withHeaders(['If-None-Match' => $etag])->getJson($uri)->assertStatus(304);
        $rows = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_starts_with($q, 'select * from "loupe_comments"'));

        $this->assertSame([], array_values($rows));
    }

    public function test_without_since_the_answer_is_still_the_plain_array(): void
    {
        $this->actingAsAllowed();
        $this->comment('a');

        $this->assertSame(['a'], array_column($this->getJson('/loupe/v1/comments?projectKey=app')->assertOk()->json(), 'id'));
    }

    public function test_a_malformed_since_is_refused_and_authorization_comes_first(): void
    {
        $this->getJson('/loupe/v1/comments?projectKey=app&since=0')->assertUnauthorized();
        $this->actingAs($this->makeUser());
        $this->getJson('/loupe/v1/comments?projectKey=app&since=0')->assertForbidden();

        $this->actingAsAllowed();
        $this->getJson('/loupe/v1/comments?projectKey=app&since=yesterday')->assertStatus(422);
    }
}
