<svg {{ $attributes->merge(['stroke-width' => '1.5'])->class(['size-5' => ! str($attributes->get('class'))->contains(['size-', 'w-', 'h-'])]) }} xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
</svg>
