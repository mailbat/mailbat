{{--
    Usage:
    <x-table :paginate="$users">
        <x-table.columns>
            <x-table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sort('name')">Name</x-table.column>
            <x-table.column align="end">Actions</x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($users as $user)
                <x-table.row :key="$user->id">
                    <x-table.cell>{{ $user->name }}</x-table.cell>
                    <x-table.cell align="end">...</x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="2">No results.</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>
--}}
@props([
    'paginate' => null,
])

<div {{ $attributes->merge(['class' => 'space-y-4']) }}>
    {{-- Relative, so the absolutely placed screen reader texts of the cells stay inside the scrolling box instead of
         widening the page. --}}
    <div class="relative overflow-x-auto rounded-xl border border-neutral-200 dark:border-neutral-800">
        <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-800">
            {{ $slot }}
        </table>
    </div>

    @if ($paginate instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator && $paginate->total() > 0)
        <x-table.pagination :paginator="$paginate" />
    @endif
</div>
