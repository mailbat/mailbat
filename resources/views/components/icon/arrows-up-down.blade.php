<svg {{ $attributes->merge(['stroke-width' => '1.5'])->class(['size-5' => ! str($attributes->get('class'))->contains(['size-', 'w-', 'h-'])]) }} xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
    <path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5 7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5" />
</svg>
