<?php

namespace Tests\Feature\Api;

use App\Models\ApiAuditLog;
use App\Models\User;
use App\Sso\Api\SensitiveDataMasker;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\Support\OAuthFlow;
use Tests\TestCase;

class AuditLogRedactionTest extends TestCase
{
    use OAuthFlow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    /** @return array{0: User, 1: array} */
    private function adminTokens(): array
    {
        $icto = User::factory()->adminType()->withRole('ICTO_ADMIN')->create();
        $app = $this->registerApp(['scopes' => 'openid profile email sso.admin']);

        return [$icto, $this->tokensFor($icto, $app, 'openid profile email sso.admin')];
    }

    public function test_every_api_call_is_recorded_with_user_and_app(): void
    {
        [$icto, $tokens] = $this->adminTokens();

        $this->withToken($tokens['access_token'])->withHeader('User-Agent', 'audit-test')->getJson('/api/v1/user/me')->assertOk();

        $row = ApiAuditLog::where('endpoint', '/api/v1/user/me')->firstOrFail();
        $this->assertSame('GET', $row->http_method);
        $this->assertSame(200, $row->status_code);
        $this->assertSame('success', $row->status);
        $this->assertSame($icto->id, (int) $row->user_id);
        $this->assertSame($tokens['client']->id, $row->client_id);
        $this->assertNotEmpty($row->ip_address);
        $this->assertSame('audit-test', $row->user_agent);
        $this->assertNull($row->request_body);
        $this->assertSame('Profile loaded.', $row->message);

        $this->withToken($tokens['access_token'])->getJson('/api/v1/admin/user/999999')->assertStatus(404);
        $error = ApiAuditLog::where('status_code', 404)->firstOrFail();
        $this->assertSame('error', $error->status);
        $this->assertSame('NOT_FOUND', $error->error_code);
    }

    public function test_secrets_never_reach_the_audit_trail(): void
    {
        [, $tokens] = $this->adminTokens();

        $secret = $this->withToken($tokens['access_token'])->postJson('/api/v1/client', [
            'name' => 'Audited', 'redirectUris' => ['https://a.test/cb'], 'password' => 'hunter2-hunter2',
        ])->assertOk()->json('data.clientSecret');

        $row = ApiAuditLog::where('http_method', 'POST')->firstOrFail();
        $this->assertStringContainsString('"clientSecret":"***"', $row->response_body);
        $this->assertStringNotContainsString($secret, $row->response_body);
        $this->assertStringContainsString('"password":"***"', $row->request_body);
        $this->assertStringNotContainsString('hunter2', $row->request_body);

        $temporary = $this->withToken($tokens['access_token'])->postJson('/api/v1/admin/user', [
            'userType' => 'Student', 'studentNumber' => '2026-777', 'email' => 's@bulsu.test', 'firstName' => 'S', 'lastName' => 'T',
        ])->json('data.temporaryPassword');
        $this->assertNotEmpty($temporary);
        $this->assertStringNotContainsString($temporary, ApiAuditLog::orderByDesc('id')->first()->response_body);
    }

    public function test_personal_details_never_reach_the_audit_trail(): void
    {
        [, $tokens] = $this->adminTokens();
        $person = [
            'userType' => 'Student', 'studentNumber' => '2026-424242', 'username' => 'jdc-login-77',
            'email' => 'juanito.delacruz@bulsu.test', 'firstName' => 'Juanito', 'middleName' => 'Santoseno',
            'middleInitial' => 'Zq.', 'lastName' => 'Delacruzado', 'suffix' => 'Jrx',
        ];

        $id = $this->withToken($tokens['access_token'])->postJson('/api/v1/admin/user', $person)->assertOk()->json('data.id');
        $this->withToken($tokens['access_token'])->getJson('/api/v1/admin/user/all?q=Delacruzado')->assertOk()->assertJsonPath('data.items.0.id', $id);
        // The activity texts listed here name the account ("Created account jdc-login-77").
        $this->withToken($tokens['access_token'])->getJson('/api/v1/admin/logs')->assertOk();

        $rows = ApiAuditLog::whereIn('endpoint', ['/api/v1/admin/user', '/api/v1/admin/user/all', '/api/v1/admin/logs'])->orderBy('id')->get();
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $stored = $row->request_body.' '.$row->response_body.' '.$row->message;
            foreach (['juanito', 'Juanito', 'Santoseno', 'Zq.', 'Delacruzado', 'Jrx', 'jdc-login-77', '2026-424242'] as $personal) {
                $this->assertStringNotContainsString($personal, $stored, "{$row->endpoint} keeps {$personal}");
            }
        }

        [$created, $listed] = [json_decode($rows[0]->response_body, true)['data'], json_decode($rows[1]->response_body, true)['data']['items'][0]];
        foreach ([$created, $listed] as $user) {
            $this->assertSame($id, $user['id']);
            $this->assertSame(['STUDENT'], $user['roles']);
            $this->assertSame('Student', $user['userType']);
            $this->assertTrue($user['enabled']);
            $this->assertSame('***', $user['email']);
        }
        $this->assertSame('Student', json_decode($rows[0]->request_body, true)['userType']);
        $this->assertSame('User created.', $rows[0]->message);
    }

    public function test_a_profile_object_is_masked_whole_and_ids_roles_and_app_details_stay(): void
    {
        $masked = (new SensitiveDataMasker)->mask(json_encode([
            'id' => 5, 'userId' => 7, 'clientId' => 'c-1', 'clientName' => 'Library', 'roles' => ['ADMIN'], 'userType' => 'Employee',
            'locked' => false, 'redirectUris' => ['https://l.test/cb'], 'createdAt' => '2026-12-12T00:00:00+00:00',
            'Preferred_Username' => 'x', 'given-name' => 'x', 'FAMILY_NAME' => 'x', 'student_no' => 'x', 'employeeNo' => 'x',
            'ip_address' => 'x', 'userAgent' => 'x', 'name' => 'x',
            'nested' => [['user_profile' => ['first_name' => 'Ana', 'studentNo' => '2026-1']]],
        ]));

        $this->assertSame('{"id":5,"userId":7,"clientId":"c-1","clientName":"Library","roles":["ADMIN"],"userType":"Employee",'
            .'"locked":false,"redirectUris":["https://l.test/cb"],"createdAt":"2026-12-12T00:00:00+00:00",'
            .'"Preferred_Username":"***","given-name":"***","FAMILY_NAME":"***","student_no":"***","employeeNo":"***",'
            .'"ip_address":"***","userAgent":"***","name":"***","nested":[{"user_profile":"***"}]}', $masked);
    }

    public function test_unauthenticated_calls_are_recorded_too(): void
    {
        $this->getJson('/api/v1/user/me')->assertStatus(401);

        $row = ApiAuditLog::firstOrFail();
        $this->assertNull($row->user_id);
        $this->assertNull($row->client_id);
        $this->assertSame(401, $row->status_code);
        $this->assertSame('UNAUTHORIZED', $row->error_code);
    }

    public function test_refused_and_not_found_calls_are_recorded_without_their_request_body(): void
    {
        [, $tokens] = $this->adminTokens();
        ApiAuditLog::query()->delete();
        $body = ['name' => 'Typed by anyone', 'note' => str_repeat('x', 500)];

        $this->postJson('/api/v1/client', $body)->assertStatus(401);
        $this->postJson('/api/v1/nothing-here', $body)->assertStatus(404);
        $this->withToken($tokens['access_token'])->putJson('/api/v1/admin/user/999999', $body)->assertStatus(404);

        $rows = ApiAuditLog::orderBy('id')->get();
        $this->assertSame([401, 404, 404], $rows->pluck('status_code')->all());
        $this->assertSame([null, null, null], $rows->pluck('request_body')->all());

        // A call that was handled keeps its (masked) body.
        $this->withToken($tokens['access_token'])->postJson('/api/v1/client', ['name' => 'Kept', 'redirectUris' => ['https://k.test/cb']])->assertOk();
        $this->assertStringContainsString('"redirectUris":["https://k.test/cb"]', ApiAuditLog::orderByDesc('id')->first()->request_body);
    }

    public function test_cors_preflight_checks_are_not_recorded(): void
    {
        config(['sso.rate_limit.api_per_minute' => 3]);
        $preflight = ['HTTP_ORIGIN' => 'https://elsewhere.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'];

        for ($i = 0; $i < 10; $i++) {
            $this->call('OPTIONS', '/api/v1/admin/user', [], [], [], $preflight)->assertNoContent();
        }
        $this->assertSame(0, ApiAuditLog::count());

        // An ordinary OPTIONS call is a call like any other.
        $this->call('OPTIONS', '/api/v1/user/me');
        $this->assertSame(1, ApiAuditLog::where(['endpoint' => '/api/v1/user/me', 'http_method' => 'OPTIONS'])->count());
    }

    public function test_calls_refused_by_the_rate_limit_are_not_recorded(): void
    {
        config(['sso.rate_limit.api_per_minute' => 3]);

        for ($i = 1; $i <= 3; $i++) {
            $this->postJson('/api/v1/client', ['a' => 'b'])->assertStatus(401);
            $this->assertSame($i, ApiAuditLog::count());
        }
        $this->postJson('/api/v1/client', ['a' => str_repeat('b', 5000)])->assertStatus(429);
        $this->getJson('/api/v1/nothing-here')->assertStatus(429);

        $this->assertSame(3, ApiAuditLog::count());
        $this->assertSame(0, ApiAuditLog::where('status_code', 429)->count());
    }

    public function test_the_masker_hides_keys_at_any_depth_and_omits_non_json(): void
    {
        $masker = new SensitiveDataMasker;

        $masked = $masker->mask('{"a":{"Refresh_Token":"x","list":[{"id-token":"y","ok":1}]},"new-password":"z","Authorization":"Bearer q","temporaryPassword":"t"}');
        $this->assertSame('{"a":{"Refresh_Token":"***","list":[{"id-token":"***","ok":1}]},"new-password":"***","Authorization":"***","temporaryPassword":"***"}', $masked);
        $this->assertSame('[non-JSON body omitted]', $masker->mask('grant_type=password&password=x'));
        $this->assertSame('[non-JSON body omitted]', $masker->mask('12'));
        $this->assertNull($masker->mask(null));
        $this->assertSame(10000, strlen($masker->mask('{"a":"'.str_repeat('b', 20000).'"}')));
    }
    public function test_unmatched_api_paths_and_methods_are_recorded_once(): void
    {
        $this->getJson('/api/v1/nope')->assertStatus(404);
        $this->assertSame(1, ApiAuditLog::where('endpoint', '/api/v1/nope')->where('status_code', 404)->count());

        $this->postJson('/api/v1/user/me')->assertStatus(405);
        $this->assertSame(1, ApiAuditLog::where('endpoint', '/api/v1/user/me')->where('status_code', 405)->count());

        $this->getJson('/api')->assertStatus(404);
        $this->assertSame(1, ApiAuditLog::where('endpoint', '/api')->count());
    }

    public function test_a_normal_call_is_one_row_and_web_pages_are_not_recorded(): void
    {
        [, $tokens] = $this->adminTokens();
        ApiAuditLog::query()->delete();

        $this->withToken($tokens['access_token'])->getJson('/api/v1/user/me')->assertOk();
        $this->assertSame(1, ApiAuditLog::count());

        $this->flushSession();
        $this->get('/login');
        $this->assertSame(1, ApiAuditLog::count());
    }

    public function test_a_failing_audit_write_leaves_the_response_intact(): void
    {
        [, $tokens] = $this->adminTokens();
        Schema::drop('api_audit_logs');
        Exceptions::fake();

        $this->withToken($tokens['access_token'])->getJson('/api/v1/user/me')->assertOk()->assertJson(['success' => true]);

        Exceptions::assertReported(QueryException::class);
    }
}