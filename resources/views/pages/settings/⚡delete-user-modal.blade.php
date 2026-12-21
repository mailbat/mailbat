<?php

use App\Concerns\PasswordValidationRules;
use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    use PasswordValidationRules;

    public string $password = '';

    /**
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout): void
    {
        $this->validate([
            'password' => $this->currentPasswordRules(),
        ]);

        tap(Auth::user(), $logout(...))->delete();

        $this->redirect('/', navigate: true);
    }
}; ?>

{{-- The modal keeps itself open across re-renders, so a wrong password leaves it open with the error. --}}
<form wire:submit="deleteUser">
    <x-modal name="confirm-user-deletion" :heading="__('account_settings.delete_account.confirm_heading')">
        <div class="space-y-4">
            <p>{{ __('account_settings.delete_account.confirm_body') }}</p>

            <div class="space-y-2">
                <x-input wire:model="password" id="delete-user-password" name="password" :label="__('account_settings.delete_account.password')" autocomplete="current-password" viewable />

                @error('password')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <x-slot:footer>
            <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>

            <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="deleteUser" data-test="confirm-delete-user-button">
                {{ __('account_settings.delete_account.button') }}
            </x-button>
        </x-slot:footer>
    </x-modal>
</form>
