<?php

use App\Enums\Permission;
use Flux\Flux;
use Illuminate\Database\Query\Builder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    /**
     * The uuid of the failed job the delete confirmation is open for.
     */
    public ?string $jobToDelete = null;

    public function mount(): void
    {
        Head::title(__('failed_jobs.meta.title'));
    }

    /**
     * Put a failed job back on its queue; it leaves this list.
     */
    public function retry(string $uuid): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        if (! $this->failedJobsQuery()->where('uuid', $uuid)->exists()) {
            return;
        }

        Artisan::call('queue:retry', ['id' => [$uuid]]);
        $this->afterChange();

        Flux::toast(variant: 'success', text: __('failed_jobs.retried'));
    }

    /**
     * Put every failed job back on its queue.
     */
    public function retryAll(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->afterChange();

        Flux::toast(variant: 'success', text: __('failed_jobs.retried_all'));
    }

    /**
     * Open the delete confirmation for one failed job.
     */
    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $this->jobToDelete = $uuid;

        $this->dispatch('open-modal', name: 'delete-failed-job');
    }

    /**
     * Forget the failed job; it is not retried.
     */
    public function delete(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $this->failedJobsQuery()->where('uuid', $this->jobToDelete)->delete();
        $this->jobToDelete = null;
        $this->afterChange();

        Flux::toast(variant: 'success', text: __('failed_jobs.deleted'));
    }

    /**
     * Forget every failed job.
     */
    public function deleteAll(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $this->failedJobsQuery()->delete();
        $this->afterChange();

        Flux::toast(variant: 'success', text: __('failed_jobs.deleted_all'));
    }

    /**
     * @return LengthAwarePaginator<int, object{uuid: string, name: string, queue: string, failed_at: string, error: string, exception: string}>
     */
    #[Computed]
    public function failedJobs(): LengthAwarePaginator
    {
        return $this->failedJobsQuery()
            ->orderByDesc('failed_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->through(function (object $job): object {
                $payload = json_decode($job->payload, true);

                return (object) [
                    'uuid' => $job->uuid,
                    'name' => (string) ($payload['displayName'] ?? __('failed_jobs.unknown_job')),
                    'queue' => $job->queue,
                    'failed_at' => $job->failed_at,
                    'error' => Str::limit(Str::before($job->exception, "\n"), 300),
                    'exception' => Str::limit($job->exception, 4000),
                ];
            });
    }

    protected function failedJobsQuery(): Builder
    {
        return DB::table('failed_jobs');
    }

    protected function afterChange(): void
    {
        unset($this->failedJobs);
        $this->resetPage();
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('failed_jobs.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('failed_jobs.subheading') }}</p>
        </div>

        @can(\App\Enums\Permission::SettingsUpdate->value)
            @if ($this->failedJobs->total() > 0)
                <div class="flex gap-2">
                    <x-button icon="arrow-path" wire:click="retryAll" wire:loading.attr="disabled" wire:target="retryAll" data-test="retry-all">
                        {{ __('failed_jobs.retry_all') }}
                    </x-button>
                    <x-button
                        icon="trash"
                        class="text-red-600! dark:text-red-400!"
                        x-on:click="$dispatch('open-modal', 'delete-all-failed-jobs')"
                        data-test="delete-all"
                    >
                        {{ __('failed_jobs.delete_all') }}
                    </x-button>
                </div>
            @endif
        @endcan
    </div>

    <x-table :paginate="$this->failedJobs" wire:loading.class="opacity-60" wire:target="gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column>{{ __('failed_jobs.columns.job') }}</x-table.column>
            <x-table.column>{{ __('failed_jobs.columns.queue') }}</x-table.column>
            <x-table.column>{{ __('failed_jobs.columns.failed_at') }}</x-table.column>
            <x-table.column>{{ __('failed_jobs.columns.error') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('failed_jobs.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->failedJobs as $job)
                <x-table.row :key="$job->uuid">
                    <x-table.cell variant="strong">{{ $job->name }}</x-table.cell>
                    <x-table.cell>{{ $job->queue }}</x-table.cell>
                    <x-table.cell>{{ \Illuminate\Support\Carbon::parse($job->failed_at)->translatedFormat('Y. m. d. H:i') }}</x-table.cell>
                    <x-table.cell>
                        <details>
                            <summary class="cursor-pointer break-words">{{ $job->error }}</summary>
                            <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-words text-xs text-neutral-500 dark:text-neutral-400">{{ $job->exception }}</pre>
                        </details>
                    </x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::SettingsUpdate->value)
                            <x-button size="sm" variant="ghost" icon="arrow-path" wire:click="retry('{{ $job->uuid }}')" wire:loading.attr="disabled" wire:target="retry('{{ $job->uuid }}')" data-test="retry-job">
                                {{ __('failed_jobs.retry') }}
                            </x-button>
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmDelete('{{ $job->uuid }}')"
                                :aria-label="__('failed_jobs.delete')"
                                :title="__('failed_jobs.delete')"
                                data-test="delete-job"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="5">{{ __('failed_jobs.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::SettingsUpdate->value)
        <x-modal.confirm
            name="delete-failed-job"
            action="delete"
            :heading="__('failed_jobs.delete_heading')"
            :confirm-label="__('failed_jobs.delete')"
        >
            {{ __('failed_jobs.delete_message') }}
        </x-modal.confirm>

        <x-modal.confirm
            name="delete-all-failed-jobs"
            action="deleteAll"
            :heading="__('failed_jobs.delete_all_heading')"
            :confirm-label="__('failed_jobs.delete_all')"
        >
            {{ __('failed_jobs.delete_all_message') }}
        </x-modal.confirm>
    @endcan
</div>
