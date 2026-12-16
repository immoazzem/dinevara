<?php

use App\Modules\Identity\Livewire\Login;
use App\Modules\Identity\Models\User;
use Database\Seeders\FoundationSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
});

test('staff can log in with email and password and reach the dashboard', function () {
    Livewire::test(Login::class)
        ->set('email', 'owner@dhaka-darbar.test')
        ->set('password', 'password')
        ->call('login')
        ->assertRedirect(route('staff.dashboard'));

    $this->assertAuthenticated();
    $this->get(route('staff.dashboard'))
        ->assertOk()
        ->assertJsonPath('tenant', 'dhaka-darbar')
        ->assertJsonPath('acting_role', 'owner');
});

test('wrong password is rejected', function () {
    Livewire::test(Login::class)
        ->set('email', 'owner@dhaka-darbar.test')
        ->set('password', 'not-the-password')
        ->call('login')
        ->assertHasErrors('email');

    $this->assertGuest();
});

test('staff can log out', function () {
    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();

    $this->actingAs($owner)
        ->post(route('logout'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

test('guests cannot reach staff surfaces', function () {
    $this->get(route('staff.dashboard'))->assertRedirect(route('login'));
});
