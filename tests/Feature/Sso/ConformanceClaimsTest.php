<?php

namespace Tests\Feature\Sso;

use App\Models\User;
use Tests\Support\OAuthFlow;
use Tests\TestCase;

class ConformanceClaimsTest extends TestCase
{
    use OAuthFlow;

    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_profile_scope_adds_the_standard_name_claims(): void
    {
        $user = User::factory()->student()->create([
            'first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'middle_name' => 'Santos', 'email' => 'j@b.test',
        ]);
        $tokens = $this->tokensFor($user);

        $idToken = $this->claims($tokens['id_token']);
        $info = $this->getJson('/userinfo', $this->bearer($tokens['access_token']))->assertOk()->json();

        foreach ([$idToken, $info] as $claims) {
            $this->assertSame('Juan', $claims['given_name']);
            $this->assertSame('Dela Cruz', $claims['family_name']);
            $this->assertSame('Santos', $claims['middle_name']);
            $this->assertIsInt($claims['updated_at']);
            $this->assertSame($user->updated_at->getTimestamp(), $claims['updated_at']);
            $this->assertSame('Juan Dela Cruz', $claims['name']);
            $this->assertSame($user->username, $claims['preferred_username']);
        }
        $this->assertArrayNotHasKey('user_profile', $idToken);
        $this->assertArrayHasKey('user_profile', $info);
    }

    public function test_empty_names_are_left_out_not_sent_as_null(): void
    {
        $this->seed();
        $admin = User::whereRaw('LOWER(username) = ?', ['admin'])->firstOrFail();
        $admin->update(['must_change_password' => false]);
        $tokens = $this->tokensFor($admin);

        $info = $this->getJson('/userinfo', $this->bearer($tokens['access_token']))->assertOk()->json();

        foreach ([$this->claims($tokens['id_token']), $info] as $claims) {
            $this->assertArrayNotHasKey('given_name', $claims);
            $this->assertArrayNotHasKey('family_name', $claims);
            $this->assertArrayNotHasKey('middle_name', $claims);
            $this->assertSame('admin', $claims['name']);
        }
    }

    public function test_existing_claims_keep_their_names_and_shapes(): void
    {
        $user = User::factory()->student()->withRole('STUDENT')->create();
        $tokens = $this->tokensFor($user);

        $info = $this->getJson('/userinfo', $this->bearer($tokens['access_token']))->assertOk()->json();

        $this->assertSame($user->id, $info['user_id']);
        $this->assertSame('Student', $info['user_type']);
        $this->assertSame(['STUDENT'], $info['roles']);
        $this->assertSame(
            ['first_name', 'last_name', 'middle_name', 'middle_initial', 'studentNo'],
            array_keys($info['user_profile']),
        );
        $id = $this->claims($tokens['id_token']);
        $this->assertSame(['STUDENT'], $id['roles']);
        $this->assertSame('Student', $id['user_type']);
    }

    public function test_email_verified_is_not_claimed(): void
    {
        $tokens = $this->tokensFor(User::factory()->create());

        $this->assertArrayNotHasKey('email_verified', $this->claims($tokens['id_token']));
        $this->getJson('/userinfo', $this->bearer($tokens['access_token']))->assertJsonMissingPath('email_verified');
    }

    public function test_discovery_declares_claims_and_unsupported_features(): void
    {
        $body = $this->getJson('/.well-known/openid-configuration')->assertOk()->json();

        $this->assertSame(
            ['sub', 'iss', 'aud', 'exp', 'iat', 'auth_time', 'nonce', 'sid', 'name', 'given_name', 'family_name',
                'middle_name', 'preferred_username', 'updated_at', 'email', 'roles', 'user_type'],
            $body['claims_supported'],
        );
        $this->assertFalse($body['request_parameter_supported']);
        $this->assertFalse($body['request_uri_parameter_supported']);
        $this->assertFalse($body['claims_parameter_supported']);
        $this->assertArrayNotHasKey('request_object_signing_alg_values_supported', $body);
    }

    public function test_userinfo_accepts_the_token_in_a_post_body(): void
    {
        $tokens = $this->tokensFor(User::factory()->create());
        $sub = $this->claims($tokens['id_token'])['sub'];

        $this->post('/userinfo', ['access_token' => $tokens['access_token']])
            ->assertOk()
            ->assertJsonPath('sub', $sub)
            ->assertHeader('Cache-Control');
    }

    public function test_userinfo_prefers_the_header_over_the_body_field(): void
    {
        $tokens = $this->tokensFor(User::factory()->create());

        $this->post('/userinfo', ['access_token' => 'garbage'], $this->bearer($tokens['access_token']))->assertOk();
    }

    public function test_userinfo_does_not_accept_the_token_in_the_query_string(): void
    {
        $tokens = $this->tokensFor(User::factory()->create());
        $query = '?access_token='.urlencode($tokens['access_token']);

        $this->get('/userinfo'.$query)->assertStatus(401);
        $this->post('/userinfo'.$query)->assertStatus(401);
    }

    public function test_userinfo_sub_matches_the_id_token_sub(): void
    {
        $tokens = $this->tokensFor(User::factory()->create());

        $this->getJson('/userinfo', $this->bearer($tokens['access_token']))
            ->assertJsonPath('sub', $this->claims($tokens['id_token'])['sub']);
    }
}
