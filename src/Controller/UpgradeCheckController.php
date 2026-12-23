<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Repository\UpgradeCalculationRepository;
use App\Service\UpgradeCheck;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Whether the packages and the server of a project are ready for newer core versions; nothing is saved.
 */
class UpgradeCheckController extends AbstractController
{
    /** The next TYPO3 majors side by side, for WordPress the latest version */
    #[Route('/projects/{id}/upgrade-check', name: 'upgrade_check', methods: ['GET'])]
    public function __invoke(Site $site, UpgradeCheck $check, UpgradeCalculationRepository $calculationRepository): Response
    {
        if (CmsType::WordPress === $site->getType()) {
            return $this->render('upgrade_check/wordpress.html.twig', ['site' => $site, ...$check->wordpress($site)]);
        }
        if (CmsType::Typo3 !== $site->getType()) {
            throw $this->createNotFoundException(sprintf('No upgrade check for %s projects yet.', $site->getType()->label()));
        }

        // oldest first, so the newest one per target major is kept
        $calculations = [];
        foreach ($calculationRepository->findBy(['site' => $site, 'fromMajor' => (int) $site->getCurrentCoreVersion()], ['createdAt' => 'ASC', 'id' => 'ASC']) as $calculation) {
            $calculations[$calculation->getTargetMajor()] = $calculation;
        }

        return $this->render('upgrade_check/show.html.twig', ['site' => $site, 'calculations' => $calculations, ...$check->typo3($site)]);
    }
}
