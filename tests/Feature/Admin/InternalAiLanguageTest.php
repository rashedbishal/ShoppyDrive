<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\Setting;
use App\Services\InternalAi\InternalAiUnknownLog;
use App\Services\InternalAi\InternalAiVocabulary;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Storage::fake('local');
});

test('the owner reviews unanswered messages and saves wording', function () {
    app(InternalAiUnknownLog::class)->record('zz what', 'en', 'not_understood');
    actingAs(createMotherAdmin(), 'admin');

    $this->get(route('admin.settings.ai-assistant.language.index'))
        ->assertInertia(fn ($page) => $page->component('admin/settings/internal-ai-language')->has('unknown', 1));

    $this->post(route('admin.settings.ai-assistant.language.update'), [
        'synonyms' => "Timepiece = watch\n\n হাতের ঘড়ি = ঘড়ি",
        'examples' => 'pathate koto = shipping',
        'replies' => ['greeting' => ['en' => 'Welcome!', 'bn' => '']],
    ])->assertSessionHasNoErrors();

    $saved = app(InternalAiVocabulary::class)->all();
    expect($saved['synonyms'])->toHaveKey('timepiece', 'watch')
        ->and($saved['examples'])->toBe(['pathate koto' => 'shipping'])
        ->and($saved['replies']['greeting'])->toBe(['en' => 'Welcome!']);

    $this->post(route('admin.settings.ai-assistant.language.clear-unknown'));
    expect(app(InternalAiUnknownLog::class)->entries())->toBe([]);
});

test('wording that would change actions, refusals or confirmations is rejected', function (string $field, string $line) {
    actingAs(createMotherAdmin(), 'admin');

    $this->post(route('admin.settings.ai-assistant.language.update'), [$field => $line])->assertSessionHasErrors($field);

    expect(Setting::where('key', InternalAiVocabulary::SETTING_KEY)->exists())->toBeFalse();
})->with([
    ['synonyms', 'na = yes'], ['synonyms', 'hmm = হ্যাঁ'], ['synonyms', 'dhukao = add'], ['corrections', 'cancle = cancel'],
    ['examples', 'jhuri te = cart'], ['examples', 'sob muche = cancel_order'], ['synonyms', 'just words'], ['synonyms', '<b> = watch'],
]);

test('an admin without the permission can neither see nor change it', function () {
    actingAs(Admin::create([
        'name' => 'Staff', 'email' => 'ai-viewer@example.com', 'password' => bcrypt('password'),
        'permissions' => [],
    ]), 'admin');

    $this->get(route('admin.settings.ai-assistant.language.index'))->assertForbidden();
    $this->post(route('admin.settings.ai-assistant.language.update'), [])->assertForbidden();
    $this->post(route('admin.settings.ai-assistant.language.clear-unknown'))->assertForbidden();
    $this->postJson(route('admin.settings.ai-assistant.language.preview'), ['message' => 'hello'])->assertForbidden();
    $this->post(route('admin.settings.ai-assistant.language.dismiss', str_repeat('a', 40)))->assertForbidden();
});
