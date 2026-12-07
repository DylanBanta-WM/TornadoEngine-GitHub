<?php

namespace TornadoEngine\GitHub;

use App\Models\User;
use App\Updates\GitSuggestions;
use App\Updates\UpdateJob;
use RuntimeException;

/**
 * Suggesting a site's changes to Core or an official module it can't release (Core 0.41+): a copy (fork) of the
 * official repository on the person's GitHub account, and a pull request from it. Pushing uses ReleaseCredentials.
 */
class Suggestions implements GitSuggestions
{
    public function __construct(private GitHub $github, private Maintainer $maintainer, private Unreleased $unreleased) {}

    public function canSuggest(?string $package): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('github.publish')) {
            return false;
        }

        return (bool) GitHub::as($user, fn () => GitHub::connected() && ($package
            ? Maintainer::repository($package) !== null && ! $this->maintainer->canPush($package)
            : ! $this->unreleased->canPushCore()));
    }

    public function fork(UpdateJob $job, string $official): string
    {
        $user = $this->person($job);
        $repo = self::repository($official);

        return GitHub::as($user, function () use ($repo) {
            $response = $this->github->api()->post("/repos/{$repo}/forks", ['default_branch_only' => true]);
            if (! $response->successful()) {
                throw new RuntimeException(__('GitHub didn\'t make a copy of :repo: :reason', ['repo' => $repo, 'reason' => $response->json('message') ?? $response->status()]));
            }
            $fork = (string) $response->json('full_name');

            // GitHub makes the copy in the background: wait until it can be pushed to.
            for ($tries = 0; $tries < (int) config('github.fork_wait', 30); $tries++) {
                if ($this->github->api()->get("/repos/{$fork}/branches")->successful()) {
                    return "https://github.com/{$fork}.git";
                }
                sleep(2);
            }
            throw new RuntimeException(__('GitHub is still making the copy of :repo. Try again in a few minutes.', ['repo' => $repo]));
        });
    }

    public function propose(UpdateJob $job, string $official, string $branch, string $title, string $body): string
    {
        $user = $this->person($job);
        $repo = self::repository($official);

        return GitHub::as($user, function () use ($repo, $branch, $title, $body) {
            $response = $this->github->api()->post("/repos/{$repo}/pulls", [
                'title' => $title,
                'head' => GitHub::login().':'.$branch,
                'base' => 'main',
                'body' => $body,
                'maintainer_can_modify' => true,
            ]);
            if (! $response->successful()) {
                throw new RuntimeException(__('The changes are on :branch, but GitHub didn\'t open the pull request: :reason', ['branch' => $branch, 'reason' => $response->json('message') ?? $response->status()]));
            }

            return (string) $response->json('html_url');
        });
    }

    /** owner/name from a GitHub git URL. */
    public static function repository(string $url): string
    {
        if (! preg_match('#github\.com[/:]([^/]+)/([^/]+?)(?:\.git)?/?$#', $url, $m)) {
            throw new RuntimeException(__(':url isn\'t a GitHub repository, so changes can\'t be suggested to it.', ['url' => $url]));
        }

        return "{$m[1]}/{$m[2]}";
    }

    private function person(UpdateJob $job): User
    {
        $user = $job->user_id ? User::find($job->user_id) : null;
        if (! $user || ! $user->can('github.publish')) {
            throw new RuntimeException(__('Only people who can publish modules can suggest changes.'));
        }

        return $user;
    }
}
