<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Entity\User;
use App\Tests\Functional\CreatesUserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class AccountControllerTest extends WebTestCase
{
    use CreatesUserTrait;

    public function testSettingsOpenOnTheAccountWithASubmenuOfAllSections(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('settings-nav@example.test', 'Nav', 'password'));

        $client->request('GET', '/settings');
        self::assertResponseRedirects('/settings/account');

        $crawler = $client->followRedirect();
        self::assertSame(['Account & Security', 'Appearance', 'Planning', 'API tokens'], $crawler->filter('nav[aria-label="Settings"] a')->each(static fn (Crawler $link): string => trim($link->text())));
        self::assertSelectorTextContains('nav[aria-label="Settings"] a.active[aria-current="page"]', 'Account & Security');
        self::assertSelectorNotExists('.sidebar-user a[href="/profile"]', 'the user menu only links the settings');

        $client->clickLink('Appearance');
        self::assertSelectorExists('#appearance-form');
        self::assertSelectorTextContains('nav[aria-label="Settings"] a.active', 'Appearance');
    }

    public function testSavingProfileChangesPersistsThem(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $user = $this->createUser('profile-save@example.test', 'Original Name', 'current-password');
        $client->loginUser($user);

        $client->request('GET', '/settings/account');
        $client->submitForm('Save', [
            'account[name]' => 'Updated Name',
            'account[email]' => 'profile-save@example.test',
            'account[currentPassword]' => 'current-password',
        ]);

        self::assertResponseRedirects('/settings/account');
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Account updated.');

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $reloaded = $entityManager->getRepository(User::class)->find($user->getId());

        self::assertNotNull($reloaded);
        self::assertSame('Updated Name', $reloaded->getName());
    }

    public function testSavingWithWrongCurrentPasswordIsRejected(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $user = $this->createUser('profile-wrongpw@example.test', 'Original Name', 'current-password');
        $client->loginUser($user);

        $client->request('GET', '/settings/account');
        $client->submitForm('Save', [
            'account[name]' => 'Updated Name',
            'account[email]' => 'profile-wrongpw@example.test',
            'account[currentPassword]' => 'not-the-right-password',
        ]);

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.invalid-feedback', 'Current password is incorrect.');

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $reloaded = $entityManager->getRepository(User::class)->find($user->getId());

        self::assertSame('Original Name', $reloaded?->getName());
    }
}
