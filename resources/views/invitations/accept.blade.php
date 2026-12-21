<x-layouts::auth :title="__('invitations.page.title')">
    <div class="flex flex-col gap-6">
        @if ($isValid)
            <x-auth-header :title="__('invitations.page.heading', ['site' => config('app.name')])" :description="__('invitations.page.description', ['email' => $user->email])" />

            {{-- The form posts back to the signed link, so the signature is checked again. --}}
            <form method="POST" action="{{ request()->fullUrl() }}" class="flex flex-col gap-6">
                @csrf

                <flux:input
                    name="password"
                    :label="__('Password')"
                    type="password"
                    required
                    autofocus
                    autocomplete="new-password"
                    :placeholder="__('Password')"
                    passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                    viewable
                />

                <flux:input
                    name="password_confirmation"
                    :label="__('Confirm password')"
                    type="password"
                    required
                    autocomplete="new-password"
                    :placeholder="__('Confirm password')"
                    viewable
                />

                <flux:button type="submit" variant="primary" class="w-full" data-test="accept-invitation-button">
                    {{ __('invitations.page.submit') }}
                </flux:button>
            </form>
        @else
            <x-auth-header :title="__('invitations.page.invalid_heading')" :description="__('invitations.page.invalid_description')" />

            <flux:button variant="primary" class="w-full" :href="route('login')">
                {{ __('invitations.page.login') }}
            </flux:button>
        @endif
    </div>
</x-layouts::auth>
