<?php

namespace Tests\Feature\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class TeamInvitationTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_invitations_can_be_created(): void
    {
        Notification::fake();

        $owner = User::factory()->create();
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $this->actingAs($owner);

        Livewire::test('pages::teams.invite-member-modal', ['team' => $team])
            ->set('inviteEmail', 'invited@example.com')
            ->set('inviteRole', TeamRole::Member->value)
            ->call('createInvitation')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('team_invitations', [
            'team_id' => $team->id,
            'email' => 'invited@example.com',
            'role' => TeamRole::Member->value,
        ]);
    }

    public function test_team_invitations_cannot_be_created_by_members(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $team->members()->attach($member, ['role' => TeamRole::Member->value]);

        $this->actingAs($member);

        Livewire::test('pages::teams.invite-member-modal', ['team' => $team])
            ->set('inviteEmail', 'invited@example.com')
            ->set('inviteRole', TeamRole::Member->value)
            ->call('createInvitation')
            ->assertForbidden();
    }

    public function test_team_invitations_can_be_cancelled_by_owner(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'invited_by' => $owner->id,
        ]);

        $this->actingAs($owner);

        Livewire::test('pages::teams.cancel-invitation-modal', ['team' => $team])
            ->set('invitationCode', $invitation->code)
            ->call('cancelInvitation')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('team_invitations', [
            'id' => $invitation->id,
        ]);
    }

    public function test_team_invitations_can_be_accepted(): void
    {
        $owner = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'email' => 'invited@example.com',
            'role' => TeamRole::Member,
            'invited_by' => $owner->id,
        ]);

        $this->actingAs($invitedUser);

        $response = Livewire::test('pages::teams.pending-invitations-modal')
            ->call('acceptInvitation', $invitation->code);

        $response->assertRedirect(route('dashboard'));

        $this->assertTrue(session('team-invitation-accepted'));

        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertTrue($invitedUser->fresh()->belongsToTeam($team));
        $this->assertSame($team->id, $invitedUser->fresh()->current_team_id);
    }

    public function test_accepted_team_invitations_cannot_be_accepted_again(): void
    {
        $owner = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->accepted()->create([
            'team_id' => $team->id,
            'email' => 'invited@example.com',
            'invited_by' => $owner->id,
        ]);

        $this->actingAs($invitedUser);

        Livewire::test('pages::teams.pending-invitations-modal')
            ->call('acceptInvitation', $invitation->code)
            ->assertStatus(404);
    }

    public function test_accepted_invitation_toast_is_shown_on_the_dashboard(): void
    {
        $user = User::factory()->create();

        session()->flash('team-invitation-accepted', true);

        $this->actingAs($user);

        Livewire::test('pages::teams.pending-invitations-modal')
            ->assertDispatched('toast-show');
    }

    public function test_pending_invitations_excludes_expired_invitations_without_deleting_them(): void
    {
        $owner = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $team = Team::factory()->create(['name' => 'Expired Team']);

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->expired()->create([
            'team_id' => $team->id,
            'email' => 'invited@example.com',
            'invited_by' => $owner->id,
        ]);

        $this->actingAs($invitedUser);

        Livewire::test('pages::teams.pending-invitations-modal')
            ->assertDontSee('Expired Team');

        $this->assertDatabaseHas('team_invitations', [
            'id' => $invitation->id,
        ]);
    }

    public function test_team_invitations_cannot_be_accepted_by_user_that_wasnt_invited(): void
    {
        $owner = User::factory()->create();
        $uninvitedUser = User::factory()->create(['email' => 'uninvited@example.com']);
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'email' => 'invited@example.com',
            'invited_by' => $owner->id,
        ]);

        $this->actingAs($uninvitedUser);

        $response = Livewire::test('pages::teams.pending-invitations-modal')
            ->call('acceptInvitation', $invitation->code);

        $response->assertHasErrors(['invitation']);

        $this->assertFalse($uninvitedUser->fresh()->belongsToTeam($team));
    }

    public function test_expired_invitations_cannot_be_accepted(): void
    {
        $owner = User::factory()->create();
        $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->expired()->create([
            'team_id' => $team->id,
            'email' => 'invited@example.com',
            'invited_by' => $owner->id,
        ]);

        $this->actingAs($invitedUser);

        $response = Livewire::test('pages::teams.pending-invitations-modal')
            ->call('acceptInvitation', $invitation->code);

        $response->assertHasErrors(['invitation']);

        $this->assertFalse($invitedUser->fresh()->belongsToTeam($team));
    }

    public function test_owner_invitations_cannot_be_created(): void
    {
        Notification::fake();

        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $team = Team::factory()->create();

        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);

        $this->actingAs($admin);

        Livewire::test('pages::teams.invite-member-modal', ['team' => $team])
            ->set('inviteEmail', 'invited@example.com')
            ->set('inviteRole', TeamRole::Owner->value)
            ->call('createInvitation')
            ->assertHasErrors(['inviteRole']);

        $this->assertDatabaseMissing('team_invitations', ['email' => 'invited@example.com']);
    }
}
