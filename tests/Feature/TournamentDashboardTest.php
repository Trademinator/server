<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

it('requires owner access for all tournament dashboards and news details', function () {
    $paths = [
        '/owner/tournaments/categories/market-action',
        '/owner/tournaments/categories/market-outcome',
        '/owner/tournaments/categories/news-relevance',
        '/owner/tournaments/categories/news-outcome',
        '/owner/tournaments/news-outcome/1',
        '/owner/tournaments/news-relevance/en/headline',
    ];
    foreach ($paths as $path) {
        $this->get($path)->assertRedirect('/login');
    }
    $this->actingAs(User::factory()->create());
    foreach ($paths as $path) {
        $this->get($path)->assertForbidden();
    }
});

it('offers four tournament drill-down cards and renders empty categories', function () {
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->user_id]);
    $this->actingAs($owner)->get('/owner/tournaments')
        ->assertOk()->assertSee('Tournament dashboard')->assertSee('News Relevance')
        ->assertSee('News Outcome')->assertSee('Market Action')->assertSee('Market Outcome');
    foreach (['market-action', 'market-outcome', 'news-relevance', 'news-outcome'] as $category) {
        $this->get("/owner/tournaments/categories/$category")->assertOk();
    }
    $this->get('/owner/tournaments/categories/missing')->assertNotFound();
    $this->get('/owner/tournaments/news-outcome/1')->assertNotFound();
    $this->get('/owner/tournaments/news-relevance/en/headline')->assertNotFound();

    DB::table('news_intake_state')->insert([
        'key' => 'fit:en:headline',
        'value' => json_encode(['rows' => 200, 'held' => 50, 'winner' => 'naive_bayes',
            'candidates' => ['naive_bayes' => ['precision' => .93, 'recall' => .8, 'f1' => .86]]]),
    ]);
    $this->get('/owner/tournaments/categories/news-relevance')->assertOk()->assertSee('naive_bayes');
    $this->get('/owner/tournaments/news-relevance/en/headline')->assertOk()->assertSee('93.00%');
});
