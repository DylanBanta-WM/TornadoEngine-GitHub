<?php

namespace TornadoEngine\GitHub\Http;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use RuntimeException;
use Throwable;
use TornadoEngine\GitHub\GitHub;
use TornadoEngine\GitHub\Maintainer;
use TornadoEngine\GitHub\Publisher;

class GitHubController extends Controller
{
    /**
     * The district's GitHub OAuth app, and the Packagist account everyone publishes with (its username and API token);
     * only saved if GitHub and Packagist accept them.
     */
    public function save(Request $request): RedirectResponse
    {
        $tokenSaved = Setting::getSecret('github.packagist_token') !== null;
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:100'],
            'packagist_username' => ['nullable', 'string', 'max:100'],
            'token' => [$tokenSaved ? 'nullable' : 'required', 'string', 'max:255'],
        ]);
        $clientId = trim($data['client_id']);
        $username = trim((string) ($data['packagist_username'] ?? ''));
        $token = trim((string) ($data['token'] ?? ''));

        $errors = [];
        if ($problem = GitHub::check($clientId)) {
            $errors['client_id'] = $problem;
        }
        // Without a username (or a district account to take it from), the token is checked once the district account connects.
        $checkAs = $username !== '' ? $username : (string) GitHub::loginOf(null);
        $checkToken = $token !== '' ? $token : ($username !== (string) Setting::get('github.packagist_username') ? (string) Setting::getSecret('github.packagist_token') : '');
        if ($checkToken !== '' && $checkAs !== '') {
            try {
                if (! Publisher::packagistAccepts($checkAs, $checkToken)) {
                    $errors['token'] = __('Packagist didn\'t accept this API token for :login.', ['login' => $checkAs]);
                }
            } catch (ConnectionException) {
                $errors['token'] = __('Packagist didn\'t answer. Try again.');
            }
        }
        if ($errors) {
            return back()->withErrors($errors)->withInput($request->only('client_id', 'packagist_username'));
        }

        if ($clientId !== Setting::get('github.client_id')) {
            Setting::put('github.client_id', $clientId);
            GitHub::disconnectEveryone();
            $request->session()->forget(['github.device.district', 'github.device.me']);
        }
        Setting::put('github.packagist_username', $username === '' ? null : $username);
        if ($token !== '') {
            Setting::putSecret('github.packagist_token', $token);
        }

        return back()->with('github_status', __('Saved.'));
    }

    /** Which account a request is about: the district's (Administration) or the person's own (Profile). */
    private static function for(Request $request): string
    {
        return $request->route('for') === 'me' ? 'me' : 'district';
    }

    private static function account(Request $request): ?User
    {
        return self::for($request) === 'me' ? $request->user() : null;
    }

    /** Starts GitHub's device flow: the page shows the code to enter at github.com. */
    public function connect(Request $request, GitHub $github): RedirectResponse
    {
        try {
            $device = $github->startConnecting();
        } catch (RuntimeException $e) {
            return back()->withErrors(['github' => $e->getMessage()]);
        }

        $interval = max(5, (int) ($device['interval'] ?? 5));
        $request->session()->put('github.device.'.self::for($request), ['code' => $device['device_code'], 'user_code' => $device['user_code'], 'uri' => $device['verification_uri'], 'interval' => $interval, 'next' => self::now() + $interval]);

        return back();
    }

    /**
     * Asked by the page while it waits for the code to be entered. Answers {done, interval} (seconds until it may ask
     * again) or {done, error}. GitHub is asked at most once per interval, however often the page asks.
     */
    public function check(Request $request, GitHub $github): JsonResponse
    {
        $key = 'github.device.'.self::for($request);
        $device = $request->session()->get($key);
        if (! $device) {
            return response()->json(['done' => true]);
        }

        $wait = (int) ceil(($device['next'] ?? 0) - self::now());
        if ($wait > 0) {
            return response()->json(['done' => false, 'interval' => $wait]);
        }

        try {
            $interval = $github->finishConnecting($device['code'], (int) $device['interval'], self::account($request));
        } catch (ConnectionException) {
            $interval = (int) $device['interval'];
        } catch (Throwable $e) {
            $request->session()->forget($key);

            return response()->json(['done' => true, 'error' => $e instanceof RuntimeException ? $e->getMessage() : __('GitHub didn\'t connect. Start again.')]);
        }

        if ($interval !== null) {
            // A second to spare, so GitHub never sees two requests closer than the interval.
            $request->session()->put($key, [...$device, 'interval' => $interval, 'next' => self::now() + $interval + 1]);

            return response()->json(['done' => false, 'interval' => $interval + 1]);
        }

        $request->session()->forget($key);
        if (self::for($request) === 'district') {
            $this->checkPackagistToken($request);
        }

        return response()->json(['done' => true]);
    }

    /** The page posts here once connected, so setting up moves on (App\Http\Middleware\AdvanceSetup). */
    public function connected(Request $request): RedirectResponse
    {
        $request->session()->reflash();

        return back();
    }

    public function disconnect(Request $request): RedirectResponse
    {
        GitHub::disconnect(self::account($request));
        $request->session()->forget('github.device.'.self::for($request));

        return back();
    }

    /** Seconds, to the millisecond (and following the clock in tests). */
    private static function now(): float
    {
        return now()->getTimestampMs() / 1000;
    }

    /** A Packagist token saved without a username is checked now, with the district account's login. */
    private function checkPackagistToken(Request $request): void
    {
        if (Setting::get('github.packagist_username')) {
            return;
        }
        $token = Setting::getSecret('github.packagist_token');
        $login = (string) GitHub::loginOf(null);
        try {
            if ($token === null || Publisher::packagistAccepts($login, $token)) {
                return;
            }
        } catch (ConnectionException) {
            return;
        }
        Setting::put('github.packagist_token', null);
        $request->session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag(['token' => __('Packagist didn\'t accept this API token for :login.', ['login' => $login])])));
    }

    public function publish(Request $request, Publisher $publisher): RedirectResponse
    {
        $data = $request->validate([
            'package' => ['required', 'string'],
            'owner' => ['required', 'string', 'max:100'],
            'visibility' => ['required', 'in:'.implode(',', array_keys(Publisher::VISIBILITIES))],
            'version' => ['required', 'string', 'max:20'],
        ]);

        $folder = Publisher::folderFor($data['package']);
        try {
            $result = $folder ? $publisher->publish($folder, $data['owner'], $data['visibility'], $data['version']) : throw new RuntimeException(__('That isn\'t a local module.'));
        } catch (Throwable $e) {
            return back()->withErrors(['modules' => $e->getMessage()]);
        }

        return back()->with('modules_status', __('Published version :version to :url.', ['version' => $result['version'], 'url' => $result['packagist'] ?? $result['url']]));
    }

    /** A working copy of a module this site maintains, in web/modules, linked in place of the installed one. */
    public function workOn(Request $request, Maintainer $maintainer): RedirectResponse
    {
        $package = strtolower((string) $request->validate(['package' => ['required', 'string', 'max:200']])['package']);
        try {
            $folder = $maintainer->workOn($package);
        } catch (RuntimeException $e) {
            return back()->withErrors(['modules' => $e->getMessage()]);
        }

        return back()->with('modules_status', __(':package is in web/modules/:folder now, linked in place of the installed copy in a minute or two. Change it there (or in Chat), then Publish.', ['package' => $package, 'folder' => $folder]));
    }
}
