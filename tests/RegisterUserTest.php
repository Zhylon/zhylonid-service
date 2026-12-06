<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Zhylon\ZhylonIdService\Data\ZhylonIdUser;
use Zhylon\ZhylonIdService\Enums\FailureReason;
use Zhylon\ZhylonIdService\Data\RegistrationResult;
use Zhylon\ZhylonIdService\Facades\ZhylonIdService;
use Zhylon\ZhylonIdService\Enums\RegistrationStatus;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdServiceContract;
use Zhylon\ZhylonIdService\Exceptions\EmailUnavailableException;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdRegistrationContract;
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUnavailableException;

const REGISTER_URL = 'id.zhylon.test/api/internals/users';

function registered(string $status, bool $created = false, array $attributes = []): array
{
    return [
        'data' => [
            'id'         => 'h:Xb9kPq',
            'type'       => 'users',
            'links'      => ['self' => ['href' => 'https://id.zhylon.test/api/internals/users/h:Xb9kPq']],
            'attributes' => $attributes + [
                'name'                 => 'Jane Doe',
                'email'                => 'jane@example.com',
                'email_verified'       => false,
                'activated'            => false,
                'personal_org_uuid'    => '01a1d0b6-25f6-73c4-8406-60715735bdb8',
                'personal_org_slug'    => 'jane-doe',
                'pending_email_change' => null,
            ],
        ],
        'meta' => ['status' => $status, 'created' => $created],
    ];
}

function fakeRegister(mixed $response): void
{
    Http::fake(fakeToken() + [REGISTER_URL => $response]);
}

function registrar(): ZhylonIdRegistrationContract
{
    return app(ZhylonIdRegistrationContract::class);
}

it('is bound to the same manager instance as the other contracts and the facade', function () {
    expect(registrar())->toBe(app(ZhylonIdServiceContract::class))
        ->and(ZhylonIdService::getFacadeRoot())->toBe(registrar());
});

it('creates a user (201 created)', function () {
    fakeRegister(Http::response(registered('created', true), 201));

    $result = registrar()->registerUser('  Jane Doe ', ' jane@example.com ');

    expect($result)->toBeInstanceOf(RegistrationResult::class)
        ->and($result->status)->toBe(RegistrationStatus::Created)
        ->and($result->created)->toBeTrue()
        ->and($result->hasUser())->toBeTrue()
        ->and($result->requiresLogin())->toBeFalse()
        ->and($result->user)->toBeInstanceOf(ZhylonIdUser::class)
        ->and($result->user->id)->toBe('h:Xb9kPq')
        ->and($result->user->emailVerified)->toBeFalse()
        ->and($result->user->activated)->toBeFalse()
        ->and($result->user->personalOrgUuid)->toBe('01a1d0b6-25f6-73c4-8406-60715735bdb8');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/internals/users')
        && 'POST' === $request->method()
        && $request->data() === ['data' => ['type' => 'users', 'attributes' => ['name' => 'Jane Doe', 'email' => 'jane@example.com']]]);
});

it('returns an existing, not activated user (200 existing)', function () {
    fakeRegister(Http::response(registered('existing'), 200));

    $result = registrar()->registerUser('Jane Doe', 'jane@example.com');

    expect($result->status)->toBe(RegistrationStatus::Existing)
        ->and($result->created)->toBeFalse()
        ->and($result->hasUser())->toBeTrue()
        ->and($result->user->activated)->toBeFalse();
});

it('answers requires_login without user data (200, data null)', function () {
    fakeRegister(Http::response(['data' => null, 'meta' => ['status' => 'requires_login', 'created' => false]], 200));

    $result = registrar()->registerUser('Jane Doe', 'jane@example.com');

    expect($result->status)->toBe(RegistrationStatus::RequiresLogin)
        ->and($result->requiresLogin())->toBeTrue()
        ->and($result->hasUser())->toBeFalse()
        ->and($result->user)->toBeNull();
});

it('rejects inconsistent answers as invalid_response', function (array $body, int $status) {
    fakeRegister(Http::response($body, $status));

    expect(fn () => registrar()->registerUser('Jane Doe', 'jane@example.com'))
        ->toThrow(fn (ZhylonIdUnavailableException $e) => expect($e->reason)->toBe(FailureReason::InvalidResponse));
})->with([
    'unknown status'               => [registered('linked'), 200],
    'created flag on existing'     => [registered('existing', true), 200],
    'created with 200'             => [registered('created', true), 200],
    'existing with 201'            => [registered('existing'), 201],
    'missing created flag'         => [['meta' => ['status' => 'existing']] + registered('existing'), 200],
    'user data on requires_login'  => [registered('requires_login'), 200],
    'no user on existing'          => [['data' => null, 'meta' => ['status' => 'existing', 'created' => false]], 200],
    'email_verified not a boolean' => [registered('existing', false, ['email_verified' => 'yes']), 200],
]);

it('throws EmailUnavailableException for 409 email_unavailable', function () {
    fakeRegister(Http::response(['errors' => [['status' => '409', 'code' => 'email_unavailable', 'title' => 'Conflict']]], 409));

    expect(fn () => registrar()->registerUser('Jane Doe', 'jane@example.com'))
        ->toThrow(EmailUnavailableException::class);
});

it('treats another 409 as unexpected_status', function () {
    fakeRegister(Http::response(['errors' => [['status' => '409', 'code' => 'other']]], 409));

    expect(fn () => registrar()->registerUser('Jane Doe', 'jane@example.com'))
        ->toThrow(fn (ZhylonIdUnavailableException $e) => expect($e->reason)->toBe(FailureReason::UnexpectedStatus));
});

it('turns a 422 into InvalidArgumentException with the error codes only', function () {
    fakeRegister(Http::response(['errors' => [[
        'status' => '422', 'code' => 'validation_error', 'detail' => 'jane@example.com is bad',
        'source' => ['pointer' => '/data/attributes/email'],
    ]]], 422));

    expect(fn () => registrar()->registerUser('Jane Doe', 'jane@example.com'))
        ->toThrow(InvalidArgumentException::class, 'validation_error at /data/attributes/email');
});

it('always fails closed, even with on_failure=allow', function (mixed $response, FailureReason $reason) {
    config(['zhylonid-service.on_failure' => 'allow']);
    fakeRegister($response);

    expect(fn () => registrar()->registerUser('Jane Doe', 'jane@example.com'))
        ->toThrow(fn (ZhylonIdUnavailableException $e) => expect($e->reason)->toBe($reason));
})->with([
    'server error'                   => [fn () => Http::response([], 500), FailureReason::ServerError],
    'rate limited'                   => [fn () => Http::response([], 429, ['Retry-After' => '30']), FailureReason::RateLimited],
    'route missing (older ZhylonID)' => [fn () => Http::response('', 404), FailureReason::UnexpectedStatus],
]);

it('validates name and email before calling ZhylonID', function (string $name, string $email) {
    Http::fake();

    expect(fn () => registrar()->registerUser($name, $email))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'empty name'    => ['  ', 'jane@example.com'],
    'long name'     => [str_repeat('a', 256), 'jane@example.com'],
    'invalid email' => ['Jane', 'not-an-email'],
]);
