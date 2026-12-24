<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Operations\PlatformRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class WorkerPolicyController extends Controller
{
    public function update(Request $request, PlatformRegistry $registry): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'scope' => ['required', 'in:global,host'],
            'host' => ['required_if:scope,host', 'string', 'regex:/^[a-z0-9_-]{1,128}$/D'],
            'policy' => ['required', 'array'],
            'policy.settings' => ['required_if:scope,global', 'array'],
            'policy.pools' => ['required_if:scope,global', 'array'],
            'policy.pools.*' => ['array'],
            'policy.queues' => ['required_if:scope,host', 'array'],
            'policy.queues.*' => ['array'],
            'policy.php' => ['required_if:scope,host', 'integer'],
            'policy.ip' => ['nullable', 'ip'],
        ]);
        $registry->savePolicy($request->input('policy'), (int) $data['revision'], $data['scope'] === 'host' ? $data['host'] : null);

        return to_route('owner.queue-backlog')->with('status', 'Worker settings saved. The next invocation will use the new values.');
    }
}
