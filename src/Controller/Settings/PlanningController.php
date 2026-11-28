<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Form\AgencySettingsType;
use App\Repository\AgencySettingsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The planning settings of the agency: defaults of the upgrade calculations.
 */
class PlanningController extends AbstractController
{
    #[Route('/settings/planning', name: 'app_settings_planning')]
    public function edit(Request $request, AgencySettingsRepository $repository, EntityManagerInterface $entityManager): Response
    {
        $settings = $repository->get();
        $form = $this->createForm(AgencySettingsType::class, [
            'defaultHourlyRate' => $settings->getDefaultHourlyRate(),
            'defaultManagementPercent' => $settings->getDefaultManagementPercent(),
            'packagistVendors' => implode(', ', $settings->getPackagistVendors()),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $settings->setUpgradeCalculationDefaults(
                null !== $data['defaultHourlyRate'] ? (float) $data['defaultHourlyRate'] : null,
                null !== $data['defaultManagementPercent'] ? (float) $data['defaultManagementPercent'] : null,
            );
            $settings->setPackagistVendors($data['packagistVendors']);
            $entityManager->persist($settings);
            $entityManager->flush();
            $this->addFlash('success', 'settings.saved');

            return $this->redirectToRoute('app_settings_planning');
        }

        return $this->render('settings/planning.html.twig', ['form' => $form]);
    }
}
