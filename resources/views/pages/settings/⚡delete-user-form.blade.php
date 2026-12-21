<?php

use Livewire\Component;

new class extends Component {}; ?>

<x-card icon="trash" :heading="__('account_settings.delete_account.heading')" :description="__('account_settings.delete_account.description')" class="border-red-200 dark:border-red-500/30">
    <x-button variant="danger" icon="trash" x-on:click="$dispatch('open-modal', 'confirm-user-deletion')" data-test="delete-user-button">
        {{ __('account_settings.delete_account.button') }}
    </x-button>

    <livewire:pages::settings.delete-user-modal />
</x-card>
