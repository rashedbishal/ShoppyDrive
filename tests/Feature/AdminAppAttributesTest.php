<?php

declare(strict_types=1);

/*
 * DISC-120: the native CMS app reads the Attributes page and adds, renames
 * and deletes attributes and adds, edits, deletes and reorders their values
 * through the CMS's own controllers, AttributeRequest/AttributeValueRequest
 * rules and attributes permissions — anything products use stays
 * undeletable.
 */

use App\Enums\AttributeType;
use App\Models\Admin;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appAttributeHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appColorAttribute(): Attribute
{
    return Attribute::firstOrCreate(['name' => 'Color'], ['type' => AttributeType::COLOR]);
}

test('the app can read the attributes page with each attribute\'s values', function () {
    $color = appColorAttribute();
    AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Teal', 'color_hex' => '#008080', 'sort_order' => 0]);

    $this->get(route('admin.attributes.index'), appAttributeHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('component', 'admin/attributes/index')
        ->assertJsonFragment(['value' => 'Teal', 'color_hex' => '#008080']);
});

test('adding, renaming and deleting an attribute works from the app', function () {
    $headers = appAttributeHeaders(createMotherAdmin());

    $this->post(route('admin.attributes.store'), ['name' => 'Pack', 'has_images' => 0], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Attribute added.');
    $pack = Attribute::where('name', 'Pack')->firstOrFail();
    expect($pack->type)->toBe(AttributeType::SELECT);

    $this->put(route('admin.attributes.update', $pack), ['name' => 'Set', 'has_images' => 1], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Attribute updated.');
    expect($pack->fresh()->name)->toBe('Set')
        ->and($pack->fresh()->has_images)->toBeTrue();

    $this->delete(route('admin.attributes.destroy', $pack), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Attribute deleted.');
    expect(Attribute::whereKey($pack->id)->exists())->toBeFalse();
});

test('adding, editing, reordering and deleting values works from the app', function () {
    $headers = appAttributeHeaders(createMotherAdmin());
    $color = appColorAttribute();

    $this->post(route('admin.attribute-values.store'), ['attribute_id' => $color->id, 'value' => 'Coral', 'color_hex' => '#FF7F50', 'sort_order' => 0], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Value added.');
    $this->post(route('admin.attribute-values.store'), ['attribute_id' => $color->id, 'value' => 'Navy', 'color_hex' => '#000080', 'sort_order' => 1], $headers)->assertOk();
    [$coral, $navy] = [AttributeValue::where('value', 'Coral')->firstOrFail(), AttributeValue::where('value', 'Navy')->firstOrFail()];

    $this->put(route('admin.attribute-values.update', $coral), ['value' => 'Salmon', 'color_hex' => '#FA8072'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Value updated.');
    expect($coral->fresh()->value)->toBe('Salmon');

    $this->post(route('admin.attribute-values.reorder'), ['ids' => [$navy->id, $coral->id]], $headers)->assertOk();
    expect($navy->fresh()->sort_order)->toBe(0)
        ->and($coral->fresh()->sort_order)->toBe(1);

    $this->delete(route('admin.attribute-values.destroy', $navy), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Value deleted.');
    expect(AttributeValue::whereKey($navy->id)->exists())->toBeFalse();
});

test('the CMS attribute rules still refuse bad input from the app', function () {
    $headers = appAttributeHeaders(createMotherAdmin());
    $color = appColorAttribute();
    AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Red', 'color_hex' => '#FF0000']);

    $this->post(route('admin.attributes.store'), ['name' => 'color', 'has_images' => 0], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->post(route('admin.attribute-values.store'), ['attribute_id' => $color->id, 'value' => 'Red', 'color_hex' => 'red'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['value', 'color_hex']);
});

test('an attribute or value products use cannot be deleted from the app, and the value lists its products', function () {
    $headers = appAttributeHeaders(createMotherAdmin());
    $color = appColorAttribute();
    $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Red', 'color_hex' => '#FF0000']);
    $product = Product::factory()->create(['name' => 'Red Mug']);
    $red->products()->attach($product);

    $this->delete(route('admin.attribute-values.destroy', $red), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.type', 'error')
        ->assertJsonPath('flash.toast.products.0.name', 'Red Mug');

    $this->delete(route('admin.attributes.destroy', $color), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.type', 'error');

    expect(AttributeValue::whereKey($red->id)->exists())->toBeTrue()
        ->and(Attribute::whereKey($color->id)->exists())->toBeTrue();
});

test('the attributes permission still decides who may change attributes from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['attributes' => ['view']]]);
    $color = appColorAttribute();
    $headers = appAttributeHeaders($viewer);
    $attributes = Attribute::count();

    $this->get(route('admin.attributes.index'), $headers)->assertOk();
    $this->post(route('admin.attributes.store'), ['name' => 'Pack', 'has_images' => 0], $headers)->assertForbidden();
    $this->post(route('admin.attribute-values.store'), ['attribute_id' => $color->id, 'value' => 'Lime', 'color_hex' => '#00FF00'], $headers)->assertForbidden();
    $this->delete(route('admin.attributes.destroy', $color), [], $headers)->assertForbidden();

    expect(Attribute::count())->toBe($attributes)
        ->and(AttributeValue::where('value', 'Lime')->exists())->toBeFalse();
});
