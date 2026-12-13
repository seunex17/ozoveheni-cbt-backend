<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

test('a malformed validation error string does not prevent the login screen loading or erase unrelated session data', function () {
    $this->withSession(['errors' => 'Previous form failed.', 'workstation_preference' => 'ICT-042'])->get('/')
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Index')->where('errors', [])->where('flash.error', 'Previous form failed.'))
        ->assertSessionMissing('errors')->assertSessionHas('workstation_preference', 'ICT-042');
    $this->get('/')->assertOk();
});

test('a malformed error value is recovered without logging an administrator out or replacing a current flash message', function () {
    $admin = User::factory()->create(['status' => 'active', 'is_admin' => true]);
    $this->actingAs($admin)->withSession(['errors' => 'Old invalid value', 'error' => 'Current message'])->get('/dashboard/exam')
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Dashboard/Exams/Index')->where('flash.error', 'Current message'))
        ->assertSessionMissing('errors');
    $this->assertAuthenticatedAs($admin);
});

test('normal validation error bags retain their field messages', function () {
    $bag = (new ViewErrorBag)->put('default', new MessageBag(['name' => ['A name is required.']]));
    $this->withSession(['errors' => $bag])->get('/')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('errors.name', 'A name is required.'));
});

test('named validation error bags remain intact', function () {
    $bag = (new ViewErrorBag)->put('createStudent', new MessageBag(['level' => ['Choose a level.']]));
    $this->withSession(['errors' => $bag])->get('/')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('errors.createStudent.level', 'Choose a level.'));
});

test('other malformed error values cannot break page rendering', function (mixed $value) {
    $this->withSession(['errors' => $value])->get('/')->assertOk()->assertSessionMissing('errors');
})->with(['array' => [['name' => ['Invalid old value']]], 'number' => [123]]);
