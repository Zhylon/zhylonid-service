<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Zhylon\ZhylonIdService\Tests\Fixtures\User;

beforeEach(function () {
    config([
        'database.default'                 => 'testing',
        'database.connections.testing'     => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'zhylonid-service.sync.user_model' => User::class,
        'zhylonid-service.sync.id_column'  => 'zhylon_id',
    ]);

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('zhylon_id')->nullable();
        $table->timestamps();
    });

    User::create(['name' => 'New Nora', 'email' => 'new@example.com']);
    User::create(['name' => 'Conflict Carl', 'email' => 'taken@example.com']);
    User::create(['name' => 'Linked Lea', 'email' => 'linked@example.com', 'zhylon_id' => 'zid_existing']);
});

/**
 * Lookup: taken@example.com exists in ZhylonID, everything else does not.
 */
function fakeZhylonIdForSync(): void
{
    Http::fake(fakeToken() + [
        ZHYLON_LOOKUP_URL => fn (Request $request) => 'taken@example.com' === $request['data']['attributes']['email']
            ? lookupFound('taken@example.com', false)
            : lookupNotFound(),
        ZHYLON_SYNC_URL => fn (Request $request) => Http::response(
            collect($request['users'])->map(fn ($u) => [
                'id'      => 'zid_'.md5($u['email']),
                'name'    => $u['name'],
                'email'   => $u['email'],
                'created' => true,
            ])->values()->all(),
            200,
        ),
    ]);
}

function zhylonIds(): array
{
    return User::query()->orderBy('id')->pluck('zhylon_id', 'email')->all();
}

it('fails fast and names the actual env var when no valid user model is configured', function () {
    config(['zhylonid-service.sync.user_model' => 'App\\Models\\DoesNotExist']);

    $this->artisan('zhylon-id:sync-users')
        ->expectsOutputToContain('Set ZHYLONID_SERVICE_USER_MODEL.')
        ->assertExitCode(1);
});

it('lists would-be-created accounts and conflicts in dry-run without writing anything', function () {
    fakeZhylonIdForSync();
    $before = zhylonIds();

    $this->artisan('zhylon-id:sync-users', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run')
        ->expectsOutputToContain('Would be created in ZhylonID: 1')
        ->expectsOutputToContain('new@example.com')
        ->expectsOutputToContain('Conflicts (email already exists in ZhylonID, will not be linked): 1')
        ->expectsOutputToContain('taken@example.com')
        ->assertExitCode(0);

    expect(zhylonIds())->toBe($before);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'sync-users'));
});

it('pushes only new accounts and never links conflicts', function () {
    fakeZhylonIdForSync();

    $this->artisan('zhylon-id:sync-users')
        ->expectsOutputToContain('taken@example.com')
        ->expectsOutputToContain('1 user(s) created and linked, 1 conflict(s) skipped')
        ->assertExitCode(0);

    expect(zhylonIds())->toBe([
        'new@example.com'    => 'zid_'.md5('new@example.com'),
        'taken@example.com'  => null,
        'linked@example.com' => 'zid_existing',
    ]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'sync-users')
        && ['new@example.com'] === collect($request['users'])->pluck('email')->all());
});

it('does not link a user the server reports as not newly created', function () {
    Http::fake(fakeToken() + [
        ZHYLON_LOOKUP_URL => lookupNotFound(),
        ZHYLON_SYNC_URL   => Http::response([
            ['id' => 'zid_race', 'name' => 'New Nora', 'email' => 'new@example.com', 'created' => false],
            ['id' => 'zid_carl', 'name' => 'Conflict Carl', 'email' => 'taken@example.com', 'created' => true],
        ], 200),
    ]);

    $this->artisan('zhylon-id:sync-users')->assertExitCode(0);

    expect(zhylonIds()['new@example.com'])->toBeNull()
        ->and(zhylonIds()['taken@example.com'])->toBe('zid_carl');
});

it('fails and writes nothing when ZhylonID is unavailable', function (bool $dryRun) {
    Http::fake(fakeToken() + [ZHYLON_LOOKUP_URL => Http::response([], 503)]);
    $before = zhylonIds();

    $this->artisan('zhylon-id:sync-users', $dryRun ? ['--dry-run' => true] : [])
        ->expectsOutputToContain('ZhylonID is unavailable')
        ->assertExitCode(1);

    expect(zhylonIds())->toBe($before);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'sync-users'));
})->with(['dry-run' => true, 'real run' => false]);

it('refuses to run when on_failure=allow, because a bulk sync must fail closed', function () {
    config(['zhylonid-service.on_failure' => 'allow']);
    Http::fake();

    $this->artisan('zhylon-id:sync-users')
        ->expectsOutputToContain('on_failure=allow')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

it('reports when no users need syncing', function () {
    User::query()->update(['zhylon_id' => 'zid_x']);
    Http::fake();

    $this->artisan('zhylon-id:sync-users')
        ->expectsOutputToContain('No users without a ZhylonID found.')
        ->assertExitCode(0);
});

it('does not link a user when the server omits the created flag', function () {
    Http::fake(fakeToken() + [
        ZHYLON_LOOKUP_URL => lookupNotFound(),
        ZHYLON_SYNC_URL   => Http::response([
            ['id' => 'zid_nora', 'name' => 'New Nora', 'email' => 'new@example.com'],
        ], 200),
    ]);

    $this->artisan('zhylon-id:sync-users')
        ->expectsOutputToContain('0 user(s) created and linked')
        ->assertExitCode(0);

    expect(zhylonIds()['new@example.com'])->toBeNull();
});

describe('organization and activation columns', function () {
    beforeEach(function () {
        Schema::table('users', function (Blueprint $table) {
            $table->uuid('zhylon_org_id')->nullable();
            $table->boolean('zhylon_activated')->nullable();
        });
        config([
            'zhylonid-service.sync.org_column'       => 'zhylon_org_id',
            'zhylonid-service.sync.activated_column' => 'zhylon_activated',
        ]);
    });

    function fakeZhylonIdWithColumns(mixed $show): void
    {
        Http::fake(fakeToken() + [
            ZHYLON_LOOKUP_URL => fn (Request $request) => 'taken@example.com' === $request['data']['attributes']['email']
                ? lookupFound('taken@example.com', false)
                : lookupNotFound(),
            ZHYLON_SYNC_URL => fn (Request $request) => Http::response(
                collect($request['users'])->map(fn ($u) => [
                    'id'                => 'zid_new',
                    'name'              => $u['name'],
                    'email'             => $u['email'],
                    'created'           => true,
                    'activated'         => false,
                    'personal_org_uuid' => '11111111-1111-4111-8111-111111111111',
                ])->values()->all(),
                200,
            ),
            'id.zhylon.test/api/internals/users/*' => $show,
        ]);
    }

    function knownUserBody(bool $activated): array
    {
        $body = zhylonUserBody('linked@example.com');
        $body['data']['attributes']['activated'] = $activated;
        $body['data']['attributes']['personal_org_uuid'] = '22222222-2222-4222-8222-222222222222';

        return $body;
    }

    it('stores organization and activation for created users and refreshes known users', function () {
        fakeZhylonIdWithColumns(Http::response(knownUserBody(true), 200));

        $this->artisan('zhylon-id:sync-users')
            ->expectsOutputToContain('1 user(s) created and linked')
            ->expectsOutputToContain('Refresh complete. 2 user(s) updated.')
            ->assertExitCode(0);

        $new = User::where('email', 'new@example.com')->first();
        $known = User::where('email', 'linked@example.com')->first();

        expect($new->zhylon_org_id)->toBe('22222222-2222-4222-8222-222222222222')
            ->and((bool) $new->zhylon_activated)->toBeTrue()
            ->and($known->zhylon_org_id)->toBe('22222222-2222-4222-8222-222222222222')
            ->and((bool) $known->zhylon_activated)->toBeTrue()
            // name and email are never touched
            ->and($known->name)->toBe('Linked Lea');

        // Known users are read with GET, never pushed to sync-users.
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'sync-users')
            && collect($request['users'])->contains('email', 'linked@example.com'));
    });

    it('stores the values from the sync-users answer for created users', function () {
        fakeZhylonIdWithColumns(Http::response(knownUserBody(false), 200));

        $this->artisan('zhylon-id:sync-users', ['--no-refresh' => true])->assertExitCode(0);

        $new = User::where('email', 'new@example.com')->first();
        expect($new->zhylon_org_id)->toBe('11111111-1111-4111-8111-111111111111')
            ->and((bool) $new->zhylon_activated)->toBeFalse();
        Http::assertNotSent(fn (Request $request) => 'GET' === $request->method() && str_contains($request->url(), '/api/internals/users/'));
    });

    it('does not refresh when no column is configured', function () {
        config(['zhylonid-service.sync.org_column' => null, 'zhylonid-service.sync.activated_column' => null]);
        fakeZhylonIdWithColumns(Http::response(knownUserBody(true), 200));

        $this->artisan('zhylon-id:sync-users')->assertExitCode(0);

        Http::assertNotSent(fn (Request $request) => 'GET' === $request->method() && str_contains($request->url(), '/api/internals/users/'));
        expect(User::where('email', 'linked@example.com')->first()->zhylon_activated)->toBeNull();
    });

    it('lists users unknown in ZhylonID and leaves them unchanged', function () {
        fakeZhylonIdWithColumns(lookupNotFound());

        $this->artisan('zhylon-id:sync-users')
            ->expectsOutputToContain('Unknown in ZhylonID (not changed): 2')
            ->assertExitCode(0);
    });

    it('never overwrites stored values with missing ones', function () {
        User::where('email', 'linked@example.com')->update(['zhylon_org_id' => '33333333-3333-4333-8333-333333333333', 'zhylon_activated' => true]);
        fakeZhylonIdWithColumns(Http::response(zhylonUserBody('linked@example.com'), 200));

        $this->artisan('zhylon-id:sync-users', ['--no-refresh' => false])->assertExitCode(0);

        $known = User::where('email', 'linked@example.com')->first();
        expect($known->zhylon_org_id)->toBe('33333333-3333-4333-8333-333333333333')
            ->and((bool) $known->zhylon_activated)->toBeTrue();
    });

    it('stops the refresh when ZhylonID becomes unavailable', function () {
        fakeZhylonIdWithColumns(Http::response([], 503));

        $this->artisan('zhylon-id:sync-users')
            ->expectsOutputToContain('ZhylonID is unavailable (server_error, HTTP 503). Users refreshed so far were saved.')
            ->assertExitCode(1);
    });

    it('only counts the users to refresh in dry-run', function () {
        fakeZhylonIdWithColumns(Http::response(knownUserBody(true), 200));

        $this->artisan('zhylon-id:sync-users', ['--dry-run' => true])
            ->expectsOutputToContain('Would refresh zhylon_org_id and zhylon_activated of users with a ZhylonID: 1')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $request) => 'GET' === $request->method() && str_contains($request->url(), '/api/internals/users/'));
        expect(User::where('email', 'linked@example.com')->first()->zhylon_activated)->toBeNull();
    });
});
