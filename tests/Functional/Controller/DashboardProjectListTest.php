<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Tests\Functional\CreatesUserTrait;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;

class DashboardProjectListTest extends WebTestCase
{
    use CreatesUserTrait;

    /**
     * The project list took almost two seconds for 40 projects while it queried the core
     * releases and the packages per project: more projects must not mean more queries.
     */
    public function testTheQueriesDontGrowWithTheProjects(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('project-list@example.test', 'Project List', 'password'));
        // the first request runs on the kernel of the setup, whose profile would count its inserts
        $client->request('GET', '/');

        $this->createSites(1, 2);
        $fewProjects = $this->queryCountOfTheList($client);
        $this->createSites(3, 20);

        self::assertSame($fewProjects, $this->queryCountOfTheList($client));
        self::assertSelectorCount(20, 'tbody a:contains("Project ")', 'every project listed');
    }

    private function queryCountOfTheList(KernelBrowser $client): int
    {
        $client->enableProfiler();
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    private function createSites(int $from, int $to): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        for ($number = $from; $number <= $to; ++$number) {
            $type = 0 === $number % 2 ? CmsType::WordPress : CmsType::Typo3;
            $site = new Site('Project '.$number, $type, 'https://load-'.$number.'.test', 'hash-list-'.$number);
            $site->recordReport(CmsType::Typo3 === $type ? '13.4.20' : '6.8.1', '8.3.14', '10.11.9-MariaDB');
            $entityManager->persist($site);
            foreach (['one', 'two', 'three'] as $package) {
                $entityManager->persist(new SitePackage($site, $package, ucfirst($package), '1.0.0', true));
            }
        }
        $entityManager->flush();
    }
}
