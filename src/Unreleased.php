<?php

namespace TornadoEngine\GitHub;

use App\Updates\DistrictBranch;
use Illuminate\Support\Facades\Cache;

/**
 * This site's changes to code it maintains that aren't released yet: Core, and the modules it customized whose
 * repositories the connected account can push to. What the updater last saw (it records changes every minute).
 */
class Unreleased
{
    public function __construct(private GitHub $github, private Maintainer $maintainer) {}

    /** @return list<array{name: string, package: ?string, changes: int}> */
    public function all(): array
    {
        if (! GitHub::connected() || ! method_exists(DistrictBranch::class, 'released')) {
            return [];
        }
        $all = [];
        $core = DistrictBranch::remembered();
        $count = (int) ($core['releasable'] ?? count($core['commits'] ?? []));
        if ($count > 0 && $this->canPushCore()) {
            $all[] = ['name' => 'Core', 'package' => null, 'changes' => $count];
        }
        foreach (DistrictBranch::rememberedModules() as $package => $summary) {
            if (($count = count($summary['commits'] ?? [])) > 0 && $this->maintainer->canPush($package)) {
                $all[] = ['name' => $package, 'package' => $package, 'changes' => $count];
            }
        }

        return $all;
    }

    /** Whether the connected account can push to Core's official repository. */
    public function canPushCore(): bool
    {
        $repo = (string) config('tornado.core_repository');

        return GitHub::connected() && Cache::remember('github.push.core.'.strtolower(GitHub::login().'|'.$repo), now()->addMinutes(10),
            fn () => (bool) $this->github->api()->get("/repos/{$repo}")->json('permissions.push'));
    }

    /**
     * This site's changes to Core and official modules it can't push to, which it could suggest instead (Core 0.41+).
     * Ones already suggested are left out until there are newer changes.
     *
     * @return list<array{name: string, package: ?string, changes: int}>
     */
    public function suggestable(): array
    {
        if (! GitHub::connected() || ! method_exists(DistrictBranch::class, 'suggested')) {
            return [];
        }
        $suggested = DistrictBranch::suggested();
        $fresh = fn (string $target, array $commits) => ($suggested[$target]['head'] ?? null) !== (end($commits)['hash'] ?? null);
        $all = [];
        $core = DistrictBranch::remembered();
        if ((int) ($core['releasable'] ?? 0) > 0 && $fresh('core', $core['commits'] ?? []) && ! $this->canPushCore()) {
            $all[] = ['name' => 'Core', 'package' => null, 'changes' => (int) $core['releasable']];
        }
        foreach (DistrictBranch::rememberedModules() as $package => $summary) {
            $commits = $summary['commits'] ?? [];
            if ($commits !== [] && $fresh($package, $commits) && Maintainer::repository($package) && ! $this->maintainer->canPush($package)) {
                $all[] = ['name' => $package, 'package' => $package, 'changes' => count($commits)];
            }
        }

        return $all;
    }

    /** For the bell: one line listing what could be released, and one for what could be suggested. */
    public function notifications(): array
    {
        $line = fn (array $items) => implode(', ', array_map(fn ($item) => "{$item['name']} ({$item['changes']})", $items));
        $chat = \Illuminate\Support\Facades\Route::has('chat.index') ? route('chat.index') : null;
        $notifications = [];
        if ($all = $this->all()) {
            $notifications[] = ['title' => __('Unreleased changes'), 'text' => __(':list. Tell Chat when they\'re ready to release.', ['list' => $line($all)]), 'url' => $chat];
        }
        if ($suggestable = $this->suggestable()) {
            $notifications[] = ['title' => __('Changes you could suggest'), 'text' => __(':list. Your GitHub account can\'t release these, but Chat can suggest them to the official version.', ['list' => $line($suggestable)]), 'url' => $chat];
        }

        return $notifications;
    }
}
