<?php

declare(strict_types=1);

namespace Glueful\Extensions\Users\Exceptions;

use Glueful\Http\Exceptions\Client\UnprocessableEntityException;

/**
 * An email-only flow was asked to act on an account that has no email address.
 *
 * Accounts may be created without an email (username + password only). The flows that deliver
 * to the account's address -- email two-factor (enable, the login challenge) -- refuse such an
 * account with this 422 rather than sending to an empty address or failing as a 500. Flows that
 * start from an address the caller types (verify email, forgot/reset password, OTP) never reach
 * an account without one: the lookup by address simply finds nothing.
 */
final class EmailRequiredException extends UnprocessableEntityException
{
    public function __construct(
        private readonly string $userUuid,
        string $message = 'This account has no email address.',
    ) {
        parent::__construct($message);
    }

    public static function forTwoFactor(string $userUuid): self
    {
        return new self($userUuid, 'Email two-factor authentication needs an email address on the account.');
    }

    public function userUuid(): string
    {
        return $this->userUuid;
    }
}
