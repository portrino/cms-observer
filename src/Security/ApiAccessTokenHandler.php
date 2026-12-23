<?php

declare(strict_types=1);

namespace App\Security;

use App\Repository\ApiTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * The API tokens of the users, for the MCP endpoint (ADR-0010). Hashed like the site tokens.
 */
class ApiAccessTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private readonly ApiTokenRepository $repository,
        private readonly SiteTokenFactory $tokenFactory,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        $token = $this->repository->findOneBy(['tokenHash' => $this->tokenFactory->hash($accessToken)])
            ?? throw new BadCredentialsException('Invalid API token.');
        // shown in the settings, so an unused token can be told apart and revoked
        $token->markUsed();
        $this->entityManager->flush();
        $user = $token->getUser();

        return new UserBadge($user->getUserIdentifier(), static fn () => $user);
    }
}
