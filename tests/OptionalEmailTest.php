<?php

declare(strict_types=1);

namespace Glueful\Extensions\Users\Tests;

use Glueful\Application;
use Glueful\Auth\PasswordHasher;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Migrations\MigrationManager;
use Glueful\Extensions\Users\Exceptions\EmailRequiredException;
use Glueful\Extensions\Users\Models\User;
use Glueful\Extensions\Users\Repositories\UserRepository;
use Glueful\Framework;
use Glueful\Routing\RouteManifest;
use Glueful\Services\FileFinder;
use PHPUnit\Framework\TestCase;

/**
 * Accounts without an email: only username + password are required, and the shipped schema
 * (migration 001's `users.email`, nullable with a separate unique index) admits any number of
 * them while keeping a present address unique.
 */
final class OptionalEmailTest extends TestCase
{
    private string $appPath;
    private Application $app;
    private ApplicationContext $context;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        RouteManifest::reset();
        $this->appPath = sys_get_temp_dir() . '/glueful-optemail-' . uniqid();
        $cfg = $this->appPath . '/config';
        mkdir($cfg, 0755, true);
        file_put_contents($cfg . '/app.php', "<?php\nreturn ['name'=>'T','env'=>'testing','debug'=>true];");
        file_put_contents(
            $cfg . '/database.php',
            "<?php\nreturn ['engine'=>'sqlite','sqlite'=>['primary'=>':memory:'],'pooling'=>['enabled'=>false]];"
        );
        file_put_contents(
            $cfg . '/cache.php',
            "<?php\nreturn ['enabled'=>true,'default'=>'array','stores'=>['array'=>['driver'=>'array']]];"
        );
        file_put_contents($cfg . '/security.php', "<?php\nreturn ['csrf'=>['enabled'=>false]];");
        file_put_contents($cfg . '/session.php', "<?php\nreturn ['jwt_key'=>'test'];");
        $this->app = Framework::create($this->appPath)->boot(allowReboot: true);
        $this->context = $this->app->getContainer()->get(ApplicationContext::class);

        $this->connection = $this->app->getContainer()->get('database');
        $migrations = dirname(__DIR__) . '/migrations';
        $manager = new MigrationManager($migrations, new FileFinder(), null, $this->connection);
        foreach (['001_CreateUsersTable.php', '002_CreateProfilesTable.php'] as $file) {
            self::assertSame([], $manager->migrate($migrations . '/' . $file)['failed'], "{$file} must apply");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->appPath) && is_dir($this->appPath)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->appPath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->appPath);
        }
        parent::tearDown();
    }

    public function testAccountsCanBeCreatedWithoutAnEmailAndNeverCollide(): void
    {
        $repo = $this->repo();
        $first = $repo->create(['username' => 'till-1', 'password' => $this->hash()]);
        $second = $repo->create(['username' => 'till-2', 'password' => $this->hash(), 'email' => null]);
        $third = $repo->create(['username' => 'till-3', 'password' => $this->hash(), 'email' => '  ']);

        foreach ([$first, $second, $third] as $uuid) {
            $this->assertEmailIsNull($repo, $uuid);
        }
    }

    public function testAPresentEmailIsStillValidatedAndUnique(): void
    {
        $repo = $this->repo();
        $repo->create(['username' => 'amy', 'password' => $this->hash(), 'email' => 'amy@x.test']);

        try {
            $repo->create(['username' => 'amy2', 'password' => $this->hash(), 'email' => 'amy@x.test']);
            self::fail('a duplicate email must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid email format');
        $repo->create(['username' => 'bob', 'password' => $this->hash(), 'email' => 'not-an-email']);
    }

    public function testUsernameAndPasswordAreStillRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Field 'password' is required");
        $this->repo()->create(['username' => 'nopass']);
    }

    public function testUpdateClearsAnEmailToNull(): void
    {
        $repo = $this->repo();
        $uuid = $repo->create(['username' => 'cara', 'password' => $this->hash(), 'email' => 'cara@x.test']);

        $repo->update($uuid, ['email' => '']);

        $this->assertEmailIsNull($repo, $uuid);
    }

    public function testClearingTheEmailIsRefusedWhileTwoFactorIsOn(): void
    {
        $repo = $this->repo();
        $uuid = $repo->create(['username' => 'dan', 'password' => $this->hash(), 'email' => 'dan@x.test']);
        $this->connection->table('users')->where('uuid', $uuid)->update(['two_factor_enabled' => true]);

        try {
            $repo->update($uuid, ['email' => null]);
            self::fail('clearing the email of a 2FA account must be refused');
        } catch (EmailRequiredException $e) {
            self::assertSame($uuid, $e->userUuid());
            self::assertSame(422, $e->getStatusCode());
        }
        self::assertSame('dan@x.test', $repo->findByUuid($uuid)['email'] ?? null);
    }

    public function testTheUserModelCarriesANullEmail(): void
    {
        $user = User::fromArray(['uuid' => 'u1', 'username' => 'eve', 'email' => null]);

        self::assertNull($user->email);
        self::assertNull($user->toArray()['email']);
        self::assertNull(User::fromArray(['uuid' => 'u2', 'username' => 'fay'])->email);
    }

    private function assertEmailIsNull(UserRepository $repo, string $uuid): void
    {
        $row = $repo->findByUuid($uuid);
        self::assertIsArray($row);
        self::assertArrayHasKey('email', $row);
        self::assertNull($row['email']);
    }

    private function repo(): UserRepository
    {
        return new UserRepository($this->connection, null, $this->context);
    }

    private function hash(): string
    {
        return (new PasswordHasher())->hash('secret-123');
    }
}
