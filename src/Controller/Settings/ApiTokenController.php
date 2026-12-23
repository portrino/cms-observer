<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\ApiToken;
use App\Entity\User;
use App\Repository\ApiTokenRepository;
use App\Security\SiteTokenFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The user's API tokens, with which AI agents read the Observer's data over MCP (ADR-0010).
 */
class ApiTokenController extends AbstractController
{
    #[Route('/settings/api-tokens', name: 'app_settings_api_tokens', methods: ['GET', 'POST'])]
    public function index(#[CurrentUser] User $user, Request $request, ApiTokenRepository $repository, SiteTokenFactory $tokenFactory, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createFormBuilder()
            ->add('name', TextType::class, ['label' => 'settings.api_token_name', 'help' => 'settings.api_token_name_help', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 100)]])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            [$token, $tokenHash] = $tokenFactory->generate(ApiToken::PREFIX);
            $entityManager->persist(new ApiToken($user, $form->get('name')->getData(), $tokenHash));
            $entityManager->flush();
            // shown once on the next page, only its hash is stored
            $this->addFlash('api_token', $token);

            return $this->redirectToRoute('app_settings_api_tokens');
        }

        return $this->render('settings/api_tokens.html.twig', [
            'form' => $form,
            'tokens' => $repository->findBy(['user' => $user], ['createdAt' => 'DESC', 'id' => 'DESC']),
        ]);
    }

    #[Route('/settings/api-tokens/{id}/revoke', name: 'app_settings_api_token_revoke', methods: ['POST'])]
    public function revoke(#[CurrentUser] User $user, ApiToken $token, Request $request, EntityManagerInterface $entityManager): Response
    {
        if ($token->getUser() !== $user || !$this->isCsrfTokenValid('revoke-api-token-'.$token->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $entityManager->remove($token);
        $entityManager->flush();
        $this->addFlash('success', 'settings.api_token_revoked');

        return $this->redirectToRoute('app_settings_api_tokens');
    }
}
