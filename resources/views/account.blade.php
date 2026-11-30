{{-- A GitHub account: the district's ($for 'district', Administration) or the person's own ($for 'me', Profile). --}}
@php
    $device = session('github.device.'.$for);
    $box = 'rounded-md border px-4 py-3';
    $prefix = $for === 'me' ? 'github.me.' : 'github.';
    $login = \TornadoEngine\GitHub\GitHub::loginOf($for === 'me' ? auth()->user() : null);
@endphp

@if (\TornadoEngine\GitHub\GitHub::available())
    <x-settings-card :title="$for === 'me' ? __('Your GitHub account') : __('District GitHub account')">
        @if ($errors->has('github'))
            <p class="{{ $box }} border-red-300 dark:border-red-800 bg-red-50 dark:bg-red-900/30 text-red-800 dark:text-red-300">{{ $errors->first('github') }}</p>
        @endif

        @if ($login)
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p>{{ __('Connected as :login.', ['login' => $login]) }}</p>
                <form method="POST" action="{{ route($prefix.'disconnect') }}">
                    @csrf
                    <x-secondary-button type="submit">{{ __('Disconnect') }}</x-secondary-button>
                </form>
            </div>
        @elseif ($device)
            {{-- Asks the website until GitHub says the code was entered, waiting as long as the website says. --}}
            <div class="space-y-3"
                 x-data="{
                     error: null,
                     async poll() {
                         let wait = {{ (int) $device['interval'] }};
                         try {
                             const response = await fetch(@js(route($prefix.'check')), { method: 'POST', redirect: 'manual', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()), 'X-Requested-With': 'XMLHttpRequest' } });
                             if (! response.ok) { this.error = @js(__('Something went wrong. Reload the page.')); return; }
                             const data = await response.json();
                             if (data.error) { this.error = data.error; return; }
                             if (data.done) { this.$refs.connected.submit(); return; }
                             wait = data.interval ?? wait;
                         } catch (e) {}
                         setTimeout(() => this.poll(), wait * 1000);
                     },
                 }"
                 x-init="setTimeout(() => poll(), {{ (int) $device['interval'] }} * 1000)">
                <p>{!! __('Open :link and enter this code:', ['link' => '<a href="'.e($device['uri']).'" target="_blank" rel="noopener" class="font-medium text-indigo-600 dark:text-indigo-400 underline">'.e($device['uri']).'</a>']) !!}</p>
                <x-copy-code :text="$device['user_code']" />
                <p x-show="! error" class="text-gray-600 dark:text-gray-400">{{ __('Waiting for GitHub…') }}</p>
                <p x-show="error" x-cloak class="text-red-700 dark:text-red-400" x-text="error"></p>
                <form x-ref="connected" method="POST" action="{{ route($prefix.'connected') }}" class="hidden">@csrf</form>
            </div>
        @else
            <form method="POST" action="{{ route($prefix.'connect') }}" class="flex justify-end">
                @csrf
                <x-primary-button>{{ __('Connect GitHub') }}</x-primary-button>
            </form>
        @endif
    </x-settings-card>
@endif
