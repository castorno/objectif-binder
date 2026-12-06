<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateUserCommandTest extends KernelTestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    private EntityManagerInterface $em;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();

        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tester = new CommandTester(new Application($kernel)->find('app:user:create'));
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        $this->em->close();

        parent::tearDown();
    }

    public function testCreatesAnAccountThatCanSignInWithThePasswordTyped(): void
    {
        $email = $this->uniqueEmail();

        // Typed with spaces and capitals: stored as the registration route would.
        self::assertSame(Command::SUCCESS, $this->create(' '.strtoupper($email).' ', [self::PASSWORD, self::PASSWORD]));

        $user = $this->findUser($email);
        self::assertNotNull($user);
        self::assertSame(['ROLE_USER'], $user->getRoles());
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, self::PASSWORD));
    }

    public function testCreatesAnAdministratorWithTheOption(): void
    {
        $email = $this->uniqueEmail();

        self::assertSame(Command::SUCCESS, $this->create($email, [self::PASSWORD, self::PASSWORD], admin: true));

        self::assertSame([User::ROLE_ADMIN, 'ROLE_USER'], $this->findUser($email)?->getRoles());
    }

    public function testRefusesTwoDifferentPasswords(): void
    {
        $email = $this->uniqueEmail();

        self::assertSame(Command::FAILURE, $this->create($email, [self::PASSWORD, 'another long passphrase 42']));

        self::assertStringContainsString('The two passwords differ.', $this->tester->getDisplay());
        self::assertNull($this->findUser($email));
    }

    public function testAppliesTheRulesOfTheRegistrationRoute(): void
    {
        $email = $this->uniqueEmail();

        self::assertSame(Command::FAILURE, $this->create($email, ['short', 'short']));
        self::assertStringContainsString('password:', $this->tester->getDisplay());

        self::assertSame(Command::FAILURE, $this->create('not-an-address', [self::PASSWORD, self::PASSWORD]));
        self::assertStringContainsString('email:', $this->tester->getDisplay());

        self::assertNull($this->findUser($email));
    }

    public function testRefusesAnAddressAlreadyInUse(): void
    {
        $email = $this->uniqueEmail();
        $this->create($email, [self::PASSWORD, self::PASSWORD]);

        self::assertSame(Command::FAILURE, $this->create(strtoupper($email), [self::PASSWORD, self::PASSWORD]));

        self::assertStringContainsString('already registered', $this->tester->getDisplay());
    }

    public function testNeedsATerminalToAskForThePassword(): void
    {
        $email = $this->uniqueEmail();

        self::assertSame(Command::FAILURE, $this->tester->execute(['email' => $email], ['interactive' => false]));

        self::assertStringContainsString('interactive terminal', $this->tester->getDisplay());
        self::assertNull($this->findUser($email));
    }

    /**
     * @param list<string> $typed what is typed at each question
     */
    private function create(string $email, array $typed, bool $admin = false): int
    {
        $this->tester->setInputs($typed);

        return $this->tester->execute(['email' => $email, '--admin' => $admin]);
    }

    private function uniqueEmail(): string
    {
        return 'create-'.uniqid().'@example.com';
    }

    private function findUser(string $email): ?User
    {
        $this->em->clear();

        return static::getContainer()->get(UserRepository::class)->findOneBy(['email' => $email]);
    }
}
