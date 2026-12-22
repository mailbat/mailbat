<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Models\ReusableBlock;
use Livewire\Livewire;

test('the reusable blocks need the view permission, and changing them the update permission', function () {
    $reusableBlock = ReusableBlock::factory()->create(['name' => 'Signature']);

    $this->get(route('reusable-blocks.index'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions());
    $this->get(route('reusable-blocks.index'))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $this->get(route('reusable-blocks.index'))->assertOk()->assertSee('Signature')->assertDontSeeHtml('data-test="new-reusable-block"');
    $this->get(route('reusable-blocks.edit', $reusableBlock))->assertOk()->assertSee(__('content.read_only'));

    Livewire::test('pages::reusable-blocks.editor-page', ['reusableBlock' => $reusableBlock])->set('name', 'Changed')->call('save')->assertForbidden();
    Livewire::test('pages::reusable-blocks.index-page')->call('createBlock')->assertForbidden();

    expect($reusableBlock->fresh()->name)->toBe('Signature');
});

test('a new reusable block starts with a text block, and can be searched and deleted', function () {
    $this->actingAs(superAdmin());
    ReusableBlock::factory()->create(['name' => 'Header']);

    $page = Livewire::test('pages::reusable-blocks.index-page')
        ->set('newBlockName', ' Footer ')
        ->call('createBlock')
        ->assertHasNoErrors();

    $reusableBlock = ReusableBlock::query()->where('name', 'Footer')->sole();
    expect($reusableBlock->blocks)->toHaveCount(1)
        ->and($reusableBlock->blocks[0]['type'])->toBe('text');

    $page->set('search', 'head')->assertSee('Header')->assertDontSee('Footer');

    $page->call('confirmDelete', $reusableBlock->id)->call('deleteBlock');
    expect($reusableBlock->fresh())->toBeNull();
});

test('the editor saves the blocks, and only blocks', function () {
    $this->actingAs(superAdmin());
    $reusableBlock = ReusableBlock::factory()->create();

    Livewire::test('pages::reusable-blocks.editor-page', ['reusableBlock' => $reusableBlock])
        ->call('setFormat', EmailFormat::Markdown->value)
        ->assertSet('format', EmailFormat::Blocks->value)
        ->call('addBlock', 'divider')
        ->set('name', 'Signature with line')
        ->call('save')
        ->assertHasNoErrors();

    $reusableBlock->refresh();
    expect($reusableBlock->name)->toBe('Signature with line')
        ->and(array_column($reusableBlock->blocks, 'type'))->toBe(['text', 'button', 'divider']);
});

test('the editor checks the blocks, and keeps at least one', function () {
    $this->actingAs(superAdmin());
    $reusableBlock = ReusableBlock::factory()->create();

    Livewire::test('pages::reusable-blocks.editor-page', ['reusableBlock' => $reusableBlock])
        ->set('blocks.1.url', 'not a link')
        ->call('save')
        ->assertHasErrors('blocks.1.url')
        ->call('removeBlock', 'b1')
        ->call('removeBlock', 'b2')
        ->call('save')
        ->assertHasErrors('blocks');

    expect($reusableBlock->fresh()->blocks)->toHaveCount(2);
});
