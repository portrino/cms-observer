<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class UserCreateCommandTest extends KernelTestCase
{
    public function testAsksForMissingValuesWithAHiddenPassword(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:user:create'));
        $tester->setInputs(['setup-admin@example.test', 'Setup Admin', 'secret-password']);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'setup-admin@example.test']);
        self::assertSame('Setup Admin', $user?->getName());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'secret-password'));
    }

    public function testStillTakesAllValuesAsArguments(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:user:create'));

        self::assertSame(Command::SUCCESS, $tester->execute(['email' => 'args@example.test', 'name' => 'Args', 'password' => 'secret'], ['interactive' => false]));
        self::assertNotNull(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'args@example.test']));
    }

    public function testCreatesNoLoginWhenThereIsOneAlready(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:user:create'));
        $tester->execute(['email' => 'first@example.test', 'name' => 'First', 'password' => 'secret'], ['interactive' => false]);
        $users = static::getContainer()->get(UserRepository::class);
        $before = $users->count();

        self::assertSame(Command::SUCCESS, $tester->execute(['--if-no-users' => true], ['interactive' => false]));
        self::assertStringContainsString('There is a login already', $tester->getDisplay());
        self::assertSame($before, $users->count());
    }

    public function testCreatesTheFirstLoginWithIfNoUsers(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:user:create'));
        static::getContainer()->get(EntityManagerInterface::class)->createQuery('DELETE FROM App\\Entity\\User')->execute();

        self::assertSame(Command::SUCCESS, $tester->execute(['email' => 'only@example.test', 'name' => 'Only', 'password' => 'secret', '--if-no-users' => true], ['interactive' => false]));
        self::assertNotNull(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'only@example.test']));
    }
}
