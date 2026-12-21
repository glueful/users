<?php

declare(strict_types=1);

namespace Glueful\Extensions\Users\Http\DTOs;

/**
 * Documentation-only request body for POST /auth/resend-otp. Reflected for the
 * OpenAPI document; the handler reads the raw request.
 */
final class ResendOtpInputData
{
    /** The email to send the new code to. */
    public string $email = '';

    /**
     * "password_reset" or "email_verification"; omit for a code of the same purpose as the last
     * one sent to the address.
     */
    public ?string $purpose = null;
}
