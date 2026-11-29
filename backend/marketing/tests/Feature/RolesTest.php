<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who may do what: viewer < editor < admin < owner. */
class RolesTest extends TestCase
{
    use RefreshDatabase;

    protected array $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/register', [
            'company_name' => 'Acme', 'name' => 'Olive Owner', 'email' => 'owner@acme.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertOk()->json('token');
        $this->owner = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    /** Every request is made as whoever its token says: the guard must not remember the person of the request before. */
    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $this->app['auth']->forgetGuards();

        return parent::json($method, $uri, $data, $headers, $options);
    }

    /** A user of the company with the role, signed in: the headers to call as them. */
    protected function as(string $role): array
    {
        $this->postJson('/api/users', ['name' => ucfirst($role), 'email' => "$role@acme.com", 'password' => 'password123', 'role' => strtoupper($role)], $this->owner)->assertCreated();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/login', ['email' => "$role@acme.com", 'password' => 'password123'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    public function test_whoever_creates_a_company_owns_it_and_a_new_user_defaults_to_editor(): void
    {
        $this->getJson('/api/me', $this->owner)->assertJsonPath('user.role', 'OWNER');

        $r = $this->postJson('/api/users', ['name' => 'New', 'email' => 'new@acme.com', 'password' => 'password123'], $this->owner)->assertCreated();
        $this->assertSame('EDITOR', $r->json('role')); // able to work, not to administer
    }

    public function test_a_viewer_can_look_but_not_change_anything(): void
    {
        $v = $this->as('viewer');
        $this->postJson('/api/people', ['email' => 'lead@acme.com'], $this->owner)->assertCreated();

        $this->getJson('/api/people', $v)->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/campaigns', $v)->assertOk();
        $this->getJson('/api/history', $v)->assertOk();

        $r = $this->postJson('/api/people', ['email' => 'nope@acme.com'], $v)->assertForbidden();
        $this->assertStringContainsString('read-only', $r->json('message'));
        $this->deleteJson('/api/tags/1', [], $v)->assertForbidden();
        $this->putJson('/api/settings', [], $v)->assertForbidden();

        // what stays possible: previews (POSTs that only read), one's own account, signing out
        $this->assertNotSame(403, $this->postJson('/api/campaigns/preview', [], $v)->status());
        $this->assertNotSame(403, $this->putJson('/api/account', [], $v)->status());
        $this->postJson('/api/logout', [], $v)->assertNoContent();
    }

    public function test_an_editor_works_with_content_but_not_with_settings_connections_keys_or_users(): void
    {
        $e = $this->as('editor');

        $this->postJson('/api/people', ['email' => 'lead@acme.com'], $e)->assertCreated();
        $this->postJson('/api/tags', ['name' => 'Hot'], $e)->assertCreated();
        $this->getJson('/api/integrations', $e)->assertOk(); // a campaign picks one of the connected channels
        $this->getJson('/api/activity-logs', $e)->assertOk(); // their own
        $this->getJson('/api/history', $e)->assertOk();

        foreach ([
            ['GET', '/api/users'], ['POST', '/api/users'], ['GET', '/api/api-keys'], ['POST', '/api/api-keys'], ['GET', '/api/webhooks'],
            ['GET', '/api/config/email'], ['PUT', '/api/config/sms'], ['PUT', '/api/settings'], ['GET', '/api/integrations/providers'],
            ['POST', '/api/integrations'], ['POST', '/api/integrations/oauth/start'], ['PUT', '/api/push/settings'], ['POST', '/api/push/web-keys/rotate'],
        ] as [$method, $path]) {
            $this->json($method, $path, [], $e)->assertForbidden();
        }
    }

    public function test_an_admin_manages_the_company_but_cannot_touch_the_owner(): void
    {
        $a = $this->as('admin');
        $ownerId = User::where('email', 'owner@acme.com')->value('id');

        $this->getJson('/api/users', $a)->assertOk();
        $this->getJson('/api/api-keys', $a)->assertOk();
        $this->getJson('/api/integrations/providers', $a)->assertOk();
        $this->postJson('/api/users', ['name' => 'Ed', 'email' => 'ed@acme.com', 'password' => 'password123', 'role' => 'EDITOR'], $a)->assertCreated();
        $this->postJson('/api/users', ['name' => 'Ad', 'email' => 'ad@acme.com', 'password' => 'password123', 'role' => 'ADMIN'], $a)->assertCreated();

        // but never an owner
        $this->postJson('/api/users', ['name' => 'Ow', 'email' => 'ow@acme.com', 'password' => 'password123', 'role' => 'OWNER'], $a)->assertForbidden();
        $this->putJson("/api/users/$ownerId", ['name' => 'Hijack', 'email' => 'owner@acme.com', 'role' => 'VIEWER'], $a)->assertForbidden();
        $this->putJson("/api/users/$ownerId", ['name' => 'Hijack', 'email' => 'owner@acme.com', 'password' => 'newpassword1'], $a)->assertForbidden(); // not even the password
        $this->deleteJson("/api/users/$ownerId", [], $a)->assertForbidden();
        $this->assertSame(Role::Owner, User::findOrFail($ownerId)->role);
    }

    public function test_the_owner_can_hand_over_ownership_but_a_company_always_has_one_and_nobody_changes_their_own_role(): void
    {
        $this->as('admin');
        $adminId = User::where('email', 'admin@acme.com')->value('id');
        $ownerId = User::where('email', 'owner@acme.com')->value('id');
        $edit = fn (int $id, string $name, string $email, string $role) => $this->putJson("/api/users/$id", ['name' => $name, 'email' => $email, 'role' => $role], $this->owner);

        $edit($ownerId, 'Olive Owner', 'owner@acme.com', 'ADMIN')->assertStatus(422); // nobody changes their own role

        $edit($adminId, 'Admin', 'admin@acme.com', 'OWNER')->assertOk()->assertJsonPath('role', 'OWNER'); // a second owner
        $this->assertSame(2, User::where('company_id', User::find($ownerId)->company_id)->where('role', 'OWNER')->count());

        $edit($adminId, 'Admin', 'admin@acme.com', 'EDITOR')->assertOk()->assertJsonPath('role', 'EDITOR'); // and back: still one owner left

        // the only owner cannot be demoted or removed by anyone else either (an admin cannot, and the owner cannot do it to themselves)
        $this->deleteJson("/api/users/$ownerId", [], $this->owner)->assertStatus(422);
    }

    public function test_roles_cannot_be_invented_or_set_through_the_sign_up(): void
    {
        $this->postJson('/api/users', ['name' => 'X', 'email' => 'x@acme.com', 'password' => 'password123', 'role' => 'superuser'], $this->owner)->assertStatus(422);

        // registering always makes an owner of the new company, whatever the request says
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/register', ['company_name' => 'Other', 'name' => 'Pat', 'email' => 'pat@other.com', 'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'VIEWER'])->assertOk()->assertJsonPath('user.role', 'OWNER');
    }

    public function test_a_role_change_is_part_of_the_users_history(): void
    {
        $this->as('editor');
        $id = User::where('email', 'editor@acme.com')->value('id');
        $this->putJson("/api/users/$id", ['name' => 'Editor', 'email' => 'editor@acme.com', 'role' => 'VIEWER'], $this->owner)->assertOk();

        $this->assertSame(Role::Viewer, User::find($id)->role);
        $this->assertDatabaseHas('users_history', ['id' => $id, 'role' => 'VIEWER']);
    }
}
