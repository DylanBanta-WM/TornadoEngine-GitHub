<?php

namespace TornadoEngine\GitHub;

use App\Models\User;
use App\Updates\GitCredentials;
use App\Updates\UpdateJob;

/** Core's releases (Core 0.40+) push to GitHub as the person who asked for them: their own account, or the district's. */
class ReleaseCredentials implements GitCredentials
{
    public function header(UpdateJob $job, string $url): ?string
    {
        $user = $this->person($job);
        if (! $user || ! str_contains($url, 'github.com')) {
            return null;
        }
        $token = GitHub::as($user, fn () => GitHub::token());

        return $token !== '' ? 'Authorization: Basic '.base64_encode('x-access-token:'.$token) : null;
    }

    public function name(UpdateJob $job): ?string
    {
        $user = $this->person($job);

        return $user ? GitHub::as($user, fn () => GitHub::login()) : null;
    }

    public function canRelease(?string $package): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('github.publish')) {
            return false;
        }

        return (bool) GitHub::as($user, fn () => $package ? app(Maintainer::class)->canPush($package) : app(Unreleased::class)->canPushCore());
    }

    private function person(UpdateJob $job): ?User
    {
        $user = $job->user_id ? User::find($job->user_id) : null;

        return $user && $user->can('github.publish') ? $user : null;
    }
}
