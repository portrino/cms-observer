<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Repository\Typo3\CoreReleaseRepository as Typo3CoreReleaseRepository;
use App\Repository\UpgradeCalculationRepository;
use App\Repository\Wordpress\CoreReleaseRepository as WordpressCoreReleaseRepository;
use App\Service\ServerRequirementChecker;
use App\Service\UpgradeCalculationDrafter;
use App\Service\Wordpress\PackageChecker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Whether the packages and the server of a project are ready for newer core versions; nothing is saved.
 */
class UpgradeCheckController extends AbstractController
{
    public function __construct(private readonly ServerRequirementChecker $requirementChecker)
    {
    }

    /** The next TYPO3 majors side by side */
    #[Route('/projects/{id}/upgrade-check', name: 'upgrade_check', methods: ['GET'])]
    public function __invoke(Site $site, UpgradeCalculationDrafter $drafter, UpgradeCalculationRepository $calculationRepository, Typo3CoreReleaseRepository $coreReleaseRepository, WordpressCoreReleaseRepository $wordpressReleaseRepository, PackageChecker $packageChecker): Response
    {
        if (CmsType::WordPress === $site->getType()) {
            return $this->wordpress($site, $wordpressReleaseRepository, $packageChecker);
        }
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
            'server' => $this->requirementChecker->check($site, array_replace(array_fill_keys(array_keys($itemsByMajor), null), array_intersect_key($coreReleaseRepository->findRequirementsByMajor(), $itemsByMajor))),
        ]);
    }

    /** WordPress versions are steps of the same size, 6.9 to 7.0 like 7.0 to 7.1, so only the latest one counts */
    private function wordpress(Site $site, WordpressCoreReleaseRepository $coreReleaseRepository, PackageChecker $packageChecker): Response
    {
        $latest = null !== $site->getCurrentCoreVersion() ? $coreReleaseRepository->findLatest() : null;

        return $this->render('upgrade_check/wordpress.html.twig', [
            'site' => $site,
            'target' => $latest?->getVersion(),
            'packages' => null !== $latest ? $packageChecker->check($site, $latest->getVersion()) : [],
            'server' => null !== $latest ? $this->requirementChecker->check($site, [$latest->getVersion() => $latest->getRequirements()]) : [],
        ]);
    }
}
