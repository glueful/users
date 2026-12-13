<?php

declare(strict_types=1);

namespace Glueful\Extensions\Users\Tests\Feature;

use Glueful\Cache\CacheStore;
use Glueful\Cache\Drivers\ArrayCacheDriver;
use Glueful\Database\Migrations\MigrationManager;
use Glueful\Extensions\Users\Controllers\AccountController;
use Glueful\Extensions\Users\Repositories\UserRepository;
use Glueful\Extensions\Users\Services\EmailVerification;
use Glueful\Extensions\Users\Tests\Support\AppTestCase;
use Glueful\Notifications\Contracts\Notifiable;
use Glueful\Notifications\Contracts\NotificationChannel;
use Glueful\Notifications\Services\NotificationDispatcher;
use Glueful\Security\OTP;
use Glueful\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * An emailed code survives only a few wrong attempts, whoever makes them, and works only for what
 * it was sent for.
 */
final class OneTimeCodeTest extends AppTestCase
{
    private const EMAIL = 'jane@example.com';
    private const MAX_ATTEMPTS = 5;
    private const MAX_WRONG_PER_HOUR = 50;

    /** @var list<array{type: string, otp: string}> */
    private array $mails = [];
    private AccountController $controller;
    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storagePath = sys_get_temp_dir() . '/glueful-users-codes-' . uniqid('', true);
        $this->bootApp([
            'app.php' => "['name'=>'T','env'=>'testing','paths'=>['storage_path'=>'{$this->storagePath}']]",
        ]);
        (new MigrationManager(
            dirname(__DIR__, 2) . '/vendor/glueful/framework/migrations/notifications',
            null,
            $this->context,
        ))->migrate();
        new UserRepository($this->db(), null, $this->context);
        $this->seedUser('u-code', self::EMAIL, 'jane');
        $this->captureMail();
        $this->controller = new AccountController($this->context);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storagePath));
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function flows(): iterable
    {
        yield 'email verification' => ['verifyEmail', ''];
        yield 'password reset' => ['forgotPassword', 'password_reset'];
    }

    /** @dataProvider flows */
    public function testTheRightCodeWorksOnTheLastAllowedAttempt(string $send, string $purpose): void
    {
        $code = $this->send($send);
        $this->guessWrong($code, $purpose, self::MAX_ATTEMPTS - 1);

        self::assertTrue($this->verify($code, $purpose));
        self::assertFalse($this->verify($code, $purpose), 'a code works once');
    }

    /** @dataProvider flows */
    public function testACodeIsDeadAfterTooManyWrongAttempts(string $send, string $purpose): void
    {
        $code = $this->send($send);
        $this->guessWrong($code, $purpose, self::MAX_ATTEMPTS);

        self::assertFalse($this->verify($code, $purpose));
    }

    /** @dataProvider flows */
    public function testANewCodeWorksAfterOneWasUsedUp(string $send, string $purpose): void
    {
        $this->guessWrong($this->send($send), $purpose, self::MAX_ATTEMPTS);

        self::assertTrue($this->verify($this->send($send), $purpose));
    }

    /** Attempts that all read the cache before any of them wrote to it are still all counted. */
    public function testSimultaneousAttemptsAreAllCounted(): void
    {
        $cache = new class extends ArrayCacheDriver {
            public bool $stale = false;

            public function get(string $key, mixed $default = null): mixed
            {
                $value = parent::get($key, $default);
                return $this->stale && !is_array($value) ? $default : $value;
            }
        };
        $cache->set('email_verification:' . $this->encoded(self::EMAIL), [
            'otp' => OTP::hashOTP('123456'),
            'timestamp' => time(),
        ], 900);
        $cache->stale = true;
        $verifier = new EmailVerification(cache: $cache, context: $this->context);

        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            self::assertFalse($verifier->verifyOTP(self::EMAIL, '000000'));
        }

        self::assertFalse($verifier->verifyOTP(self::EMAIL, '123456'));
    }

    public function testACodeInTheFileFallbackHasTheSameLimit(): void
    {
        $file = $this->storagePath . '/cache/'
            . md5('email_verification:' . $this->encoded(self::EMAIL)) . '.tmp';
        mkdir(dirname($file), 0755, true);
        file_put_contents($file, json_encode([
            'otp' => OTP::hashOTP('123456'),
            'timestamp' => time(),
            'expiry' => time() + 900,
        ], JSON_THROW_ON_ERROR));

        $this->guessWrong('123456', '', self::MAX_ATTEMPTS);

        self::assertFalse($this->verify('123456', ''));
    }

    public function testWrongGuessesDoNotKeepTheOwnerFromResettingTheirPassword(): void
    {
        $this->guessWrong('123456', 'password_reset', 3);
        $this->guessWrong('123456', '', 3);

        self::assertTrue($this->verify($this->send('forgotPassword'), 'password_reset'));
    }

    /** @return iterable<string, array{int}> Wrong attempts per code before asking for the next one */
    public static function guessesPerCode(): iterable
    {
        yield 'every code used up' => [self::MAX_ATTEMPTS];
        yield 'one attempt left on each' => [self::MAX_ATTEMPTS - 1];
    }

    /**
     * One code allows a few guesses; a stream of codes must not add up to an unlimited number.
     *
     * @dataProvider guessesPerCode
     */
    public function testWrongAttemptsAcrossCodesAreLimitedToo(int $perCode): void
    {
        $made = 0;
        while ($made < self::MAX_WRONG_PER_HOUR) {
            $times = min($perCode, self::MAX_WRONG_PER_HOUR - $made);
            $this->guessWrong($this->send('forgotPassword'), 'password_reset', $times);
            $made += $times;
        }

        $sent = count($this->mails);
        try {
            $this->send('forgotPassword');
            self::fail('another code was sent');
        } catch (ValidationException) {
            self::assertCount($sent, $this->mails);
        }

        // The other purpose has its own count.
        self::assertTrue($this->verify($this->send('verifyEmail'), ''));
    }

    /** Codes requested up front, under spellings a database may match to one account. */
    public function testTheLimitHoldsForCodesAlreadySentAndForEverySpelling(): void
    {
        $cache = $this->app->getContainer()->get(CacheStore::class);
        $verifier = new EmailVerification(cache: $cache, context: $this->context);
        $spellings = [];
        for ($i = 0; $i < 11; $i++) {
            $spelling = 'jane@example.com';
            foreach ([0, 1, 2, 3] as $bit) {
                if (($i >> $bit & 1) === 1) {
                    $spelling[$bit] = strtoupper($spelling[$bit]);
                }
            }
            $spellings[] = $spelling;
            $cache->set('email_verification:' . $this->encoded($spelling), [
                'otp' => OTP::hashOTP('123456'),
                'timestamp' => time(),
            ], 900);
        }
        $last = array_pop($spellings);
        foreach ($spellings as $spelling) {
            for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
                self::assertFalse($verifier->verifyOTP($spelling, '000000', false));
            }
        }

        self::assertFalse($verifier->verifyOTP($last, '123456', false));
    }

    /** Two requests with the right code, both past the read before either deletes it. */
    public function testOnlyOneOfTwoSimultaneousUsesOfACodeSucceeds(): void
    {
        $cache = new class extends ArrayCacheDriver {
            public function delete(string $key): bool
            {
                return true;
            }
        };
        $cache->set('email_verification:' . $this->encoded(self::EMAIL), [
            'otp' => OTP::hashOTP('123456'),
            'timestamp' => time(),
        ], 900);
        $verifier = new EmailVerification(cache: $cache, context: $this->context);

        self::assertTrue($verifier->verifyOTP(self::EMAIL, '123456'));
        self::assertFalse($verifier->verifyOTP(self::EMAIL, '123456'));
    }

    public function testAVerificationCodeDoesNotResetAPassword(): void
    {
        $code = $this->send('verifyEmail');

        self::assertFalse($this->verify($code, 'password_reset'));
        self::assertTrue($this->verify($code, ''));
    }

    public function testAResetCodeDoesNotVerifyAnEmail(): void
    {
        $code = $this->send('forgotPassword');

        self::assertFalse($this->verify($code, ''));
        $user = $this->db()->table('users')->where('uuid', 'u-code')->first();
        self::assertNull($user['email_verified_at'] ?? null);
        self::assertTrue($this->verify($code, 'password_reset'));
    }

    public function testCodesOfBothPurposesCanBeOutstandingTogether(): void
    {
        $verification = $this->send('verifyEmail');
        $reset = $this->send('forgotPassword');

        self::assertTrue($this->verify($verification, ''));
        self::assertTrue($this->verify($reset, 'password_reset'));
    }

    /** resend-otp takes only an email, and clients call it from the reset screen as well. */
    public function testResendSendsACodeForWhatTheLastOneWasFor(): void
    {
        $this->send('forgotPassword');
        $code = $this->send('resendOtp');
        self::assertSame('password_reset', $this->lastMail()['type']);
        self::assertTrue($this->verify($code, 'password_reset'));

        // The reset is done, so the next resend is an ordinary verification again.
        self::assertTrue($this->verify($this->send('resendOtp'), ''));

        $this->send('forgotPassword');
        $this->send('verifyEmail');
        $this->send('resendOtp');
        self::assertSame('email_verification', $this->lastMail()['type']);
    }

    public function testResendCanNameThePurpose(): void
    {
        $this->send('verifyEmail');

        $code = $this->send('resendOtp', ['purpose' => 'password_reset']);
        self::assertTrue($this->verify($code, 'password_reset'));

        $this->send('forgotPassword');
        $code = $this->send('resendOtp', ['purpose' => 'email_verification']);
        self::assertTrue($this->verify($code, ''));
    }

    /** @param array<string, mixed> $extra */
    private function send(string $action, array $extra = []): string
    {
        $before = count($this->mails);
        $this->controller->{$action}($this->json(['email' => self::EMAIL] + $extra));
        self::assertCount($before + 1, $this->mails);

        return $this->lastMail()['otp'];
    }

    private function verify(string $code, string $purpose): bool
    {
        $body = ['email' => self::EMAIL, 'otp' => $code] + ($purpose !== '' ? ['purpose' => $purpose] : []);
        try {
            $response = $this->controller->verifyOtp($this->json($body));
        } catch (ValidationException) {
            return false;
        }
        $data = json_decode((string) $response->getContent(), true)['data'] ?? [];

        return $purpose !== '' ? ($data['reset_token'] ?? '') !== '' : ($data['verified'] ?? false) === true;
    }

    private function guessWrong(string $code, string $purpose, int $times): void
    {
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < $times; $i++) {
            self::assertFalse($this->verify($wrong, $purpose));
        }
    }

    /** @return array{type: string, otp: string} */
    private function lastMail(): array
    {
        self::assertNotSame([], $this->mails, 'no mail reached the email channel');

        return $this->mails[count($this->mails) - 1];
    }

    /** @param array<string, mixed> $body */
    private function json(array $body): Request
    {
        return Request::create('/', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function encoded(string $email): string
    {
        return str_replace(['/', '+', '='], ['_', '-', ''], base64_encode($email));
    }

    private function captureMail(): void
    {
        $mails = &$this->mails;
        $channel = new class ($mails) implements NotificationChannel {
            /** @param list<array{type: string, otp: string}> $mails */
            public function __construct(private array &$mails)
            {
            }

            public function getChannelName(): string
            {
                return 'email';
            }

            public function send(Notifiable $notifiable, array $data): bool
            {
                $this->mails[] = [
                    'type' => $notifiable->getNotifiableType() === 'password_reset_recipient'
                        ? 'password_reset'
                        : 'email_verification',
                    'otp' => (string) ($data['otp'] ?? $data['data']['otp'] ?? ''),
                ];
                return true;
            }

            public function format(array $data, Notifiable $notifiable): array
            {
                return $data;
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function getConfig(): array
            {
                return [];
            }
        };
        container($this->context)->get(NotificationDispatcher::class)->getChannelManager()->replaceChannel($channel);
    }
}
