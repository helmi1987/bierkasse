<?php

namespace Tests\Feature;

use App\Mail\KassierNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UsernameChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_renames_user_and_mail_is_sent(): void
    {
        Mail::fake();
        $user = $this->user(['username' => 'alt42', 'email' => 'alt@example.test']);

        $admin = $this->admin(['username' => 'boss']);
        $this->actingAs($admin);
        $this->put(route('backend.users.username', $user), ['username' => 'neu42'])
            ->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->assertSame('neu42', $user->fresh()->username);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.username_changed']);
        Mail::assertSent(KassierNotice::class, fn (KassierNotice $m) => $m->hasTo('alt@example.test')
            && $m->noticeSubject === 'Loginname geändert'
            && in_array('alt42', $m->rows, true) && in_array('neu42', $m->rows, true) && in_array($admin->displayName(), $m->rows, true));
    }

    public function test_kassier_can_rename_self_but_not_an_admin(): void
    {
        Mail::fake();
        $kassier = $this->kassier(['username' => 'kass1', 'email' => 'k@example.test']);
        $admin = $this->admin(['username' => 'boss']);

        $this->actingAs($kassier);
        $this->put(route('backend.users.username', $kassier), ['username' => 'kass2'])->assertSessionHasNoErrors();
        $this->assertSame('kass2', $kassier->fresh()->username);

        $this->put(route('backend.users.username', $admin), ['username' => 'other'])->assertForbidden();
        $this->assertSame('boss', $admin->fresh()->username);
    }

    public function test_invalid_duplicate_and_reserved_names_are_rejected(): void
    {
        Mail::fake();
        $this->user(['username' => 'taken1']);
        $user = $this->user(['username' => 'alt42', 'email' => 'alt@example.test']);
        $this->actingAs($this->admin());

        foreach (['ab', str_repeat('x', 33), 'bad name!', 'taken1', 'TAKEN1', 'gast', 'Gast'] as $name) {
            $this->put(route('backend.users.username', $user), ['username' => $name])->assertSessionHasErrors('username');
        }
        $this->assertSame('alt42', $user->fresh()->username);
        Mail::assertNothingSent();
    }

    public function test_uppercase_is_stored_lowercase_and_unchanged_sends_nothing(): void
    {
        Mail::fake();
        $user = $this->user(['username' => 'alt42', 'email' => 'alt@example.test']);
        $this->actingAs($this->admin());

        $this->put(route('backend.users.username', $user), ['username' => '  NeuName  '])->assertSessionHasNoErrors();
        $this->assertSame('neuname', $user->fresh()->username);
        Mail::assertSentCount(1);

        $this->put(route('backend.users.username', $user), ['username' => 'NEUNAME'])->assertSessionHasNoErrors()->assertSessionHas('status');
        Mail::assertSentCount(1);
    }

    public function test_user_without_email_is_saved_without_mail(): void
    {
        Mail::fake();
        $user = $this->user(['username' => 'alt42', 'email' => null]);
        $this->actingAs($this->admin());

        $this->put(route('backend.users.username', $user), ['username' => 'neu42'])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('neu42', $user->fresh()->username);
        Mail::assertNothingSent();
    }

    public function test_mail_failure_keeps_change_and_warns(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $user = $this->user(['username' => 'alt42', 'email' => 'alt@example.test']);
        $this->actingAs($this->admin());

        $this->put(route('backend.users.username', $user), ['username' => 'neu42'])->assertSessionHas('warning');
        $this->assertSame('neu42', $user->fresh()->username);
    }

    public function test_plain_user_cannot_use_route_and_form_is_shown_to_kassier(): void
    {
        $user = $this->user(['username' => 'alt42']);
        $this->actingAs($user);
        $this->put(route('backend.users.username', $user), ['username' => 'neu42'])->assertForbidden();
        $this->assertSame('alt42', $user->fresh()->username);

        $this->actingAs($this->kassier());
        $this->get(route('backend.users.show', $user))->assertOk()->assertSee('data-testid="username-change"', false);
        $this->get(route('backend.users.show', $this->admin()))->assertOk()->assertDontSee('data-testid="username-change"', false);
    }
}
