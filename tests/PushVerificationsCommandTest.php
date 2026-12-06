<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Zhylon\ZhylonIdService\Tests\Fixtures\User;

beforeEach(function () {
    config([
        'database.default'                              => 'testing',
        'database.connections.testing'                  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'zhylonid-service.sync.user_model'              => User::class,
        'zhylonid-service.sync.id_column'               => 'zhylon_id',
        'zhylonid-service.verification.verified_column' => 'email_verified_at',
        'zhylonid-service.verification.reported_column' => 'zhylon_verification_reported_at',
    ]);

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('zhylon_id')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->timestamp('zhylon_verification_reported_at')->nullable();
        $table->timestamps();
    });

    User::create(['name' => 'Verified Vera', 'email' => 'vera@example.com', 'zhylon_id' => 'zid_vera', 'email_verified_at' => now()]);
    User::create(['name' => 'Unknown Uwe', 'email' => 'uwe@example.com', 'zhylon_id' => 'zid_unknown', 'email_verified_at' => now()]);
    User::create(['name' => 'Deleted Dora', 'email' => 'dora@example.com', 'zhylon_id' => 'zid_deleted', 'email_verified_at' => now()]);
    User::create(['name' => 'Done Dan', 'email' => 'dan@example.com', 'zhylon_id' => 'zid_dan', 'email_verified_at' => now(), 'zhylon_verification_reported_at' => now()]);
    User::create(['name' => 'Unverified Ute', 'email' => 'ute@example.com', 'zhylon_id' => 'zid_ute']);
    User::create(['name' => 'Local Lou', 'email' => 'lou@example.com', 'email_verified_at' => now()]);
});

function verificationAnswer(Request $request)
{
    return match (true) {
        str_contains($request->url(), '/zid_unknown/') => lookupNotFound(),
        str_contains($request->url(), '/zid_deleted/') => Http::response(['errors' => [['status' => '410', 'code' => 'user_deleted']]], 410),
        default                                        => Http::response(zhylonUserBody() + ['meta' => ['status' => 'verified']], 200),
    };
}

function reported(string $email): bool
{
    return null !== User::where('email', $email)->value('zhylon_verification_reported_at');
}

it('reports verified users once and marks them only after ZhylonID confirmed', function () {
    Http::fake(fakeToken() + ['id.zhylon.test/api/internals/users/*/email-verification' => fn (Request $r) => verificationAnswer($r)]);

    $this->artisan('zhylon-id:push-verifications')
        ->expectsOutputToContain('Unknown in ZhylonID (not reported): 1')
        ->expectsOutputToContain('Deleted in ZhylonID (not reported): 1')
        ->expectsOutputToContain('Done. 1 verification(s) reported to ZhylonID.')
        ->assertExitCode(0);

    expect(reported('vera@example.com'))->toBeTrue()
        ->and(reported('uwe@example.com'))->toBeFalse()
        ->and(reported('dora@example.com'))->toBeFalse();

    // Already reported, unverified and users without zhylon_id are not sent.
    Http::assertSentCount(4); // token + three users
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'zid_dan') || str_contains($r->url(), 'zid_ute'));
});

it('stops on an outage and keeps the rest for the next run', function () {
    Http::fake(fakeToken() + ['id.zhylon.test/api/internals/users/*/email-verification' => Http::response([], 503)]);

    $this->artisan('zhylon-id:push-verifications')
        ->expectsOutputToContain('Stopped after 0 report(s)')
        ->assertExitCode(1);

    expect(reported('vera@example.com'))->toBeFalse();
});

it('only counts in dry-run', function () {
    Http::fake();

    $this->artisan('zhylon-id:push-verifications', ['--dry-run' => true])
        ->expectsOutputToContain('Would be reported to ZhylonID: 3')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

it('explains the missing reported column', function () {
    config(['zhylonid-service.verification.reported_column' => null]);

    $this->artisan('zhylon-id:push-verifications')
        ->expectsOutputToContain('ZHYLONID_SERVICE_REPORTED_COLUMN')
        ->assertExitCode(1);
});

it('refuses to run with on_failure=allow', function () {
    config(['zhylonid-service.on_failure' => 'allow']);
    Http::fake();

    $this->artisan('zhylon-id:push-verifications')->assertExitCode(1);

    Http::assertNothingSent();
});
