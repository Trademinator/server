<?php

namespace App\Domain\Commercial;

use App\Domain\Operations\ActionLog;
use Closure;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CommercialSettings
{
    public const MODES = ['development' => 'Development', 'private_beta' => 'Private beta', 'public_beta' => 'Public beta', 'production' => 'Production'];

    public function __construct(private readonly ActionLog $log) {}

    public static function creditsStarted(): bool
    {
        return DB::table('commercial_settings')->where('id', 1)->whereNotNull('credits_started_at')->exists();
    }

    public function current(): object
    {
        return DB::table('commercial_settings')->where('id', 1)->firstOrFail();
    }

    /**
     * Serialize edits across nodes. One revision identifies both the audit
     * entry and the shared catalogue cache namespace after commit.
     *
     * @param  Closure(object): array<string,mixed>  $write
     */
    public function change(int $expectedRevision, string $action, string $actorId, Closure $write): void
    {
        DB::transaction(function () use ($expectedRevision, $action, $actorId, $write): void {
            $current = DB::table('commercial_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if ((int) $current->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => 'Commercial settings changed in another session. Reload and review the latest values before saving.']);
            }
            $details = $write($current);
            $revision = $expectedRevision + 1;
            DB::table('commercial_settings')->where('id', 1)->update(['revision' => $revision, 'updated_at' => now()]);
            DB::table('commercial_audit')->insert(['revision' => $revision, 'actor_id' => $actorId, 'action' => $action,
                'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        });
        $this->log->write('commercial.'.$action, ['actor_id' => $actorId, 'outcome' => 'completed']);
    }

    /** @param array<string, mixed> $data */
    public function configure(string $actorId, array $data): void
    {
        if ((bool) ($data['tax_inclusive'] ?? false)) {
            throw ValidationException::withMessages(['tax_inclusive' => 'Credit package prices exclude tax. Configure effective tax rules in Billing.']);
        }
        $this->change((int) $data['revision'], 'settings.updated', $actorId, function (object $settings) use ($data): array {
            if ($settings->mode !== $data['mode'] && ($data['confirm_mode'] ?? '') !== $data['mode']) {
                throw ValidationException::withMessages(['confirm_mode' => 'Confirm the new commercial mode by typing its code.']);
            }
            $codes = $data['currencies'];
            $default = $data['default_currency'];
            if (! in_array('USD', $codes, true)) {
                throw ValidationException::withMessages(['currencies' => 'USD must remain available internationally.']);
            }
            if (! in_array($default, $codes, true)) {
                throw ValidationException::withMessages(['default_currency' => 'The default currency must be enabled.']);
            }
            if ($default !== $settings->default_currency) {
                $prices = DB::table('commercial_credit_packages as p')->join('commercial_credit_prices as v', function (JoinClause $join): void {
                    $join->on('p.slug', '=', 'v.package_slug')->on('p.current_version', '=', 'v.version');
                })->pluck('v.prices', 'p.slug');
                foreach ($prices as $slug => $json) {
                    if (! isset(json_decode($json, true, flags: JSON_THROW_ON_ERROR)[$default])) {
                        throw ValidationException::withMessages(['default_currency' => "Add {$default} prices to {$slug} before switching the default."]);
                    }
                }
            }
            $before = (array) $settings;
            $before['country_mappings'] = DB::table('commercial_currencies')->pluck('billing_countries', 'code')->all();
            $before['currencies'] = DB::table('commercial_currencies')->where('enabled', true)->orderBy('code')->pluck('code')->all();
            DB::table('commercial_currencies')->whereNotIn('code', $codes)->update(['enabled' => false]);
            DB::table('commercial_currencies')->upsert(array_map(fn (string $code): array => ['code' => $code, 'enabled' => true], $codes), ['code'], ['enabled']);
            $mappings = $data['country_mappings'] ?? [];
            foreach ($mappings as $code => $countries) {
                if (! in_array($code, $codes, true) || ($code === 'USD' && $countries !== [])) {
                    throw ValidationException::withMessages(['country_mappings' => 'Map enabled currencies only; USD is available internationally.']);
                }
                DB::table('commercial_currencies')->where('code', $code)->update(['billing_countries' => json_encode(array_values(array_unique($countries)), JSON_THROW_ON_ERROR)]);
            }
            unset($data['revision'], $data['confirm_mode'], $data['currencies'], $data['country_mappings']);
            DB::table('commercial_settings')->where('id', 1)->update($data);

            return ['before' => $before, 'after' => [...$data, 'currencies' => $codes, 'country_mappings' => DB::table('commercial_currencies')->pluck('billing_countries', 'code')->all()]];
        });
    }
}
