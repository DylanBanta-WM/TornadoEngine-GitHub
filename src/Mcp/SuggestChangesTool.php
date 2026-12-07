<?php

namespace TornadoEngine\GitHub\Mcp;

use App\Harness\HarnessTask;
use App\Models\User;
use App\Updates\GitSuggestions;
use App\Updates\UpdateJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use TornadoEngine\Chat\Models\Conversation;
use TornadoEngine\GitHub\GitHub;
use TornadoEngine\GitHub\Unreleased;

#[Name('suggest_changes')]
#[Description('Suggests this site\'s changes to Core (leave package out) or to an official module it customized but can\'t release (the connected GitHub account can\'t push to it): copies the official repository to the person\'s GitHub account, pushes the changes there as one commit, and opens a pull request for its maintainers. The site keeps its changes meanwhile, and moves onto the official version once the suggestion is released. Without a message, lists what could be suggested. Only after the person said yes to suggesting.')]
class SuggestChangesTool extends Tool
{
    public function handle(Request $request, Unreleased $unreleased): Response
    {
        $task = HarnessTask::where('source', 'chat')->where('status', 'running')->latest('id')->first();
        $user = $task && class_exists(Conversation::class) ? User::find(Conversation::find((int) $task->reference)?->user_id) : null;
        if (! $user || ! $user->can('github.publish')) {
            return Response::error('The person you\'re chatting with isn\'t allowed to publish, so they can\'t suggest changes.');
        }
        if (! method_exists(UpdateJob::class, 'suggest') || ! app()->bound(GitSuggestions::class)) {
            return Response::error('This site\'s Core is too old to suggest changes from here (it needs Core 0.41).');
        }
        $package = strtolower(trim((string) $request->get('package', ''))) ?: null;
        $message = trim((string) $request->get('message', ''));
        if ($message === '') {
            $all = GitHub::as($user, fn () => $unreleased->suggestable());

            return Response::text($all === [] ? 'Nothing has changes to suggest (or they were suggested already).'
                : 'Could be suggested: '.implode('; ', array_map(fn ($i) => ($i['package'] ?? 'Core')." ({$i['changes']} change".($i['changes'] === 1 ? '' : 's').')', $all)).'.');
        }
        // canSuggest() asks about the signed-in person: here, the one Claude is chatting with.
        auth()->setUser($user);
        if (! app(GitSuggestions::class)->canSuggest($package)) {
            return Response::error(($package ?? 'Core').' can be released from here (use release_changes), or the connected GitHub account can\'t see its repository.');
        }
        if (UpdateJob::busy()) {
            return Response::error('An install or update is running. Try again when it\'s done.');
        }

        $job = UpdateJob::suggest($package, $message, $user->id);
        @set_time_limit(700);
        $deadline = time() + (int) config('chat.install_wait', 600);
        while (in_array($job->refresh()->status, ['queued', 'running'], true) && time() < $deadline) {
            sleep(3);
        }
        $log = trim(mb_substr((string) $job->log, -1500));

        return match ($job->status) {
            'done' => Response::text("Suggested in {$job->repository}. This site keeps its changes until the suggestion is released; then an update brings it onto that version."),
            'failed' => Response::error($log),
            default => Response::error('The updater hasn\'t finished yet. It may not be running.'),
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'package' => $schema->string()->description('The module\'s Composer package, for example tornado-engine/access. Leave out for Core.'),
            'message' => $schema->string()->description('One line saying what changed: the pull request\'s title. Leave out to list what could be suggested.'),
        ];
    }
}
