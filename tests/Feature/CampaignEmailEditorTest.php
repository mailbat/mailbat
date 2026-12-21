<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function editorFor(CampaignEmail $email): Testable
{
    return Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email]);
}

test('the editor opens for the emails of the campaign with a preview', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['subject' => 'Welcome', 'body' => '# Hello there']);

    $this->get(route('campaigns.emails.edit', [$email->campaign, $email]))
        ->assertOk()
        ->assertSee('Welcome')
        ->assertSee('Hello there</h1>');

    $otherCampaign = Campaign::factory()->create();
    $this->get(route('campaigns.emails.edit', [$otherCampaign, $email]))->assertNotFound();
});

test('the editor needs the view permission, and only shows the content without the update permission', function () {
    $email = CampaignEmail::factory()->create();

    $this->actingAs(userWithPermissions())->get(route('campaigns.emails.edit', [$email->campaign, $email]))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::CampaignsView));

    editorFor($email)
        ->assertSee(__('campaigns.editor.read_only'))
        ->set('body', 'Changed')
        ->call('save')
        ->assertForbidden();

    expect($email->fresh()->body)->not->toBe('Changed');
});

test('a written email is saved with its format, and the preview follows the editor', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['subject' => 'Old', 'body' => 'Old text']);

    editorFor($email)
        ->call('setFormat', EmailFormat::Html->value)
        ->set('subject', ' New subject ')
        ->set('body', '<p>Fresh <strong>content</strong></p>')
        ->assertSee(__('campaigns.editor.unsaved'))
        ->assertSee('content</strong>')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee(__('campaigns.editor.unsaved'));

    $email->refresh();

    expect($email->subject)->toBe('New subject')
        ->and($email->format)->toBe(EmailFormat::Html)
        ->and($email->body)->toBe('<p>Fresh <strong>content</strong></p>');
});

test('blocks can be added from the palette, moved, copied and removed', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    $component = editorFor($email)
        ->call('addBlock', 'heading')
        ->call('sortBlock', 'new:button', 0)
        ->call('addBlock', 'not-a-block');

    expect(array_column($component->get('blocks'), 'type'))->toBe(['button', 'heading']);

    $headingId = $component->get('blocks')[1]['id'];

    $component->call('sortBlock', $headingId, 0)
        ->call('duplicateBlock', $headingId)
        ->call('moveBlock', $component->get('blocks')[2]['id'], -1);

    expect(array_column($component->get('blocks'), 'type'))->toBe(['heading', 'button', 'heading']);

    $component->call('removeBlock', $headingId);

    expect(array_column($component->get('blocks'), 'type'))->toBe(['button', 'heading']);
});

test('the blocks are validated and saved with only their own settings', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    editorFor($email)
        ->call('save')
        ->assertHasErrors(['blocks' => 'required'])
        ->call('addBlock', 'button')
        ->set('blocks.0.url', 'javascript:alert(1)')
        ->set('blocks.0.label', '')
        ->call('save')
        ->assertHasErrors(['blocks.0.url', 'blocks.0.label' => 'required'])
        ->set('blocks.0.url', 'https://example.com')
        ->set('blocks.0.label', ' Buy ')
        ->set('blocks.0.onclick', 'evil()')
        ->call('addBlock', 'spacer')
        ->set('blocks.1.height', '40')
        ->call('save')
        ->assertHasNoErrors();

    $blocks = $email->fresh()->blocks;

    expect($blocks[0])->toMatchArray(['type' => 'button', 'label' => 'Buy', 'url' => 'https://example.com', 'align' => 'center'])
        ->and($blocks[0])->not->toHaveKey('onclick')
        ->and($blocks[1]['height'])->toBe(40);
});

test('a block of an unknown type is refused', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->blocks()->create();

    editorFor($email)
        ->set('blocks.0.type', 'script')
        ->call('save')
        ->assertHasErrors(['blocks.0.type']);
});

test('switching to the block editor starts it from the written text', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'markdown', 'body' => 'Hello **world**']);

    $component = editorFor($email)->call('setFormat', EmailFormat::Blocks->value);

    expect($component->get('blocks'))->toHaveCount(1)
        ->and($component->get('blocks')[0])->toMatchArray(['type' => 'text', 'text' => 'Hello **world**']);

    // The written text is kept, so switching back loses nothing.
    $component->call('setFormat', EmailFormat::Markdown->value)->assertSet('body', 'Hello **world**');
});

test('a sent broadcast email cannot be changed in the editor', function () {
    $this->actingAs(superAdmin());
    $campaign = Campaign::factory()->create(['type' => 'broadcast', 'status' => 'active', 'started_at' => now()]);
    $email = CampaignEmail::factory()->for($campaign)->create(['body' => 'Sent text', 'dispatched_at' => now()]);

    editorFor($email)
        ->assertSee(__('campaigns.editor.sent_locked'))
        ->assertDontSeeHtml('wire:click="save"')
        ->set('body', 'Changed')
        ->call('save');

    expect($email->fresh()->body)->toBe('Sent text');
});
