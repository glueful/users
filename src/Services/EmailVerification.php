<?php

declare(strict_types=1);

namespace Glueful\Extensions\Users\Services;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Http\RequestContext;
use Glueful\Notifications\Contracts\Notifiable;
use Glueful\Notifications\Services\NotificationService;
use Glueful\Security\OTP;
use Glueful\Extensions\Users\Repositories\UserRepository;
use Glueful\Helpers\CacheHelper;

/**
 * Email Verification System
 *
 * Sends and verifies the emailed one-time codes of email verification and password reset. A code
 * works once, only for the purpose it was sent for, and allows a fixed number of attempts.
 */
class EmailVerification
{
    /** @var int Length of generated OTP codes */
    public const OTP_LENGTH = 6;

    /** @var int OTP validity period in minutes */
    public const OTP_EXPIRY_MINUTES = 15;

    /** Purpose of a code that verifies an email address */
    public const PURPOSE_VERIFICATION = 'email_verification';

    /** Purpose of a code that resets a password; also what clients send as `purpose` */
    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    /** @var string Cache prefix for email-verification codes */
    private const OTP_PREFIX = 'email_verification:';

    /** @var string Cache prefix for password-reset codes */
    private const RESET_OTP_PREFIX = 'password_reset_otp:';

    /** @var string Cache prefix for the attempts made on a code */
    private const ATTEMPT_PREFIX = 'otp_attempt:';

    /** @var string Cache prefix for the wrong attempts made on an address's codes */
    private const WRONG_PREFIX = 'otp_wrong:';

    /** @var string Cache prefix for what the last code sent to an address was for */
    private const LAST_PURPOSE_PREFIX = 'otp_last_purpose:';

    /** @var string Cache prefix for verified password-reset grants */
    private const PASSWORD_RESET_TOKEN_PREFIX = 'password_reset:';

    /** @var string Cache prefix for consumed password-reset grants */
    private const PASSWORD_RESET_CONSUMED_PREFIX = 'password_reset_consumed:';

    /** @var int Password-reset token validity period in seconds */
    public const PASSWORD_RESET_TOKEN_TTL = 900;

    /** @var int Attempts a code allows, the successful one included */
    private const MAX_ATTEMPTS = 5;

    /**
     * @var int Wrong attempts on an address's codes of one purpose, within WRONG_WINDOW_SECONDS,
     *          before no more codes are sent or accepted
     */
    private const MAX_WRONG_ATTEMPTS = 50;

    private const WRONG_WINDOW_SECONDS = 3600;

    /** @var int How long resend-otp remembers what the last code was for, in seconds */
    private const LAST_PURPOSE_TTL = 86400;

    /** @var NotificationService Notification service instance */
    private NotificationService $notificationService;

    /** @var RequestContext Request context service */
    private RequestContext $requestContext;

    /** @var CacheStore<mixed> Cache driver instance */
    private CacheStore $cache;

    private ?ApplicationContext $context;

    /**
     * Constructor
     *
     * Initializes cache driver for OTP storage and notification service.
     */
    /**
     * @param RequestContext|null $requestContext
     * @param CacheStore<mixed>|null $cache
     * @param ApplicationContext|null $context
     */
    public function __construct(
        ?RequestContext $requestContext = null,
        ?CacheStore $cache = null,
        ?ApplicationContext $context = null
    ) {
        $this->context = $context;

        // Resolve RequestContext: prefer explicit param, then container
        if ($requestContext !== null) {
            $this->requestContext = $requestContext;
        } elseif ($context !== null && $context->hasContainer()) {
            $this->requestContext = $context->getContainer()->get(RequestContext::class);
        } else {
            throw new \RuntimeException(
                'RequestContext is required for EmailVerification. '
                . 'Provide it directly or ensure ApplicationContext has a booted container.'
            );
        }
        if ($cache !== null) {
            $this->cache = $cache;
        } elseif ($context !== null && $context->hasContainer() && $context->getContainer()->has(CacheStore::class)) {
            /** @var CacheStore<mixed> $containerCache */
            $containerCache = $context->getContainer()->get(CacheStore::class);
            $this->cache = $containerCache;
        } else {
            $createdCache = CacheHelper::createCacheInstance($context);
            if ($createdCache === null) {
                throw new \RuntimeException(
                    'Cache is required for EmailVerification. Please ensure cache is properly configured.'
                );
            }
            $this->cache = $createdCache;
        }


        // Prefer DI-provided dispatcher/channel manager; fall back to ad-hoc instances
        $dispatcher = null;
        $channelManager = null;
        try {
            $c = $this->context !== null ? container($this->context) : null;
            if ($c === null) {
                throw new \RuntimeException('Container unavailable without ApplicationContext.');
            }
            if ($c->has(\Glueful\Notifications\Services\NotificationDispatcher::class)) {
                /** @var \Glueful\Notifications\Services\NotificationDispatcher $diDispatcher */
                $diDispatcher = $c->get(\Glueful\Notifications\Services\NotificationDispatcher::class);
                $dispatcher = $diDispatcher;
                $channelManager = $diDispatcher->getChannelManager();
            }
        } catch (\Throwable $e) {
            // Container not available yet; continue with fallback
        }
        if ($dispatcher === null || $channelManager === null) {
            $channelManager = new \Glueful\Notifications\Services\ChannelManager();
            $events = null;
            try {
                $c = $this->context !== null ? container($this->context) : null;
                if ($c !== null && $c->has(\Glueful\Events\EventService::class)) {
                    $events = $c->get(\Glueful\Events\EventService::class);
                }
            } catch (\Throwable) {
                $events = null;
            }
            $dispatcher = new \Glueful\Notifications\Services\NotificationDispatcher(
                $channelManager,
                null,
                [],
                $events instanceof \Glueful\Events\EventService ? $events : null
            );
        }

        // Email delivery relies solely on the notification channel contract: whichever
        // extension registers an 'email' channel with the ChannelManager (at boot, via DI)
        // satisfies it. If none is registered, the send methods return a clear "email
        // provider not configured" result (see NotificationResultParser) and log it — Users
        // does not reach into any concrete email-provider class.

        // Initialize NotificationService with required dispatcher and repository
        $notificationRepository = new \Glueful\Repository\NotificationRepository();
        $this->notificationService = new NotificationService(
            $dispatcher,
            $notificationRepository,
            context: $this->context
        );
    }

    /**
     * Generate OTP code
     *
     * @return string Numeric OTP code
     */
    public function generateOTP(): string
    {
        return OTP::generateNumeric(self::OTP_LENGTH);
    }

    /**
     * Send verification email
     *
     * Handles rate limiting and sends OTP via notification system.
     *
     * @param string $email Recipient email address
     * @param string $otp Generated OTP code
     * @return array{success: bool, message: string, error_code?: string} Operation result with status and message
     */
    public function sendVerificationEmail(string $email, string $otp): array
    {
        try {
            if ($this->isRateLimited(self::PURPOSE_VERIFICATION, $email)) {
                return [
                    'success' => false,
                    'message' => 'Too many attempts. Please try again later.',
                    'error_code' => 'rate_limited'
                ];
            }

            // Store OTP in Redis before sending email
            $hashedOTP = OTP::hashOTP($otp);
            $stored = $this->storeOTP(self::PURPOSE_VERIFICATION, $email, $hashedOTP);

            if (!$stored) {
                error_log("Failed to store OTP in cache for email: $email");
                return [
                    'success' => false,
                    'message' => 'Failed to initialize verification process. Please try again.',
                    'error_code' => 'cache_failure'
                ];
            }

            // Create a temporary notifiable for this email
            $notifiable = new class ($email) implements Notifiable {
                private string $email;

                public function __construct(string $email)
                {
                    $this->email = $email;
                }

                public function routeNotificationFor(string $channel): ?string
                {
                    if ($channel === 'email') {
                        return $this->email;
                    }
                    return null;
                }

                public function getNotifiableId(): string
                {
                    return md5($this->email);
                }

                public function getNotifiableType(): string
                {
                    return 'verification_recipient';
                }

                public function shouldReceiveNotification(string $notificationType, string $channel): bool
                {
                    return $channel === 'email';
                }

                public function getNotificationPreferences(): array
                {
                    return ['email' => true];
                }
            };

            // Send via notification system using the verification template
            $result = $this->notificationService->send(
                'email_verification',
                $notifiable,
                'Verify your email address',
                [
                    'otp' => $otp,
                    'expiry_minutes' => self::OTP_EXPIRY_MINUTES,
                    'template_name' => 'verification',
                    'subject' => 'Verify your email address',
                    'title' => 'Email Verification',
                ],
                ['channels' => ['email']]
            );

            // Soft diagnostics: log if email channel is not available
            $channelsInfo = $result['channels'] ?? [];
            if (isset($channelsInfo['email'])) {
                $emailStatus = $channelsInfo['email']['status'] ?? '';
                $reason = $channelsInfo['email']['reason'] ?? '';
                $isChannelUnavailable = in_array(
                    $reason,
                    ['channel_not_found', 'channel_unavailable'],
                    true
                );
                if ($emailStatus !== 'success' && $isChannelUnavailable) {
                    $msg = 'EmailVerification: email channel not available: ' . $reason;
                    error_log($msg);
                }
            } elseif (($result['status'] ?? '') === 'failed' && (int)($result['sent_count'] ?? 0) === 0) {
                error_log(
                    'EmailVerification: notification failed; no channels succeeded for email verification'
                );
            }

            // Parse the result using the NotificationResultParser
            $parsedResult = \Glueful\Notifications\Utils\NotificationResultParser::parseEmailResult(
                $result,
                [
                    'email' => $email,
                    'expires_in' => self::OTP_EXPIRY_MINUTES * 60
                ],
                'Verification code sent successfully'
            );

            return $parsedResult;
        } catch (\Exception $e) {
            $errorResult = [
                'success' => false,
                'message' => 'An error occurred during email verification: ' . $e->getMessage(),
                'error_code' => 'system_error'
            ];


            return $errorResult;
        }
    }

    /**
     * Store OTP in cache
     *
     * @param string $purpose One of the PURPOSE_* constants
     * @param string $email User email
     * @param string $hashedOTP Hashed OTP value
     * @return bool True if stored successfully
     */
    private function storeOTP(string $purpose, string $email, string $hashedOTP): bool
    {
        try {
            $this->cache->set($this->lastPurposeKey($email), $purpose, self::LAST_PURPOSE_TTL);

            $key = $this->codeKey($purpose, $email);
            $data = [
                'otp' => $hashedOTP,
                'timestamp' => time()
            ];

            // Try to store the data
            $result = $this->cache->set($key, $data, self::OTP_EXPIRY_MINUTES * 60);

            // Debug what's happening with the cache operation
            if (!$result) {
                $driver = $this->context !== null
                    ? (string) config($this->context, 'cache.default')
                    : 'unknown';
                error_log("Failed to store OTP in cache. Key: $key, Driver: " . $driver);

                // Try with a shorter expiry as fallback
                $fallbackResult = $this->cache->set($key, $data, 900); // 15 minutes in seconds
                if ($fallbackResult) {
                    error_log("Successfully stored OTP using fallback method for email: $email");
                    return true;
                }

                // If still failing, try alternative storage approach
                error_log("Attempting alternative storage method for OTP");
                return $this->storeOTPAlternative($key, $data);
            }

            return $result;
        } catch (\Exception $e) {
            error_log("Exception storing OTP in cache: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Alternative OTP storage method
     *
     * Used as a fallback when primary cache storage fails
     *
     * @param string $key Cache key
     * @param array<string, mixed> $data OTP data to store
     * @return bool True if stored successfully
     */
    private function storeOTPAlternative(string $key, array $data): bool
    {
        try {
            // Try to use file-based storage as last resort
            $storagePath = $this->context !== null
                ? config($this->context, 'app.paths.storage_path', __DIR__ . '/../../storage') . '/cache/'
                : __DIR__ . '/../../storage/cache/';
            if (!is_dir($storagePath)) {
                mkdir($storagePath, 0755, true);
            }

            $filePath = $storagePath . md5($key) . '.tmp';
            $data['expiry'] = time() + self::OTP_EXPIRY_MINUTES * 60;
            $success = file_put_contents($filePath, json_encode($data), LOCK_EX) !== false;

            if ($success) {
                error_log("Successfully stored OTP using file-based fallback");
            }

            return $success;
        } catch (\Exception $e) {
            error_log("Alternative OTP storage failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Verify an email-verification code (not a password-reset one).
     *
     * A code works once, and stops working after MAX_ATTEMPTS attempts, whoever made them.
     *
     * @param string $email User email
     * @param string $providedOTP OTP to verify
     * @return bool True if OTP is valid
     */
    public function verifyOTP(string $email, string $providedOTP, bool $markEmailVerified = true): bool
    {
        if (!$this->consumeCode(self::PURPOSE_VERIFICATION, $email, $providedOTP)) {
            return false;
        }

        if ($markEmailVerified) {
            // Update email_verified_at timestamp if user exists
            try {
                $userRepository = new UserRepository();
                $user = $userRepository->findByEmail($email);
                if (is_array($user) && isset($user['uuid'])) {
                    // Update the email_verified_at timestamp
                    $userRepository->update($user['uuid'], [
                        'email_verified_at' => date('Y-m-d H:i:s')
                    ]);
                }
            } catch (\Exception $e) {
                // Log the error but don't fail the verification
                error_log("Failed to update email_verified_at timestamp: " . $e->getMessage());
            }
        }

        return true;
    }

    /** Whether the code is the one last sent to the address for this purpose; if so, use it up. */
    private function consumeCode(string $purpose, string $email, string $providedOTP): bool
    {
        if ($this->isRateLimited($purpose, $email)) {
            return false;
        }

        $key = $this->codeKey($purpose, $email);
        $stored = $this->cache->get($key);

        if (is_array($stored) && ($stored['otp'] ?? '') !== '' && ($stored['timestamp'] ?? '') !== '') {
            $hash = (string) $stored['otp'];
            // Counted before the code is checked, so simultaneous attempts cannot outrun the limit.
            $attempt = $this->claimSlot(
                $this->attemptPrefix($hash),
                self::MAX_ATTEMPTS,
                self::OTP_EXPIRY_MINUTES * 60
            );
        } else {
            [$hash, $attempt] = $this->takeFallbackAttempt($key);
        }

        if ($attempt === null) {
            return false;
        }

        if (!OTP::verifyHashedOTP($providedOTP, $hash)) {
            $this->claimSlot(
                $this->wrongPrefix($purpose, $email),
                self::MAX_WRONG_ATTEMPTS,
                self::WRONG_WINDOW_SECONDS
            );
            return false;
        }

        // Of simultaneous requests with the right code, one wins.
        if ($this->claimSlot($this->attemptPrefix($hash) . ':used', 1, self::OTP_EXPIRY_MINUTES * 60) === null) {
            return false;
        }

        $this->cache->delete($key);
        $this->deleteOTPAlternative($key);
        if ($this->lastPurpose($email) === $purpose) {
            $this->cache->delete($this->lastPurposeKey($email));
        }

        return true;
    }

    /**
     * Take the first free of $max numbered slots; null when all are taken. Taking one is atomic
     * on every cache driver, unlike reading a counter and writing it back.
     */
    private function claimSlot(string $prefix, int $max, int $ttl): ?int
    {
        for ($slot = 1; $slot <= $max; $slot++) {
            if ($this->cache->setNx($prefix . ':' . $slot, 1, $ttl)) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Read the code stored in a file and count this attempt on it, under one lock.
     *
     * @return array{string, int|null} The code's hash and the attempt's number, null for none left
     */
    private function takeFallbackAttempt(string $key): array
    {
        $filePath = $this->otpAlternativePath($key);
        $handle = is_file($filePath) ? @fopen($filePath, 'r+') : false;
        if ($handle === false) {
            return ['', null];
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return ['', null];
            }
            $data = json_decode((string) stream_get_contents($handle), true);
            if (
                !is_array($data)
                || !isset($data['otp'], $data['timestamp'], $data['expiry'])
                || (int) $data['expiry'] < time()
            ) {
                $this->deleteOTPAlternative($key);
                return ['', null];
            }

            $attempt = (int) ($data['attempts'] ?? 0) + 1;
            if ($attempt > self::MAX_ATTEMPTS) {
                return ['', null];
            }

            $data['attempts'] = $attempt;
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            if (!rewind($handle) || !ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json)) {
                return ['', null];
            }

            return [(string) $data['otp'], $attempt];
        } finally {
            fclose($handle);
        }
    }

    private function deleteOTPAlternative(string $key): void
    {
        $filePath = $this->otpAlternativePath($key);
        if (is_file($filePath)) {
            @unlink($filePath);
        }
    }

    /**
     * Verify an OTP for password reset and issue a short-lived, single-use reset token.
     *
     * @return array{reset_token:string,expires_in:int}|null
     */
    public function verifyPasswordResetOTP(string $email, string $providedOTP): ?array
    {
        if (!$this->consumeCode(self::PURPOSE_PASSWORD_RESET, $email, $providedOTP)) {
            return null;
        }

        $userRepository = new UserRepository();
        $user = $userRepository->findByEmail($email);
        if (!is_array($user) || !isset($user['uuid'])) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $this->cache->set($this->passwordResetTokenKey($token), [
            'email' => $email,
            'user_uuid' => (string) $user['uuid'],
            'created_at' => time(),
        ], self::PASSWORD_RESET_TOKEN_TTL);

        return [
            'reset_token' => $token,
            'expires_in' => self::PASSWORD_RESET_TOKEN_TTL,
        ];
    }

    /**
     * Consume a password-reset token and return the verified reset subject.
     *
     * @return array{email:string,user_uuid:string}|null
     */
    public function consumePasswordResetToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        if (!$this->cache->setNx($this->passwordResetConsumedKey($token), '1', self::PASSWORD_RESET_TOKEN_TTL)) {
            return null;
        }

        $key = $this->passwordResetTokenKey($token);
        $stored = $this->cache->get($key);
        $this->cache->delete($key);

        if (
            !is_array($stored) ||
            !isset($stored['email'], $stored['user_uuid']) ||
            $stored['email'] === '' ||
            $stored['user_uuid'] === ''
        ) {
            return null;
        }

        return [
            'email' => (string) $stored['email'],
            'user_uuid' => (string) $stored['user_uuid'],
        ];
    }

    /**
     * Whether the address's codes had so many wrong attempts that no more are sent or accepted
     * for now. Each new code allows MAX_ATTEMPTS more guesses, so they are limited together too.
     */
    private function isRateLimited(string $purpose, string $email): bool
    {
        // Slots are taken in order, so the last one is taken only after all the others.
        return $this->cache->has($this->wrongPrefix($purpose, $email) . ':' . self::MAX_WRONG_ATTEMPTS);
    }

    /** What the last code sent to the address was for, if that flow is not finished yet. */
    public function lastPurpose(string $email): ?string
    {
        $purpose = $this->cache->get($this->lastPurposeKey($email));

        return is_string($purpose) ? $purpose : null;
    }

    /**
     * Validate email format
     *
     * @param string $email Email to validate
     * @return bool True if email format is valid
     */
    public function isValidEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Send password reset email
     *
     * Handles password reset flow with verification using notification system.
     *
     * @param string $email User email address
     * @param ApplicationContext|null $context Application context for container resolution
     * @param string $templateName Registered email template to send through; a host with its own
     *        audience (a storefront's customers) passes its own template
     * @return array{success: bool, message: string, error_code?: string} Operation result with status
     */
    public static function sendPasswordResetEmail(
        string $email,
        ?ApplicationContext $context = null,
        string $templateName = 'password-reset',
    ): array
    {
        try {
            $verifier = new self(context: $context);

            if (!$verifier->isValidEmail($email)) {
                return [
                    'success' => false,
                    'message' => 'Invalid email format',
                    'error_code' => 'invalid_email_format'
                ];
            }

            // Check if email exists in users table
            $userRepository = new UserRepository();
            $userData = $userRepository->findByEmail($email);
            if ($userData === null) {
                return [
                    'success' => false,
                    'message' => 'Email address not found',
                    'error_code' => 'email_not_found'
                ];
            }

            // Check rate limiting
            if ($verifier->isRateLimited(self::PURPOSE_PASSWORD_RESET, $email)) {
                return [
                    'success' => false,
                    'message' => 'Too many attempts. Please try again later.',
                    'error_code' => 'rate_limited'
                ];
            }

            // Generate OTP
            $otp = $verifier->generateOTP();

            // Store OTP
            $hashedOTP = OTP::hashOTP($otp);
            if (!$verifier->storeOTP(self::PURPOSE_PASSWORD_RESET, $email, $hashedOTP)) {
                throw new \RuntimeException('Failed to initialize password reset');
            }

            // Create a temporary notifiable for this email
            $notifiable = new class ($email) implements Notifiable {
                private string $email;

                public function __construct(string $email)
                {
                    $this->email = $email;
                }

                public function routeNotificationFor(string $channel): ?string
                {
                    if ($channel === 'email') {
                        return $this->email;
                    }
                    return null;
                }

                public function getNotifiableId(): string
                {
                    return md5($this->email);
                }

                public function getNotifiableType(): string
                {
                    return 'password_reset_recipient';
                }

                public function shouldReceiveNotification(string $notificationType, string $channel): bool
                {
                    return $channel === 'email';
                }

                public function getNotificationPreferences(): array
                {
                    return ['email' => true];
                }
            };

            // Send via notification system using the password-reset template
            $userProfile = $userRepository->getProfile($userData['uuid'] ?? null);
            $result = $verifier->notificationService->send(
                'password_reset',
                $notifiable,
                'Password Reset Code',
                [
                    'name' => $userProfile['first_name'] ?? '',
                    'otp' => $otp,
                    'expiry_minutes' => self::OTP_EXPIRY_MINUTES,
                    'subject' => 'Password reset requested',
                    'title' => 'Password reset requested for',
                    'template_name' => $templateName,
                ],
                ['channels' => ['email']]
            );

            // Soft diagnostics: log if email channel is not available
            $channelsInfo = $result['channels'] ?? [];
            if (isset($channelsInfo['email'])) {
                $emailStatus = $channelsInfo['email']['status'] ?? '';
                $reason = $channelsInfo['email']['reason'] ?? '';
                $isChannelUnavailable = in_array(
                    $reason,
                    ['channel_not_found', 'channel_unavailable'],
                    true
                );
                if ($emailStatus !== 'success' && $isChannelUnavailable) {
                    $msg = 'EmailVerification: email channel not available'
                        . ' (password reset): ' . $reason;
                    error_log($msg);
                }
            } elseif (($result['status'] ?? '') === 'failed' && (int)($result['sent_count'] ?? 0) === 0) {
                error_log(
                    'EmailVerification: notification failed; no channels succeeded for password reset'
                );
            }

            // Use the NotificationResultParser to handle the result
            $parsedResult = \Glueful\Notifications\Utils\NotificationResultParser::parseEmailResult(
                $result,
                [
                    'email' => $email,
                    'expires_in' => self::OTP_EXPIRY_MINUTES * 60
                ],
                'Password reset code sent to your email'
            );


            return $parsedResult;
        } catch (\Exception $e) {
            $errorResult = [
                'success' => false,
                'message' => $e->getMessage(),
                'error_code' => 'system_error'
            ];


            return $errorResult;
        }
    }

    private function codeKey(string $purpose, string $email): string
    {
        return ($purpose === self::PURPOSE_PASSWORD_RESET ? self::RESET_OTP_PREFIX : self::OTP_PREFIX)
            . $this->sanitizeEmailForCacheKey($email);
    }

    /** The hash is salted, so it names this code and no later one. */
    private function attemptPrefix(string $hash): string
    {
        return self::ATTEMPT_PREFIX . hash('sha256', $hash);
    }

    private function wrongPrefix(string $purpose, string $email): string
    {
        // Case-folded: some databases match an address in any case, so one account's count must
        // not start over with each spelling.
        return self::WRONG_PREFIX . $purpose . ':' . $this->sanitizeEmailForCacheKey(strtolower($email));
    }

    private function lastPurposeKey(string $email): string
    {
        return self::LAST_PURPOSE_PREFIX . $this->sanitizeEmailForCacheKey($email);
    }

    /**
     * Sanitize email address for use in cache keys
     *
     * PSR-16 cache implementations reject certain characters in cache keys,
     * including '@' which is present in all email addresses. This method
     * converts email addresses to a cache-safe format using base64 encoding.
     *
     * @param string $email Email address to sanitize
     * @return string Sanitized cache-safe string
     */
    private function sanitizeEmailForCacheKey(string $email): string
    {
        // Use base64 encoding and replace characters that might still cause issues
        // The resulting string will be URL-safe and cache-key compliant
        return str_replace(['/', '+', '='], ['_', '-', ''], base64_encode($email));
    }

    private function otpAlternativePath(string $key): string
    {
        $storagePath = $this->context !== null
            ? config($this->context, 'app.paths.storage_path', __DIR__ . '/../../storage') . '/cache/'
            : __DIR__ . '/../../storage/cache/';

        return $storagePath . md5($key) . '.tmp';
    }

    private function passwordResetTokenKey(string $token): string
    {
        return self::PASSWORD_RESET_TOKEN_PREFIX . hash('sha256', $token);
    }

    private function passwordResetConsumedKey(string $token): string
    {
        return self::PASSWORD_RESET_CONSUMED_PREFIX . hash('sha256', $token);
    }
}
