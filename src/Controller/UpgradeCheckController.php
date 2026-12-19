<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Service\UpgradeCalculationDrafter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Which packages of a project are ready for the next core majors, side by side; nothing is saved.
 */
class UpgradeCheckController extends AbstractController
{
    #[Route('/projects/{id}/upgrade-check', name: 'upgrade_check', methods: ['GET'])]
    public function __invoke(Site $site, UpgradeCalculationDrafter $drafter): Response
    {
        // the other CMS have no compatibility data yet, every package would be "check manually"
        if (CmsType::Typo3 !== $site->getType()) {
            throw $this->createNotFoundException(sprintf('No upgrade check for %s projects yet.', $site->getType()->label()));
        }

        $itemsByMajor = [];
        foreach ($drafter->targetMajors($site) as $major) {
            $itemsByMajor[$major] = $drafter->packageItems($site, $major);
        }

        return $this->render('upgrade_check/show.html.twig', [
            'site' => $site,
            'itemsByMajor' => $itemsByMajor,
        ]);
    }
}
