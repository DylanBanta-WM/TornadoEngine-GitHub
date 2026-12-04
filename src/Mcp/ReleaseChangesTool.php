<?php

namespace TornadoEngine\GitHub\Mcp;

use App\Harness\HarnessTask;
use App\Models\User;
use App\Updates\UpdateJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use TornadoEngine\Chat\Models\Conversation;
use TornadoEngine\GitHub\GitHub;
use TornadoEngine\GitHub\Maintainer;
use TornadoEngine\GitHub\Unreleased;

#[Name('release_changes')]
#[Description('Releases this site\'s changes to Core (leave package out) or to an official module it maintains: one commit on the official repository\'s main branch with the next version, tagged and pushed, then this site moves onto that version. Without a package or level, lists what has unreleased changes. Only after the person said yes to releasing.')]
class ReleaseChangesTool extends Tool
{
    public function handle(Request $request, Maintainer $maintainer, Unreleased $unreleased): Response
    {
        $task = HarnessTask::where('source', 'chat')->where('status', 'running')->latest('id')->first();
        $user = $task && class_exists(Conversation::class) ? User::find(Conversation::find((int) $task->reference)?->user_id) : null;
        if (! $user || ! $user->can('github.publish')) {
            return Response::error('The person you\'re chatting with isn\'t allowed to publish, so they can\'t release.');
        }
        if (! method_exists(UpdateJob::class, 'release')) {
            return Response::error('This site\'s Core is too old to release from here (it needs Core 0.40).');
        }

        $package = strtolower(trim((string) $request->get('package', ''))) ?: null;
        $level = (string) $request->get('level', '');
        if ($level === '') {
            $all = GitHub::as($user, fn () => $unreleased->all());

            return Response::text($all === [] ? 'Nothing this site maintains has unreleased changes.'
                : 'Unreleased changes: '.implode('; ', array_map(fn ($i) => ($i['package'] ?? 'Core')." ({$i['changes']} change".($i['changes'] === 1 ? '' : 's').')', $all)).'.');
        }

        $canPush = GitHub::as($user, fn () => $package ? $maintainer->canPush($package) : $unreleased->canPushCore());
        if (! $canPush) {
            return Response::error('The connected GitHub account can\'t push to '.($package ?? 'Core').'\'s official repository, so it can\'t be released from here.');
        }
        if (UpdateJob::busy()) {
            return Response::error('An install or update is running. Try again when it\'s done.');
        }

        $job = UpdateJob::release($package, $level, (string) $request->get('message', ''), $user->id);

        @set_time_limit(700);
        $deadline = time() + (int) config('chat.install_wait', 600);
        while (in_array($job->refresh()->status, ['queued', 'running'], true) && time() < $deadline) {
            sleep(3);
        }
        $log = trim(mb_substr((string) $job->log, -1500));

        return match ($job->status) {
            'done' => Response::text("Released {$job->label()}. This site is on it now.\n{$log}"),
            'failed' => Response::error($log),
            default => Response::error('The updater hasn\'t finished yet. It may not be running.'),
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'package' => $schema->string()->description('The module\'s Composer package, for example tornado-engine/access. Leave out for Core.'),
            'level' => $schema->string()->enum(['patch', 'minor'])->description('patch: fixes and wording. minor: new features, or changes another site needs a step for. Leave out to list what has unreleased changes.'),
            'message' => $schema->string()->description('One line saying what changed, for the commit.'),
        ];
    }
}
