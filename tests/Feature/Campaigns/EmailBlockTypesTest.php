<?php

use App\Enums\EmailBlockType;
use App\Enums\SegmentField;
use App\Enums\SegmentOperator;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\EmailImage;
use App\Models\Segment;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public', ['url' => config('app.url').'/storage']);
});

function blockEditorFor(CampaignEmail $email): Testable
{
    return Livewire::test('pages::campaigns.email-editor-page', ['campaign' => $email->campaign, 'email' => $email]);
}

/**
 * The email as it is sent to a new recipient with the given address.
 */
function renderedFor(CampaignEmail $email, string $address): string
{
    $recipient = CampaignRecipient::factory()->for($email->campaign)->for(Subscriber::factory()->state(['email' => $address]))->create();

    return (new CampaignMail($email, $recipient))->render();
}

function vipSegment(): Segment
{
    return Segment::factory()->create([
        'name' => 'VIP',
        'conditions' => [['field' => SegmentField::Email->value, 'operator' => SegmentOperator::Contains->value, 'value' => '@vip.']],
    ]);
}

test('a columns block is saved with its columns and shows as many of them as chosen, stacked on phones', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    blockEditorFor($email)
        ->call('addBlock', 'columns')
        ->set('blocks.0.count', '3')
        ->set('blocks.0.cells.0.text', ' **First** column ')
        ->set('blocks.0.cells.1.src', 'not an address')
        ->call('save')
        ->assertHasErrors(['blocks.0.cells.1.src'])
        ->set('blocks.0.cells.1.src', 'https://example.com/product.png')
        ->set('blocks.0.cells.1.evil', 'x')
        ->set('blocks.0.cells.2.text', 'Third column')
        ->call('save')
        ->assertHasNoErrors();

    $block = $email->fresh()->blocks[0];
    expect($block['count'])->toBe(3)
        ->and($block['cells'][0]['text'])->toBe('**First** column')
        ->and($block['cells'][1])->toBe(['text' => __('campaigns.blocks.defaults.text'), 'src' => 'https://example.com/product.png', 'alt' => '', 'url' => ''])
        ->and($block)->not->toHaveKey('show_to');

    $html = CampaignMail::preview($email->fresh())->render();
    expect(substr_count($html, 'class="email-column"'))->toBe(3)
        ->and($html)->toContain('>First</strong> column')
        ->toContain('src="https://example.com/product.png"')
        ->toContain('.email-column { display: block !important; width: 100% !important;');

    $email->update(['blocks' => [[...$block, 'count' => 2]]]);
    expect(substr_count(CampaignMail::preview($email->fresh())->render(), 'class="email-column"'))->toBe(2)
        ->and(CampaignMail::preview($email->fresh())->render())->not->toContain('Third column');
});

test('an image of the library can be picked for a column', function () {
    $this->actingAs(superAdmin());
    $image = EmailImage::factory()->create(['name' => 'Product']);
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    blockEditorFor($email)
        ->call('addBlock', 'columns')
        ->call('openImageLibrary', 'unknown', 1)
        ->assertSet('pickingImageFor', null)
        ->tap(fn ($component) => $component->call('openImageLibrary', $component->get('blocks.0.id'), 1))
        ->call('pickImage', $image->id)
        ->assertSet('blocks.0.cells.1.src', $image->url())
        ->assertSet('blocks.0.cells.1.alt', 'Product')
        ->assertSet('blocks.0.cells.0.src', '');
});

test('a social block shows the icons of the profiles filled in', function () {
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    blockEditorFor($email)
        ->call('addBlock', 'social')
        ->set('blocks.0.facebook', 'javascript:alert(1)')
        ->call('save')
        ->assertHasErrors(['blocks.0.facebook'])
        ->set('blocks.0.facebook', 'https://facebook.com/mailbat')
        ->set('blocks.0.youtube', 'https://youtube.com/@mailbat')
        ->call('save')
        ->assertHasNoErrors();

    $html = CampaignMail::preview($email->fresh())->render();

    expect($html)->toContain('src="'.url('images/social/facebook.png').'"')
        ->toContain('src="'.url('images/social/youtube.png').'"')
        ->not->toContain('images/social/instagram.png');

    foreach (EmailBlockType::SOCIAL_NETWORKS as $network) {
        expect(public_path("images/social/$network.png"))->toBeFile();
    }
});

test('a video block gets the thumbnail of a YouTube or Vimeo video and links it to the video', function () {
    Http::fake(['vimeo.com/api/oembed.json*' => Http::response(['thumbnail_url' => 'https://i.vimeocdn.com/video/123-d_640'])]);
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    $editor = blockEditorFor($email)
        ->call('addBlock', 'video')
        ->call('save')
        ->assertHasErrors(['blocks.0.url' => 'required', 'blocks.0.src' => 'required'])
        ->set('blocks.0.url', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10')
        ->assertSet('blocks.0.src', 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg')
        ->set('blocks.0.url', 'https://vimeo.com/123')
        ->assertSet('blocks.0.src', 'https://i.vimeocdn.com/video/123-d_640')
        ->call('save')
        ->assertHasNoErrors();

    expect(CampaignMail::preview($email->fresh())->render())
        ->toContain('<img src="https://i.vimeocdn.com/video/123-d_640" alt="'.__('campaigns.blocks.video_alt').'"');

    // A picture chosen by hand stays when the address changes.
    $editor->set('blocks.0.src', 'https://example.com/own.jpg')
        ->set('blocks.0.url', 'https://youtu.be/dQw4w9WgXcQ')
        ->assertSet('blocks.0.src', 'https://example.com/own.jpg');
});

test('the thumbnail of a video gets a play button and goes into the image library', function () {
    $thumbnail = imagecreatetruecolor(480, 360);
    ob_start();
    imagejpeg($thumbnail);
    $jpeg = (string) ob_get_clean();
    Http::fake(['i.ytimg.com/*' => Http::sequence()->push($jpeg, 200, ['Content-Type' => 'image/jpeg'])->push('', 404)]);
    $this->actingAs(superAdmin());
    $email = CampaignEmail::factory()->create(['format' => 'blocks', 'body' => '', 'blocks' => null]);

    $editor = blockEditorFor($email)
        ->call('addBlock', 'video')
        ->set('blocks.0.url', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ');

    $editor->call('addPlayButton', $editor->get('blocks.0.id'))->assertHasNoErrors();

    $image = EmailImage::sole();
    expect($image->width)->toBe(480)
        ->and($editor->get('blocks.0.src'))->toBe($image->url());
    Storage::disk('public')->assertExists($image->path);

    // The middle of the picture is now the white triangle of the button.
    $stored = imagecreatefromstring((string) Storage::disk('public')->get($image->path));
    expect(imagecolorat($stored, 240, 180) & 0xFF)->toBeGreaterThan(200);

    $editor->call('addPlayButton', $editor->get('blocks.0.id'))
        ->assertHasErrors(['blocks.0.src']);
    expect(EmailImage::count())->toBe(1);
});

test('a block for a segment is shown only to its members, and one outside it only to the others', function () {
    $segment = vipSegment();
    $email = CampaignEmail::factory()->blocks([
        ['id' => 'b1', 'type' => 'text', 'text' => 'For everyone', 'align' => 'left'],
        ['id' => 'b2', 'type' => 'text', 'text' => 'VIP offer', 'align' => 'left', 'show_to' => 'segment', 'segment_id' => $segment->id],
        ['id' => 'b3', 'type' => 'text', 'text' => 'Become a VIP', 'align' => 'left', 'show_to' => 'not_segment', 'segment_id' => $segment->id],
    ])->create();

    expect(renderedFor($email, 'anna@vip.test'))->toContain('For everyone')->toContain('VIP offer')->not->toContain('Become a VIP')
        ->and(renderedFor($email, 'bob@example.com'))->toContain('For everyone')->not->toContain('VIP offer')->toContain('Become a VIP')
        ->and(CampaignMail::preview($email)->render())->toContain('VIP offer')->toContain('Become a VIP')
        ->and(CampaignMail::forArchive($email)->render())->toContain('For everyone')->not->toContain('VIP offer')->not->toContain('Become a VIP');

    $segment->delete();

    expect(renderedFor($email->fresh(), 'carol@vip.test'))->toContain('For everyone')->not->toContain('VIP offer')->not->toContain('Become a VIP');
});

test('the audience of a block is chosen in the editor, and a segment is needed for it', function () {
    $this->actingAs(superAdmin());
    $segment = vipSegment();
    $email = CampaignEmail::factory()->blocks()->create();

    blockEditorFor($email)
        ->assertDontSeeHtml('data-test="block-audience"')
        ->set('blocks.1.show_to', 'segment')
        ->call('save')
        ->assertHasErrors(['blocks.1.segment_id' => 'required'])
        ->set('blocks.1.segment_id', '999')
        ->call('save')
        ->assertHasErrors(['blocks.1.segment_id'])
        ->set('blocks.1.segment_id', (string) $segment->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="block-audience"')
        ->assertSee(__('campaigns.blocks.audience_badges.segment', ['segment' => 'VIP']));

    expect($email->fresh()->blocks[1])->toMatchArray(['show_to' => 'segment', 'segment_id' => $segment->id])
        ->and($email->fresh()->blocks[0])->not->toHaveKey('show_to');
});
