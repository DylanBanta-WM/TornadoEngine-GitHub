<?php

namespace TornadoEngine\GitHub;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The GitHub account modules are published from: the person's own, if they connected one (Profile), otherwise the
 * district's (Administration → GitHub). Signing in uses GitHub's device flow (a code the person enters at github.com).
 */
class GitHub
{
    /** Private repos need "repo"; organizations need "read:org"; Packagist's webhook needs "admin:repo_hook". */
    public const SCOPES = 'repo read:org admin:repo_hook';

    /** Who's publishing when there's no signed-in person (Chat's tools, run for the person in the chat). */
    private static ?User $actingAs = null;

    public static function available(): bool
    {
        return self::clientId() !== '';
    }

    /** Set up: the OAuth app, a connected account and a Packagist API token. */
    public static function configured(): bool
    {
        return self::available() && self::connected() && Publisher::packagistConfigured();
    }

    /** The district's own GitHub OAuth app (public; device flow needs no secret). */
    public static function clientId(): string
    {
        return (string) (config('github.client_id') ?: Setting::get('github.client_id'));
    }

    /**
     * Runs $callback with $user's account (their own, or the district's).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function as(?User $user, callable $callback): mixed
    {
        [$previous, self::$actingAs] = [self::$actingAs, $user];
        try {
            return $callback();
        } finally {
            self::$actingAs = $previous;
        }
    }

    private static function user(): ?User
    {
        $user = self::$actingAs ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    /** Where an account's settings are kept: "github.token", or "github.token.user.<id>" for someone's own. */
    private static function key(string $name, ?User $owner): string
    {
        return $owner ? "github.{$name}.user.{$owner->id}" : "github.{$name}";
    }

    /** The person whose own account is used, or null for the district's. */
    private static function owner(): ?User
    {
        $user = self::user();

        return $user && Setting::getSecret(self::key('token', $user)) !== null ? $user : null;
    }

    /** Whether the person has connected their own account (rather than using the district's). */
    public static function personal(): bool
    {
        return self::owner() !== null;
    }

    public static function connected(): bool
    {
        return self::token() !== '';
    }

    public static function login(): ?string
    {
        return Setting::get(self::key('login', self::owner()));
    }

    public static function token(): string
    {
        return (string) Setting::getSecret(self::key('token', self::owner()));
    }

    /** @return list<string> where repositories can go, as GitHub said when the account connected */
    public static function ownerChoices(): array
    {
        return json_decode(Setting::get(self::key('owners', self::owner())) ?? 'null', true) ?: array_filter([self::login()]);
    }

    /** The district's account (null) or $user's own: its login, if connected. */
    public static function loginOf(?User $user): ?string
    {
        return Setting::getSecret(self::key('token', $user)) !== null ? Setting::get(self::key('login', $user)) : null;
    }

    /** @return array{device_code: string, user_code: string, verification_uri: string, interval: int, expires_in: int} */
    public function startConnecting(): array
    {
        $response = Http::asForm()->acceptJson()->timeout(15)->post('https://github.com/login/device/code', ['client_id' => self::clientId(), 'scope' => self::SCOPES]);
        if (! $response->successful() || ! $response->json('device_code')) {
            throw new RuntimeException(__('GitHub didn\'t start the connection. Try again.'));
        }

        return $response->json();
    }

    /**
     * Asks GitHub whether the person has entered the code yet (at most once per $interval seconds).
     * Returns null once connected, otherwise the seconds to wait before asking again
     * (GitHub answers "slow_down" with a longer interval when asked too soon).
     */
    public function finishConnecting(string $deviceCode, int $interval, ?User $for = null): ?int
    {
        $response = Http::asForm()->acceptJson()->timeout(15)->post('https://github.com/login/oauth/access_token', [
            'client_id' => self::clientId(),
            'device_code' => $deviceCode,
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        ]);

        if ($token = $response->json('access_token')) {
            $login = $this->api($token)->get('/user')->json('login');
            if (! $login) {
                throw new RuntimeException(__('GitHub didn\'t say who signed in. Start again.'));
            }
            Setting::putSecret(self::key('token', $for), $token);
            Setting::put(self::key('login', $for), $login);
            try {
                Setting::put(self::key('owners', $for), json_encode($this->owners($token, $login)));
            } catch (Throwable) {
            }

            return null;
        }

        return match ($response->json('error')) {
            'authorization_pending' => $interval,
            'slow_down' => max($interval + 5, (int) $response->json('interval')),
            'expired_token' => throw new RuntimeException(__('The code expired. Start again.')),
            'access_denied' => throw new RuntimeException(__('The connection was turned down on GitHub.')),
            default => throw new RuntimeException(__('GitHub didn\'t connect: :error', ['error' => $response->json('error_description') ?? $response->json('error') ?? $response->status()])),
        };
    }

    /** Whether GitHub knows this Client ID and has Device Flow turned on for it. */
    public static function check(string $clientId): ?string
    {
        $response = Http::asForm()->acceptJson()->timeout(15)->post('https://github.com/login/device/code', ['client_id' => $clientId, 'scope' => self::SCOPES]);

        return match (true) {
            (bool) $response->json('device_code') => null,
            $response->json('error') === 'device_flow_disabled' => __('Turn on Device Flow for this OAuth app on GitHub.'),
            default => __('GitHub doesn\'t know this Client ID.'),
        };
    }

    /** Disconnects the district's account (null) or $user's own. */
    public static function disconnect(?User $for = null): void
    {
        foreach (['token', 'login', 'owners'] as $name) {
            Setting::put(self::key($name, $for), null);
        }
    }

    /** A new OAuth app: every account connected through the old one is disconnected. */
    public static function disconnectEveryone(): void
    {
        self::disconnect();
        Setting::where('key', 'like', 'github.%.user.%')->delete();
    }

    /**
     * Where repositories can go: the account, then its organizations.
     *
     * @return list<string>
     */
    public function owners(?string $token = null, ?string $login = null): array
    {
        $orgs = $this->api($token)->get('/user/orgs', ['per_page' => 100])->json('*.login') ?? [];

        return array_values(array_unique(array_merge([(string) ($login ?? self::login())], $orgs)));
    }

    public function api(?string $token = null): PendingRequest
    {
        return Http::baseUrl('https://api.github.com')
            ->withToken($token ?? self::token())
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'Tornado-Engine'])
            ->timeout(30);
    }
}
