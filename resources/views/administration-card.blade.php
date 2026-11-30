@php
    $tokenSaved = \App\Models\Setting::getSecret('github.packagist_token') !== null;
@endphp

{{-- The settings, and the connected account, side by side. --}}
<div class="grid grid-cols-1 items-start gap-6 lg:col-span-2 lg:grid-cols-2">
    <x-settings-card :title="__('GitHub and Packagist')" :saved="(bool) session('github_status')">
        <form method="POST" action="{{ route('github.save') }}" class="space-y-4">
            @csrf
            @if (Route::has('docs.show'))
                <p><a href="{{ route('docs.show', 'github') }}" class="font-medium text-indigo-600 dark:text-indigo-400 underline">{{ __('How to set up GitHub') }}</a></p>
            @endif
            <div>
                <x-input-label for="client_id" :value="__('GitHub OAuth app Client ID')" />
                <x-text-input id="client_id" name="client_id" class="mt-1 block w-full font-mono" type="text" :value="old('client_id', \App\Models\Setting::get('github.client_id'))" required autocapitalize="off" autocomplete="off" />
                <x-input-error :messages="$errors->get('client_id')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="packagist_username" :value="__('Packagist username')" />
                <x-text-input id="packagist_username" name="packagist_username" class="mt-1 block w-full" type="text" :value="old('packagist_username', \App\Models\Setting::get('github.packagist_username'))" :placeholder="\TornadoEngine\GitHub\GitHub::loginOf(null) ?? ''" autocapitalize="off" autocomplete="off" />
                <x-input-error :messages="$errors->get('packagist_username')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="packagist_token" :value="__('Packagist API token')" />
                <x-text-input id="packagist_token" name="token" class="mt-1 block w-full" type="password" :placeholder="$tokenSaved ? __('Saved') : ''" :required="! $tokenSaved" autocomplete="off" />
                <x-input-error :messages="$errors->get('token')" class="mt-2" />
            </div>
            <div class="flex justify-end">
                <x-primary-button>{{ __('Check and save') }}</x-primary-button>
            </div>
        </form>
    </x-settings-card>

    @include('github::account', ['for' => 'district'])
</div>
