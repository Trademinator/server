<?php

use App\Domain\Commercial\DocumentAcceptance;
use App\Models\User;

test('profile page is displayed', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/settings/profile')->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->put('/settings/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings/profile');

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email)->toBe('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->put('/settings/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings/profile');

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete('/settings/profile', [
            'orders_acknowledged' => '1',
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $this->assertGuest();
    expect($user->fresh()->commercial_closed_at)->not->toBeNull();
    $this->assertDatabaseHas('commercial_closures', ['user_id' => $user->getKey()]);
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/settings/profile')
        ->delete('/settings/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect('/settings/profile');

    expect($user->fresh())->not->toBeNull();
});

test('profile save records all disclosures and removes the warning after reload', function () {
    $user = User::factory()->create();
    $accept = array_combine(DocumentAcceptance::LIVE,
        array_map(DocumentAcceptance::digest(...), DocumentAcceptance::LIVE));

    $this->actingAs($user)->get('/settings/profile')
        ->assertSee('Action required: trading disclosures not accepted');
    $this->put('/settings/profile', ['name' => $user->name, 'email' => $user->email, 'accept' => $accept])
        ->assertSessionHasNoErrors()->assertRedirect('/settings/profile');

    foreach ($accept as $document => $digest) {
        $this->assertDatabaseHas('commercial_acceptances', ['user_id' => $user->getKey(), 'document' => $document, 'digest' => $digest]);
    }
    $this->get('/settings/profile')->assertSee('All current disclosures have been accepted.')
        ->assertDontSee('Action required: trading disclosures not accepted');
});

test('partial or outdated disclosure acceptance does not save profile changes', function (array $documents) {
    $user = User::factory()->create();
    $originalName = $user->name;
    $accept = [];
    foreach ($documents as $document) {
        $accept[$document] = DocumentAcceptance::digest($document);
    }
    if (count($documents) === 3) {
        $accept['risk'] = 'outdated';
    }

    $this->actingAs($user)->from('/settings/profile')->put('/settings/profile', [
        'name' => 'Should not be saved', 'email' => $user->email, 'accept' => $accept,
    ])->assertSessionHasErrors('accept.risk')->assertRedirect('/settings/profile');

    expect($user->fresh()->name)->toBe($originalName);
    $this->assertDatabaseMissing('commercial_acceptances', ['user_id' => $user->getKey()]);
})->with([['documents' => ['terms', 'privacy']], ['documents' => ['terms', 'privacy', 'risk']]]);
