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

    /** For the bell: one line listing them. */
    public function notifications(): array
    {
        $all = $this->all();
        if ($all === []) {
            return [];
        }
        $list = implode(', ', array_map(fn ($item) => "{$item['name']} ({$item['changes']})", $all));

        return [[
            'title' => __('Unreleased changes'),
            'text' => __(':list. Tell Chat when they\'re ready to release.', ['list' => $list]),
            'url' => \Illuminate\Support\Facades\Route::has('chat.index') ? route('chat.index') : null,
        ]];
    }
}
