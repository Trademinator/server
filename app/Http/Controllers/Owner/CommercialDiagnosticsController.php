<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\CommercialAudit;
use App\Domain\Commercial\CommercialHealth;
use App\Domain\Commercial\Emergency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CommercialDiagnosticsController
{
    public function __invoke(Request $request, CommercialHealth $health): View
    {
        $request->validate(['user' => 'nullable|uuid', 'category' => 'nullable|in:'.implode(',', array_keys(CommercialAudit::GROUPS)), 'status' => 'nullable|in:review,warning,unverifiable,retrying,resolved']);
        $status = $request->input('status') ?: 'review';
        $summary = Emergency::cached('commercial:diagnostic-summary', 60, fn () => DB::table('commercial_diagnostics')->where('status', '<>', 'resolved')->groupBy('status', 'severity')->selectRaw('status,severity,count(*) as total')->get()->all());
        $scope = fn ($q) => $q->when($request->input('user'), fn ($q, $id) => $q->where('user_id', $id));
        $rows = $scope(DB::table('commercial_diagnostics'))->where('status', $status)->when($request->input('category'), fn ($q, $c) => $q->where('category', $c))->latest('updated_at')->paginate(40)->withQueryString();
        $repairs = $scope(DB::table('commercial_repairs'))->latest('id')->limit(40)->get();
        $beats = DB::table('commercial_monitor')->whereIn('name', ['scheduler', 'renewals', 'worker', 'availability', 'finance'])->get();

        $audits = DB::table('commercial_monitor')->where('name', 'like', 'audit:%')->when($request->input('user'), fn ($q, $id) => $q->where('name', 'like', '%:'.$id))->orderByDesc('seen_at')->limit(12)->get();

        return view('owner.commercial.diagnostics', compact('audits', 'summary', 'rows', 'status', 'repairs', 'beats') + ['health' => $health->inspect(), 'groups' => array_keys(CommercialAudit::GROUPS)]);
    }
}
