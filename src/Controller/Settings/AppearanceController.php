<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Form\AppearanceType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * How the interface looks for the user: theme and language.
 */
class AppearanceController extends AbstractController
{
    #[Route('/settings/appearance', name: 'app_settings_appearance')]
    public function edit(Request $request, EntityManagerInterface $entityManager): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $form = $this->createForm(AppearanceType::class, ['theme' => $user->getTheme(), 'locale' => $user->getLocale() ?? '']);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $user->setTheme($data['theme']);
            $locale = $data['locale'] ?? null;
            $user->setLocale(null !== $locale && '' !== $locale ? $locale : null);
            $entityManager->flush();
            $this->addFlash('success', 'appearance.saved');

            return $this->redirectToRoute('app_settings_appearance');
        }

        return $this->render('settings/appearance.html.twig', ['form' => $form]);
    }
}
