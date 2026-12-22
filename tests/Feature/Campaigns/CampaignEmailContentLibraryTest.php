<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\EmailLayout;
use App\Models\EmailTemplate;
use App\Models\ReusableBlock;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function contentEditorFor(CampaignEmail $email): Testable
{
    return Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email]);
}

test('the email is saved with the chosen layout, and the default again without one', function () {
    $this->actingAs(superAdmin());
    $layout = EmailLayout::factory()->create(['html' => '<html><body>Brand frame {{ content }}</body></html>']);
    $email = CampaignEmail::factory()->create(['format' => EmailFormat::Markdown, 'body' => 'Hello']);

    $editor = contentEditorFor($email)
        ->set('emailLayoutId', $layout->id)
        ->assertSee('Brand frame')
        ->call('save')
        ->assertHasNoErrors();

    expect($email->fresh()->email_layout_id)->toBe($layout->id);

    $editor->set('emailLayoutId', null)->call('save');

    expect($email->fresh()->email_layout_id)->toBeNull();
});

test('a layout that does not exist is not saved', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create();

    contentEditorFor($email)->set('emailLayoutId', 999)->call('save')->assertHasErrors('emailLayoutId');

    expect($email->fresh()->email_layout_id)->toBeNull();
});

test('a template is loaded into the editor, its blocks with new ids, and saved only with the email', function () {
    $this->actingAs(superAdmin());
    $layout = EmailLayout::factory()->create();
    $template = EmailTemplate::factory()->create(['name' => 'Promo', 'subject' => 'Big sale', 'email_layout_id' => $layout->id]);
    $email = CampaignEmail::factory()->create(['subject' => 'Old', 'format' => EmailFormat::Markdown, 'body' => 'Old text']);

    $editor = contentEditorFor($email)
        ->set('templateToLoad', $template->id)
        ->call('loadTemplate')
        ->assertSet('subject', 'Big sale')
        ->assertSet('format', EmailFormat::Blocks->value)
        ->assertSet('emailLayoutId', $layout->id)
        ->assertSee(__('campaigns.editor.unsaved'));

    $loadedBlocks = $editor->get('blocks');
    expect(array_column($loadedBlocks, 'text'))->toBe(array_column($template->blocks, 'text'))
        ->and(array_intersect(array_column($loadedBlocks, 'id'), array_column($template->blocks, 'id')))->toBe([])
        ->and($email->fresh()->body)->toBe('Old text');

    $editor->call('save')->assertHasNoErrors();

    expect($email->fresh())
        ->subject->toBe('Big sale')
        ->format->toBe(EmailFormat::Blocks)
        ->email_layout_id->toBe($layout->id);
});

test('a template without a subject keeps the subject of the email', function () {
    $this->actingAs(superAdmin());
    $template = EmailTemplate::factory()->create(['subject' => null]);
    $email = CampaignEmail::factory()->create(['subject' => 'Mine']);

    contentEditorFor($email)->set('templateToLoad', $template->id)->call('loadTemplate')->assertSet('subject', 'Mine');
});

test('a sent email cannot load a template, but can be saved as one', function () {
    $this->actingAs(superAdmin());
    $template = EmailTemplate::factory()->create();
    $campaign = Campaign::factory()->create(['type' => 'broadcast', 'status' => 'active']);
    $email = CampaignEmail::factory()->for($campaign)->create(['subject' => 'Sent one', 'dispatched_at' => now(), 'body' => 'Sent text']);

    contentEditorFor($email)
        ->set('templateToLoad', $template->id)
        ->call('loadTemplate')
        ->assertSet('body', 'Sent text')
        ->call('openSaveTemplateDialog')
        ->assertSet('templateName', 'Sent one')
        ->set('templateName', 'From the sent one')
        ->call('saveAsTemplate')
        ->assertHasNoErrors();

    expect(EmailTemplate::query()->where('name', 'From the sent one')->sole())
        ->subject->toBe('Sent one')
        ->body->toBe('Sent text');
});

test('the email is saved as a template as it is in the editor', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->blocks()->create(['subject' => 'Welcome']);

    contentEditorFor($email)
        ->set('blocks.0.text', ' Changed heading ')
        ->call('openSaveTemplateDialog')
        ->set('templateName', ' Welcome template ')
        ->call('saveAsTemplate')
        ->assertHasNoErrors();

    $template = EmailTemplate::query()->sole();
    expect($template)
        ->name->toBe('Welcome template')
        ->format->toBe(EmailFormat::Blocks)
        ->user_id->toBe(auth()->id())
        ->and($template->blocks[0]['text'])->toBe('Changed heading')
        ->and($email->fresh()->blocks[0]['text'])->toBe('Welcome!');
});

test('saving as a template needs a name, content and the update permission', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => EmailFormat::Markdown, 'body' => '']);

    contentEditorFor($email)
        ->set('templateName', 'Empty')
        ->call('saveAsTemplate')
        ->assertHasErrors('body')
        ->set('body', 'Text')
        ->set('templateName', '')
        ->call('saveAsTemplate')
        ->assertHasErrors('templateName');

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    contentEditorFor($email)->set('templateName', 'Mine')->call('saveAsTemplate')->assertForbidden();

    expect(EmailTemplate::query()->exists())->toBeFalse();
});

test('a reusable block is put into the blocks with new ids, by a click or a drop', function () {
    $this->actingAs(superAdmin());
    $reusableBlock = ReusableBlock::factory()->create();
    $email = CampaignEmail::factory()->blocks()->create();

    $editor = contentEditorFor($email)
        ->assertSee($reusableBlock->name)
        ->call('insertReusableBlock', $reusableBlock->id)
        ->call('sortBlock', 'reusable:'.$reusableBlock->id, 0);

    $blocks = $editor->get('blocks');
    expect(array_column($blocks, 'type'))->toBe(['text', 'button', 'heading', 'text', 'button', 'text', 'button'])
        ->and(array_unique(array_column($blocks, 'id')))->toHaveCount(7);
});

test('a reusable block is not put into a written email', function () {
    $this->actingAs(superAdmin());
    $reusableBlock = ReusableBlock::factory()->create();
    $email = CampaignEmail::factory()->create(['format' => EmailFormat::Markdown]);

    contentEditorFor($email)->call('insertReusableBlock', $reusableBlock->id)->assertSet('blocks', []);
});

test('a block, or every block, is saved as a reusable block', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->blocks()->create();

    $editor = contentEditorFor($email)
        ->call('openReusableBlockDialog', 'b3')
        ->set('reusableBlockName', 'Shop button')
        ->call('saveAsReusableBlock')
        ->assertHasNoErrors()
        ->call('openReusableBlockDialog')
        ->set('reusableBlockName', 'Whole welcome')
        ->call('saveAsReusableBlock')
        ->assertHasNoErrors();

    expect(ReusableBlock::query()->where('name', 'Shop button')->sole()->blocks)->toBe([$email->blocks[2]])
        ->and(ReusableBlock::query()->where('name', 'Whole welcome')->sole()->blocks)->toBe($email->blocks);

    $editor->call('openReusableBlockDialog', 'b3')
        ->set('blocks.2.url', 'not a link')
        ->set('reusableBlockName', 'Broken')
        ->call('saveAsReusableBlock')
        ->assertHasErrors('blocks.2.url');

    expect(ReusableBlock::query()->where('name', 'Broken')->exists())->toBeFalse();
});

test('a new email of the sequence starts from a template', function () {
    $this->actingAs(superAdmin());
    $layout = EmailLayout::factory()->create();
    $template = EmailTemplate::factory()->create(['subject' => 'From the template', 'email_layout_id' => $layout->id]);
    $campaign = Campaign::factory()->create();

    Livewire::test('pages::campaigns.sequence-page', ['campaign' => $campaign])
        ->call('openEmailDialog')
        ->set('newEmailTemplateId', $template->id)
        ->assertSet('subject', 'From the template')
        ->set('subject', 'My own subject')
        ->call('saveEmail')
        ->assertHasNoErrors();

    expect($campaign->emails()->sole())
        ->subject->toBe('My own subject')
        ->format->toBe(EmailFormat::Blocks)
        ->email_layout_id->toBe($layout->id)
        ->hasContent()->toBeTrue();
});

test('a duplicated campaign keeps the layouts of its emails', function () {
    $layout = EmailLayout::factory()->create();
    $email = CampaignEmail::factory()->create(['email_layout_id' => $layout->id]);

    expect($email->campaign->duplicate()->emails()->sole()->email_layout_id)->toBe($layout->id);
});
