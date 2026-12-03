<?php

declare(strict_types=1);

/*
 * DISC-121: the native CMS app reads the Search Keywords page and adds,
 * edits, deletes, bulk-updates and reorders keywords through the CMS's own
 * PopularKeywordController and search_keywords permissions.
 */

use App\Models\Admin;
use App\Models\PopularKeyword;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appKeywordHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app can read the search keywords page', function () {
    PopularKeyword::create(['keyword' => 'saree', 'sort_order' => 1, 'is_active' => true]);

    $this->get(route('admin.popular-keywords.index'), appKeywordHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.keywords.0.keyword', 'saree');
});

test('adding, editing and deleting a keyword works from the app', function () {
    $headers = appKeywordHeaders(createMotherAdmin());

    $this->post(route('admin.popular-keywords.store'), ['keyword' => '  panjabi '], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Keyword added.');
    $keyword = PopularKeyword::firstOrFail();
    expect($keyword->keyword)->toBe('panjabi');

    $this->put(route('admin.popular-keywords.update', $keyword), ['keyword' => 'eid panjabi', 'sort_order' => 4, 'is_active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Keyword updated.');
    expect($keyword->fresh()->keyword)->toBe('eid panjabi')
        ->and($keyword->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.popular-keywords.destroy', $keyword), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Keyword deleted.');
    expect(PopularKeyword::count())->toBe(0);
});

test('reordering and bulk actions work from the app, and the CMS rules still apply', function () {
    $headers = appKeywordHeaders(createMotherAdmin());
    $first = PopularKeyword::create(['keyword' => 'shoes', 'sort_order' => 1, 'is_active' => true]);
    $second = PopularKeyword::create(['keyword' => 'bags', 'sort_order' => 2, 'is_active' => true]);

    $this->post(route('admin.popular-keywords.store'), ['keyword' => str_repeat('a', 61)], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['keyword']);

    $this->post(route('admin.popular-keywords.reorder'), ['ids' => [$second->id, $first->id]], $headers)->assertOk();
    expect($second->fresh()->sort_order)->toBe(1)
        ->and($first->fresh()->sort_order)->toBe(2);

    $this->patch(route('admin.popular-keywords.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 keyword(s) deactivated.');

    $this->delete(route('admin.popular-keywords.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 keyword(s) deleted.');
    expect(PopularKeyword::count())->toBe(0);
});

test('the search keywords permission still decides who may change keywords from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['search_keywords' => ['view']]]);
    $keyword = PopularKeyword::create(['keyword' => 'shoes', 'sort_order' => 1, 'is_active' => true]);
    $headers = appKeywordHeaders($viewer);

    $this->get(route('admin.popular-keywords.index'), $headers)->assertOk();
    $this->post(route('admin.popular-keywords.store'), ['keyword' => 'bags'], $headers)->assertForbidden();
    $this->delete(route('admin.popular-keywords.destroy', $keyword), [], $headers)->assertForbidden();
    $this->post(route('admin.popular-keywords.reorder'), ['ids' => [$keyword->id]], $headers)->assertForbidden();

    expect(PopularKeyword::count())->toBe(1);
});
