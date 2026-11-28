<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Form\AccountType;
use App\Repository\UserRepository;
use App\Security\TotpSecretEncryptor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Account and security: name, e-mail, password. 2FA is the TwoFactorController.
 */
class AccountController extends AbstractController
{
    #[Route('/settings', name: 'app_settings')]
    public function index(): Response
    {
        return $this->redirectToRoute('app_settings_account');
    }

    #[Route('/settings/account', name: 'app_settings_account')]
    public function edit(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        UserRepository $userRepository,
        TotpSecretEncryptor $encryptor,
        TranslatorInterface $translator,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();

        $form = $this->createForm(AccountType::class, ['name' => $user->getName(), 'email' => $user->getEmail()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $currentPassword = (string) $form->get('currentPassword')->getData();
            $conflict = $userRepository->findOneByEmail($data['email']);

            if (!$passwordHasher->isPasswordValid($user, $currentPassword)) {
                $form->get('currentPassword')->addError(new FormError($translator->trans('account.error.password')));
            } elseif (null !== $conflict && $conflict !== $user) {
                $form->get('email')->addError(new FormError($translator->trans('account.error.email')));
            } else {
                $this->applyAccount($user, $data, $passwordHasher);
                $entityManager->flush();
                $this->addFlash('success', 'account.updated');

                return $this->redirectToRoute('app_settings_account');
            }
        }

        return $this->render('settings/account.html.twig', [
            'form' => $form,
            'twoFactorAvailable' => $encryptor->isConfigured(),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyAccount(User $user, array $data, UserPasswordHasherInterface $passwordHasher): void
    {
        $user->setName($data['name']);
        $user->setEmail($data['email']);

        // an empty new password keeps the current one
        if (null !== $data['plainPassword'] && '' !== $data['plainPassword']) {
            $user->setPassword($passwordHasher->hashPassword($user, $data['plainPassword']));
        }
    }
}
