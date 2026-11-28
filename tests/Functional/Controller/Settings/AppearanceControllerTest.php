<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Entity\Theme;
use App\Entity\User;
use App\Tests\Functional\CreatesUserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AppearanceControllerTest extends WebTestCase
{
    use CreatesUserTrait;

    public function testTheChosenThemeIsSavedAndRendered(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('theme@example.test', 'Theme', 'password'));

        $crawler = $client->request('GET', '/settings/appearance');
        self::assertSelectorExists('body[data-theme-system]', 'follows the system by default');
        self::assertCheckboxChecked('appearance[theme]', 'system');

        $client->submit($crawler->filter('#appearance-form')->form(['appearance[theme]' => 'dark']));
        self::assertResponseRedirects('/settings/appearance');
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Appearance saved.');
        self::assertSelectorExists('body[data-bs-theme="dark"]');
        self::assertSelectorNotExists('body[data-theme-system]');
        $user = static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'theme@example.test']);
        self::assertSame(Theme::Dark, $user?->getTheme());
    }

    public function testTheLoginFollowsTheSystem(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->request('GET', '/login');
        self::assertSelectorExists('body[data-theme-system][data-bs-theme="light"]');
    }
}
