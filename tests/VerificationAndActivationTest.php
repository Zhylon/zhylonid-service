<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Zhylon\ZhylonIdService\Enums\FailureReason;
use Zhylon\ZhylonIdService\Enums\ActivationRequestStatus;
use Zhylon\ZhylonIdService\Enums\VerificationReportStatus;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdRegistrationContract;
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUnavailableException;
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUserDeletedException;

const VERIFICATION_URL = 'id.zhylon.test/api/internals/users/h%3Aabc123/email-verification';
const ACTIVATION_URL = 'id.zhylon.test/api/internals/users/h%3Aabc123/activation';

function withMeta(string $status, bool $activated = false): array
{
    $body = zhylonUserBody();
    $body['data']['attributes']['activated'] = $activated;

    return $body + ['meta' => ['status' => $status]];
}

describe('markEmailVerified', function () {
    it('returns the reported status', function (string $status, VerificationReportStatus $expected) {
        Http::fake(fakeToken() + [VERIFICATION_URL => Http::response(withMeta($status), 200)]);

        expect(app(ZhylonIdRegistrationContract::class)->markEmailVerified(' h:abc123 '))->toBe($expected);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/users/h%3Aabc123/email-verification')
            && 'POST' === $request->method());
    })->with([
        ['verified', VerificationReportStatus::Verified],
        ['already_verified', VerificationReportStatus::AlreadyVerified],
        ['restored', VerificationReportStatus::Restored],
    ]);

    it('returns null for an unknown user', function () {
        Http::fake(fakeToken() + [VERIFICATION_URL => lookupNotFound()]);

        expect(app(ZhylonIdRegistrationContract::class)->markEmailVerified('h:abc123'))->toBeNull();
    });

    it('throws ZhylonIdUserDeletedException for 410 user_deleted', function () {
        Http::fake(fakeToken() + [VERIFICATION_URL => Http::response(['errors' => [['status' => '410', 'code' => 'user_deleted']]], 410)]);

        expect(fn () => app(ZhylonIdRegistrationContract::class)->markEmailVerified('h:abc123'))
            ->toThrow(ZhylonIdUserDeletedException::class);
    });

    it('fails closed for anything else, even with on_failure=allow', function (mixed $response, FailureReason $reason) {
        config(['zhylonid-service.on_failure' => 'allow']);
        Http::fake(fakeToken() + [VERIFICATION_URL => $response]);

        expect(fn () => app(ZhylonIdRegistrationContract::class)->markEmailVerified('h:abc123'))
            ->toThrow(fn (ZhylonIdUnavailableException $e) => expect($e->reason)->toBe($reason));
    })->with([
        'unknown status'   => [fn () => Http::response(withMeta('done'), 200), FailureReason::InvalidResponse],
        'no user document' => [fn () => Http::response(['meta' => ['status' => 'verified']], 200), FailureReason::InvalidResponse],
        'route missing'    => [fn () => Http::response('', 404), FailureReason::UnexpectedStatus],
        'other 410'        => [fn () => Http::response([], 410), FailureReason::UnexpectedStatus],
        'server error'     => [fn () => Http::response([], 503), FailureReason::ServerError],
    ]);

    it('needs a zhylon id', function () {
        Http::fake();

        expect(fn () => app(ZhylonIdRegistrationContract::class)->markEmailVerified(' '))->toThrow(InvalidArgumentException::class);
        Http::assertNothingSent();
    });
});

describe('requestActivation', function () {
    it('answers Sent for 202 activation_sent', function () {
        Http::fake(fakeToken() + [ACTIVATION_URL => Http::response(withMeta('activation_sent'), 202)]);

        expect(app(ZhylonIdRegistrationContract::class)->requestActivation('h:abc123'))->toBe(ActivationRequestStatus::Sent);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/users/h%3Aabc123/activation')
            && 'POST' === $request->method());
    });

    it('answers AlreadyActivated for 409 already_activated', function () {
        Http::fake(fakeToken() + [ACTIVATION_URL => Http::response(['errors' => [['status' => '409', 'code' => 'already_activated']]], 409)]);

        expect(app(ZhylonIdRegistrationContract::class)->requestActivation('h:abc123'))->toBe(ActivationRequestStatus::AlreadyActivated);
    });

    it('returns null for an unknown user', function () {
        Http::fake(fakeToken() + [ACTIVATION_URL => lookupNotFound()]);

        expect(app(ZhylonIdRegistrationContract::class)->requestActivation('h:abc123'))->toBeNull();
    });

    it('fails closed for anything else, even with on_failure=allow', function (mixed $response, FailureReason $reason) {
        config(['zhylonid-service.on_failure' => 'allow']);
        Http::fake(fakeToken() + [ACTIVATION_URL => $response]);

        expect(fn () => app(ZhylonIdRegistrationContract::class)->requestActivation('h:abc123'))
            ->toThrow(fn (ZhylonIdUnavailableException $e) => expect($e->reason)->toBe($reason));
    })->with([
        'other 409'      => [fn () => Http::response(['errors' => [['code' => 'other']]], 409), FailureReason::UnexpectedStatus],
        '200 not 202'    => [fn () => Http::response(withMeta('activation_sent'), 200), FailureReason::InvalidResponse],
        'unknown status' => [fn () => Http::response(withMeta('queued'), 202), FailureReason::InvalidResponse],
        'rate limited'   => [fn () => Http::response([], 429, ['Retry-After' => '60']), FailureReason::RateLimited],
    ]);
});

describe('activated in the user payload', function () {
    it('reads activated as a real boolean, anything else is unknown (null)', function (mixed $value, ?bool $expected) {
        $body = zhylonUserBody();
        if ('missing' !== $value) {
            $body['data']['attributes']['activated'] = $value;
        }
        Http::fake(fakeToken() + ['id.zhylon.test/api/internals/users/h%3Aabc123' => Http::response($body, 200)]);

        expect(app(ZhylonIdRegistrationContract::class)->getUser('h:abc123')->activated)->toBe($expected);
    })->with([
        'true'    => [true, true],
        'false'   => [false, false],
        'missing' => ['missing', null],
        'string'  => ['true', null],
        'int'     => [1, null],
    ]);
});
