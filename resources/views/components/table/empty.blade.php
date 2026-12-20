@props([
    'colspan' => 1,
])

<tr>
    <td colspan="{{ $colspan }}" {{ $attributes->merge(['class' => 'px-4 py-10 text-center text-neutral-500 dark:text-neutral-400']) }}>
        {{ $slot }}
    </td>
</tr>
