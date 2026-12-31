<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\ServerOptionLabels;
use App\Domain\Operations\ServerOptionRules;
use App\Domain\Operations\ServerOptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class ServerSettingsController extends Controller
{
    public function index(PlatformRegistry $registry): View
    {
        $state = $registry->snapshot(true);
        $saved = ServerOptions::open($state['server_options']);
        [, $groups] = ServerOptions::resolve([]);
        $defaults = array_merge(...array_values($groups));
        $sections = [];
        $changedCount = 0;
        if (isset($state['policy']['news_baseline'])) {
            $saved['NEWS_BASELINE'] = $state['policy']['news_baseline']['enabled'];
        }
        foreach (ServerOptionLabels::SECTIONS as $group => $fields) {
            foreach ($fields as $key => [$label, $description]) {
                $default = $defaults[$key];
                $private = in_array($key, ServerOptions::PRIVATE_FIELDS, true);
                $overridden = array_key_exists($key, $saved);
                $current = $overridden ? $saved[$key] : $default;
                $bounds = ServerOptionRules::bounds($key, $default);
                $choice = $this->display($key, $current);
                $baseline = $this->display($key, $default);
                $changed = $bounds && is_numeric($current) ? (float) $default !== (float) $current : $choice !== $baseline;
                $changedCount += (int) $changed;
                $sections[$group][$key] = [
                    'label' => $label,
                    'description' => $description,
                    'changed' => $changed,
                    'default' => $baseline,
                    'saved' => $overridden,
                    'value' => $private ? '' : $choice,
                    'private' => $private,
                    'choices' => ServerOptionRules::choices($key, $default),
                    'bounds' => $bounds,
                    'step' => ServerOptionRules::decimal($key, $default) ? 'any' : '1',
                    'pattern' => ServerOptionRules::pattern($key),
                    'outside' => $bounds && (! is_numeric($current) || $current < $bounds[0] || $current > $bounds[1]),
                ];
            }
        }

        return view('owner.server-settings', ['sections' => $sections, 'revision' => $state['revision'], 'changedCount' => $changedCount, 'total' => count($defaults)]);
    }

    private function display(string $key, mixed $value): string
    {
        if ($key === 'REVERSE_PROXY_ENABLED' && $value !== null) {
            return filter_var($value, FILTER_VALIDATE_BOOL) ? 'true' : 'false';
        }
        if ($key === 'ACTION_SYSLOG_FACILITY' && $value === LOG_LOCAL0) {
            return 'local0';
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    public function update(Request $request, PlatformRegistry $registry): RedirectResponse
    {
        $key = $request->input('key');
        $revision = $request->input('revision');
        $operation = $request->input('operation');
        abort_unless(is_string($key) && is_scalar($revision) && ctype_digit((string) $revision) && in_array($operation, ['save', 'reset'], true), 422);
        try {
            $registry->updateServerOption($key, $request->input('value'), $operation === 'reset', (int) $revision, $request->user()->user_id);
        } catch (ValidationException $e) {
            // Never flash submitted values or include a secret in the URL.
            return to_route('owner.server-settings')->withErrors($e->errors())->with('editing', $key);
        }

        return to_route('owner.server-settings')->withFragment('option-'.$key)->with('editing', $key)->with('status', 'Saved '.$key.'. Restart long-running workers and run the usual platform release checks.');
    }
}
