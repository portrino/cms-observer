<?php

declare(strict_types=1);

namespace App\Tests\Functional\Mcp;

use App\Entity\ApiToken;
use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\CoreRelease;
use App\Entity\Typo3\ReleaseType;
use App\Entity\Typo3\TerExtensionVersion;
use App\Entity\User;
use App\Tests\Functional\CreatesUserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The MCP endpoint as an AI agent calls it: handshake, then tool calls with an API token.
 */
class McpServerTest extends WebTestCase
{
    use CreatesUserTrait;

    private const string TOKEN = 'mcp-test-token';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTPS' => 'on']);
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->user = $this->createUser('mcp@example.test', 'MCP Tester', 'password');
        $this->entityManager->persist(new ApiToken($this->user, 'Agent', hash('sha256', self::TOKEN)));
        $this->entityManager->flush();
        // the limits live in the filesystem cache, beyond one test
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testOnlyAValidApiTokenOpensTheEndpoint(): void
    {
        foreach ([null, 'wrong-token'] as $token) {
            $this->initialize($token);
            self::assertResponseStatusCodeSame(401, $token ?? 'no token');
        }

        $this->client->request('GET', '/', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN]);
        self::assertResponseRedirects('https://localhost/login', message: 'a token is no login to the web interface');

        $this->client->loginUser($this->user);
        $this->initialize(null);
        self::assertResponseStatusCodeSame(401, 'a session of the web interface is no token');

        $this->client->setServerParameter('HTTP_HOST', 'attacker.test');
        $this->initialize(self::TOKEN);
        self::assertResponseStatusCodeSame(403, 'only the host of DEFAULT_URI');
    }

    public function testRevokedTokensAreRejected(): void
    {
        $this->client->loginUser($this->user);
        $crawler = $this->client->request('GET', '/settings/api-tokens');
        $this->client->submit($crawler->selectButton('Create token')->form(['form[name]' => 'Laptop']));
        $crawler = $this->client->followRedirect();
        $token = $crawler->filter('#apiTokenCreated code')->text();
        self::assertStringStartsWith('cmso_api_', $token);
        self::assertSame('Laptop', $this->entityManager->getRepository(ApiToken::class)->findOneBy(['tokenHash' => hash('sha256', $token)])?->getName(), 'stored as its hash');
        self::assertSame(['Laptop', 'Agent'], $crawler->filter('#apiTokens .fw-semibold')->each(static fn (Crawler $name): string => $name->text()));

        $this->initialize($token);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#apiTokenCreated', 'shown once');

        $crawler = $this->client->request('GET', '/settings/api-tokens');
        self::assertSelectorTextContains('#apiTokens li:first-child', 'last used');
        $this->client->submit($crawler->filter('#apiTokens li:first-child')->selectButton('Revoke')->form());
        $this->initialize($token);
        self::assertResponseStatusCodeSame(401);
    }

    public function testToolsAnswerWithTheDataOfTheProjects(): void
    {
        $site = $this->typo3Site();

        $projects = $this->callTool('list_projects', ['cms' => 'typo3']);
        self::assertSame(['Agency Website'], array_column($projects, 'name'));
        self::assertSame(['13.4.20', '8.3.14', [], []], [$projects[0]['core'], $projects[0]['php'], $projects[0]['outdated'], $projects[0]['insecure']]);
        self::assertSame(['total' => 2, 'updatable' => 0, 'insecureCount' => 1], $projects[0]['packages']);

        $project = $this->callTool('get_project', ['id' => $site->getId()]);
        self::assertSame(['news', 'powermail'], array_column($project['packages'], 'name'));
        self::assertStringNotContainsString($site->getTokenHash(), json_encode($project, \JSON_THROW_ON_ERROR), 'nothing internal');

        self::assertCount(1, $this->callTool('find_projects_by_package', ['package' => 'georgringer/news', 'version' => '<12.3.2']));
        self::assertCount(1, $this->callTool('find_projects_by_package', ['package' => 'NEWS']), 'by extension key too');
        self::assertSame([], $this->callTool('find_projects_by_package', ['package' => 'news', 'version' => '^13']));
        self::assertSame('Invalid version constraint "not a version".', $this->callTool('find_projects_by_package', ['package' => 'news', 'version' => 'not a version'], error: true));

        $issues = $this->callTool('list_security_issues');
        self::assertSame(['powermail'], array_column($issues[0]['insecurePackages'], 'name'));
        self::assertSame([], $issues[0]['insecure'], 'core, PHP and database are fine');

        $check = $this->callTool('get_upgrade_check', ['id' => $site->getId()]);
        self::assertSame(['blocker', 'compatible'], array_column($check['targetMajors'][14], 'status'));
        self::assertSame(['news', 'powermail'], array_column($check['targetMajors'][14], 'package'));

        $blockers = $this->callTool('list_upgrade_blockers');
        self::assertSame(14, $blockers['blocked'][0]['targetMajor']);
        self::assertSame(['news'], array_column($blockers['blocked'][0]['blockingPackages'], 'package'));
        self::assertSame(['blocked' => [], 'notChecked' => [['id' => $site->getId(), 'name' => 'Agency Website', 'coreVersion' => '13.4.20']]], $this->callTool('list_upgrade_blockers', ['targetMajor' => 15]), 'no all-clear for a major that is not released');
        self::assertSame('Unknown CMS "drupal", use one of: typo3, wordpress, craft.', $this->callTool('list_projects', ['cms' => 'drupal'], error: true));
    }

    public function testAnAgentIsThrottledPerToken(): void
    {
        for ($request = 1; $request <= 60; ++$request) {
            $this->client->request('GET', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN]);
            self::assertNotSame(429, $this->client->getResponse()->getStatusCode(), 'request '.$request);
        }
        $this->initialize(self::TOKEN);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');

        $this->initialize('another-token');
        self::assertResponseStatusCodeSame(401, 'other tokens go on');
    }

    private function typo3Site(): Site
    {
        $site = new Site('Agency Website', CmsType::Typo3, 'https://agency.test', 'hash-mcp');
        $site->recordReport('13.4.20', '8.3.14', '10.11.19-MariaDB');
        $this->entityManager->persist($site);
        $this->entityManager->persist(new SitePackage($site, 'news', 'News', '12.3.1', true, 'georgringer/news'));
        $this->entityManager->persist($powermail = new SitePackage($site, 'powermail', 'Powermail', '12.0.0', true, 'in2code/powermail'));
        $powermail->setVersionStatus(true, false, '12.0.0');
        foreach (['13.4.20', '14.0.0'] as $version) {
            $this->entityManager->persist(new CoreRelease(
                version: $version,
                releaseDate: new \DateTimeImmutable('2025-11-11'),
                type: ReleaseType::Regular,
                latestVersion: $version,
                isActive: true,
                insecure: false,
                maintainedUntil: new \DateTimeImmutable('2029-06-30'),
                eltsUntil: new \DateTimeImmutable('2032-06-30'),
            ));
        }
        foreach (['news' => ['12.3.1', '12, 13'], 'powermail' => ['12.0.0', '13, 14']] as $key => [$version, $majors]) {
            $this->entityManager->persist(new TerExtensionVersion(
                extensionKey: $key,
                version: $version,
                title: ucfirst($key),
                insecure: false,
                description: null,
                uploadComment: null,
                state: 'stable',
                typo3Versions: $majors,
                uploadDate: null,
            ));
        }
        $this->entityManager->flush();

        return $site;
    }

    private function initialize(?string $token): ?string
    {
        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]], $token);

        return $this->client->getResponse()->headers->get('Mcp-Session-Id');
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return ($error is true ? string : mixed) the decoded result of the tool, or its error message
     */
    private function callTool(string $name, array $arguments = [], bool $error = false): mixed
    {
        $session = $this->initialize(self::TOKEN);
        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], self::TOKEN, $session);
        $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]], self::TOKEN, $session);
        self::assertResponseIsSuccessful();
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['result'];
        self::assertSame($error, $result['isError'], json_encode($result, \JSON_THROW_ON_ERROR));

        return $error ? $result['content'][0]['text'] : json_decode($result['content'][0]['text'], true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function post(array $message, ?string $token, ?string $session = null): void
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
        if (null !== $token) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        if (null !== $session) {
            $headers += ['HTTP_MCP_SESSION_ID' => $session, 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'];
        }
        $this->client->request('POST', '/mcp', server: $headers, content: json_encode($message, \JSON_THROW_ON_ERROR));
    }
}
