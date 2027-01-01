{{-- The blocks of a drag and drop email, inside the mail theme. Rendered on its own and put into the Markdown mail
     template, so it must not contain empty lines (they would end the HTML block of the Markdown parser). --}}
@php($stacksColumns = false)
<div class="email-blocks">
@foreach ($blocks as $block)
@switch ($block['type'])
@case (\App\Enums\EmailBlockType::Heading)
@if ((int) $block['level'] === 2)
<h2 style="text-align: {{ $block['align'] }};">{{ $block['text'] }}</h2>
@else
<h1 style="text-align: {{ $block['align'] }};">{{ $block['text'] }}</h1>
@endif
@break
@case (\App\Enums\EmailBlockType::Text)
<div style="text-align: {{ $block['align'] }};">{!! \Illuminate\Mail\Markdown::parse((string) $block['text']) !!}</div>
@break
@case (\App\Enums\EmailBlockType::Button)
<table class="action" align="center" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $block['align'] }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td><a href="{{ $block['url'] }}" class="button button-primary" target="_blank" rel="noopener">{{ $block['label'] }}</a></td>
</tr>
</table>
</td>
</tr>
</table>
@break
@case (\App\Enums\EmailBlockType::Image)
@if (filled($block['src']))
<p style="text-align: {{ $block['align'] }};">
@if (filled($block['url']))<a href="{{ $block['url'] }}" target="_blank" rel="noopener">@endif<img src="{{ $block['src'] }}" alt="{{ $block['alt'] }}" style="max-width: 100%; height: auto; border: 0;">@if (filled($block['url']))</a>@endif
</p>
@endif
@break
@case (\App\Enums\EmailBlockType::Columns)
@if (! $stacksColumns)
@php($stacksColumns = true)
<style>
@media only screen and (max-width: 600px) {
    .email-columns .email-column { display: block !important; width: 100% !important; padding: 0 0 16px !important; }
}
</style>
@endif
<table class="email-columns" width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 0 0 16px;">
<tr>
@foreach ($block['cells'] as $cell)
<td class="email-column" width="{{ intdiv(100, $block['count']) }}%" valign="top" style="width: {{ intdiv(100, $block['count']) }}%; vertical-align: top; padding: 0 {{ $loop->last ? 0 : 8 }}px 0 {{ $loop->first ? 0 : 8 }}px;">
@if (filled($cell['src']))
<p style="margin: 0 0 8px;">@if (filled($cell['url']))<a href="{{ $cell['url'] }}" target="_blank" rel="noopener">@endif<img src="{{ $cell['src'] }}" alt="{{ $cell['alt'] }}" style="display: block; width: 100%; max-width: 100%; height: auto; border: 0;">@if (filled($cell['url']))</a>@endif</p>
@endif
@if (filled($cell['text']))
<div>{!! \Illuminate\Mail\Markdown::parse((string) $cell['text']) !!}</div>
@endif
</td>
@endforeach
</tr>
</table>
@break
@case (\App\Enums\EmailBlockType::Video)
@if (filled($block['src']) && filled($block['url']))
<p style="text-align: {{ $block['align'] }};"><a href="{{ $block['url'] }}" target="_blank" rel="noopener"><img src="{{ $block['src'] }}" alt="{{ filled($block['alt']) ? $block['alt'] : __('campaigns.blocks.video_alt') }}" style="max-width: 100%; height: auto; border: 0;"></a></p>
@endif
@break
@case (\App\Enums\EmailBlockType::Social)
@php($socialLinks = array_filter(\Illuminate\Support\Arr::only($block, \App\Enums\EmailBlockType::SOCIAL_NETWORKS), 'filled'))
@if ($socialLinks !== [])
<p class="email-social" style="text-align: {{ $block['align'] }};">
@foreach ($socialLinks as $network => $socialUrl)
<a href="{{ $socialUrl }}" target="_blank" rel="noopener" style="display: inline-block; margin: 0 4px; text-decoration: none;"><img src="{{ url('images/social/'.$network.'.png') }}" alt="{{ __('campaigns.blocks.social_networks.'.$network) }}" width="32" height="32" style="width: 32px; height: 32px; border: 0;"></a>
@endforeach
</p>
@endif
@break
@case (\App\Enums\EmailBlockType::Divider)
<hr style="border: 0; border-top: 1px solid #e4e4e7; margin: 24px 0;">
@break
@case (\App\Enums\EmailBlockType::Spacer)
<div style="height: {{ (int) $block['height'] }}px; line-height: {{ (int) $block['height'] }}px; font-size: 1px;">&nbsp;</div>
@break
@endswitch
@endforeach
</div>
