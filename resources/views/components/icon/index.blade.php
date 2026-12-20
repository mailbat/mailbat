{{--
    Renders an icon from this folder by name: <x-icon name="user" class="size-4" />
    Each icon can also be used directly: <x-icon.user class="size-4" />
--}}
@props([
    'name',
])

<x-dynamic-component :component="'icon.' . $name" {{ $attributes }} />
