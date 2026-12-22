<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Mail\StarterTemplates;
use App\Models\EmailLayout;
use App\Models\EmailTemplate;
use Livewire\Livewire;

test('the library needs the view permission, and changing it the update permission', function () {
    $template = EmailTemplate::factory()->create(['name' => 'Monthly news']);

    $this->get(route('email-templates.index'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions());
    $this->get(route('email-templates.index'))->assertForbidden();
    $this->get(route('email-templates.edit', $template))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    $this->get(route('email-templates.index'))->assertOk()->assertSee('Monthly news')->assertDontSeeHtml('data-test="new-template"');
    $this->get(route('email-templates.edit', $template))->assertOk()->assertSee(__('content.read_only'));

    Livewire::test('pages::email-templates.index-page')->call('deleteTemplate')->assertForbidden();
    Livewire::test('pages::email-templates.editor-page', ['emailTemplate' => $template])->set('name', 'Changed')->call('save')->assertForbidden();

    expect($template->fresh()->name)->toBe('Monthly news');
});

test('the library lists the own templates by name, searchable, and the starter templates', function () {
    $this->actingAs(userWithPermissions(Permission::CampaignsView));
    EmailTemplate::factory()->create(['name' => 'Spring sale', 'description' => 'Seasonal offer']);
    EmailTemplate::factory()->create(['name' => 'Autumn news', 'description' => 'Newsletter']);

    Livewire::test('pages::email-templates.index-page')
        ->assertSeeInOrder(['Autumn news', 'Spring sale', __('content.starters.welcome.name')])
        ->set('search', 'seasonal')
        ->assertSee('Spring sale')
        ->assertDontSee('Autumn news');
});

test('a new template is created empty in the chosen format and opened in the editor', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::email-templates.index-page')
        ->call('openCreateDialog')
        ->set('newTemplateName', ' Promo ')
        ->set('newTemplateFormat', EmailFormat::Markdown->value)
        ->call('createTemplate')
        ->assertHasNoErrors();

    $template = EmailTemplate::query()->sole();
    expect($template)
        ->name->toBe('Promo')
        ->format->toBe(EmailFormat::Markdown)
        ->user_id->toBe(auth()->id());
});

test('a new template needs a name', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::email-templates.index-page')
        ->set('newTemplateName', ' ')
        ->call('createTemplate')
        ->assertHasErrors('newTemplateName');

    expect(EmailTemplate::query()->exists())->toBeFalse();
});

test('using a starter template copies it into the library', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::email-templates.index-page')
        ->call('useStarterTemplate', 'newsletter')
        ->assertRedirect();

    $template = EmailTemplate::query()->sole();
    expect($template)
        ->name->toBe(__('content.starters.newsletter.name'))
        ->format->toBe(EmailFormat::Blocks)
        ->blocks->toBe(StarterTemplates::find('newsletter')->blocks);

    Livewire::test('pages::email-templates.index-page')->call('useStarterTemplate', 'unknown');
    expect(EmailTemplate::query()->count())->toBe(1);
});

test('a template can be duplicated and deleted', function () {
    $this->actingAs(superAdmin());
    $template = EmailTemplate::factory()->create(['name' => 'Promo']);

    $page = Livewire::test('pages::email-templates.index-page')->call('duplicateTemplate', $template->id);

    $copy = EmailTemplate::query()->whereKeyNot($template->id)->sole();
    expect($copy)
        ->name->toBe(__('content.templates.copy_name', ['name' => 'Promo']))
        ->blocks->toBe($template->blocks)
        ->uuid->not->toBe($template->uuid);

    $page->call('confirmDelete', $template->id)
        ->assertSee(__('content.templates.delete_message', ['name' => 'Promo']))
        ->call('deleteTemplate');

    expect($template->fresh())->toBeNull()->and($copy->fresh())->not->toBeNull();
});

test('the editor saves the template with its subject, layout and content', function () {
    $this->actingAs(superAdmin());
    $layout = EmailLayout::factory()->create();
    $template = EmailTemplate::factory()->markdown('Old')->create();

    Livewire::test('pages::email-templates.editor-page', ['emailTemplate' => $template])
        ->set('name', ' Welcome ')
        ->set('description', '')
        ->set('subject', 'Hello {{ first_name }}')
        ->set('emailLayoutId', $layout->id)
        ->set('body', '# Fresh content')
        ->assertSee(__('campaigns.editor.unsaved'))
        ->assertSee('Fresh content</h1>')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee(__('campaigns.editor.unsaved'));

    expect($template->fresh())
        ->name->toBe('Welcome')
        ->description->toBeNull()
        ->subject->toBe('Hello {{ first_name }}')
        ->email_layout_id->toBe($layout->id)
        ->body->toBe('# Fresh content');
});

test('the editor keeps no subject when it is left empty, and checks the content', function () {
    $this->actingAs(superAdmin());
    $template = EmailTemplate::factory()->create();

    $editor = Livewire::test('pages::email-templates.editor-page', ['emailTemplate' => $template])
        ->set('subject', ' ')
        ->call('save')
        ->assertHasNoErrors();

    expect($template->fresh()->subject)->toBeNull();

    $editor->set('blocks.0.text', '')->call('save')->assertHasErrors('blocks.0.text');
});
