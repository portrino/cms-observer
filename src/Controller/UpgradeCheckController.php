<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Repository\UpgradeCalculationRepository;
use App\Service\Typo3\ServerRequirementChecker;
use App\Service\UpgradeCalculationDrafter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Whether the packages and the server of a project are ready for the next core majors, side by side; nothing is saved.
 */
class UpgradeCheckController extends AbstractController
{
    #[Route('/projects/{id}/upgrade-check', name: 'upgrade_check', methods: ['GET'])]
    public function __invoke(Site $site, UpgradeCalculationDrafter $drafter, ServerRequirementChecker $requirementChecker, UpgradeCalculationRepository $calculationRepository): Response
    {
        // the other CMS have no compatibility data yet, every package would be "check manually"
        if (CmsType::Typo3 !== $site->getType()) {
            throw $this->createNotFoundException(sprintf('No upgrade check for %s projects yet.', $site->getType()->label()));
        }

        $itemsByMajor = [];
        foreach ($drafter->targetMajors($site) as $major) {
            $itemsByMajor[$major] = $drafter->packageItems($site, $major);
        }

        // oldest first, so the newest one per target major is kept
        $calculations = [];
        foreach ($calculationRepository->findBy(['site' => $site, 'fromMajor' => (int) $site->getCurrentCoreVersion()], ['createdAt' => 'ASC', 'id' => 'ASC']) as $calculation) {
            $calculations[$calculation->getTargetMajor()] = $calculation;
        }

        return $this->render('upgrade_check/show.html.twig', [
            'site' => $site,
            'itemsByMajor' => $itemsByMajor,
            'calculations' => $calculations,
            'server' => $requirementChecker->check($site, array_keys($itemsByMajor)),
        ]);
    }
}
