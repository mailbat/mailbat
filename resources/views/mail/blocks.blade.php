{{-- The blocks of a drag and drop email, inside the mail theme. Rendered on its own and put into the Markdown mail
     template, so it must not contain empty lines (they would end the HTML block of the Markdown parser). --}}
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
@case (\App\Enums\EmailBlockType::Divider)
<hr style="border: 0; border-top: 1px solid #e4e4e7; margin: 24px 0;">
@break
@case (\App\Enums\EmailBlockType::Spacer)
<div style="height: {{ (int) $block['height'] }}px; line-height: {{ (int) $block['height'] }}px; font-size: 1px;">&nbsp;</div>
@break
@endswitch
@endforeach
</div>
