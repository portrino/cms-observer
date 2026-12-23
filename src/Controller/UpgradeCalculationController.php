<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\UpgradeItem;
use App\Dto\UpgradeSupportChart;
use App\Entity\Site;
use App\Entity\UpgradeCalculation;
use App\Entity\UpgradeCalculationVersion;
use App\Entity\UpgradeSection;
use App\Form\UpgradeCalculationVersionType;
use App\Repository\AgencySettingsRepository;
use App\Repository\UpgradeCalculationRepository;
use App\Service\UpgradeCalculationDrafter;
use App\Service\UpgradeCalculationRefresher;
use App\Service\UpgradeEstimateFinder;
use App\Service\UpgradeTotals;
use App\Service\UpgradeVersionComparison;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\SubmitButton;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Major-upgrade calculations of a project. Saving always creates a new version (ADR-0004).
 */
class UpgradeCalculationController extends AbstractController
{
    public function __construct(
        private readonly UpgradeCalculationDrafter $drafter,
        private readonly EntityManagerInterface $entityManager,
        private readonly UpgradeEstimateFinder $estimateFinder,
    ) {
    }

    #[Route('/projects/{id}/calculations', name: 'upgrade_calculation_index', methods: ['GET'])]
    public function index(Site $site, UpgradeCalculationRepository $repository): Response
    {
        $this->denyUnsupported($site);

        return $this->render('upgrade_calculation/index.html.twig', [
            'site' => $site,
            'calculations' => $repository->findBy(['site' => $site], ['createdAt' => 'DESC']),
            'targetMajors' => $this->drafter->targetMajors($site),
        ]);
    }

    #[Route('/projects/{id}/calculations/new', name: 'upgrade_calculation_new', methods: ['GET', 'POST'])]
    public function new(
        Site $site,
        Request $request,
        UpgradeCalculationRepository $repository,
        AgencySettingsRepository $settingsRepository,
        #[MapQueryParameter] int $target,
    ): Response {
        $this->denyUnsupported($site);
        if (!in_array($target, $this->drafter->targetMajors($site), true)) {
            throw $this->createNotFoundException('No upgrade to this major is possible.');
        }

        $previous = $repository->findOneBy(['site' => $site], ['createdAt' => 'DESC', 'id' => 'DESC'])?->getLatestVersion();
        $data = UpgradeCalculationVersionType::dataFrom($this->drafter->draft($site, $target), $previous, $settingsRepository->get());
        // the notes, e.g. the schedule, belong to the previous upgrade, not to this one
        $data['headerNotes'] = null;
        $form = $this->createForm(UpgradeCalculationVersionType::class, $data);
        $form->handleRequest($request);
        $calculation = new UpgradeCalculation($site, (int) $site->getCurrentCoreVersion(), $target);
        if (self::isPreview($form)) {
            return $this->preview($calculation, $form);
        }
        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($calculation);

            return $this->saveVersion($calculation, $form);
        }

        return $this->render('upgrade_calculation/edit.html.twig', [
            'site' => $site,
            'title' => new TranslatableMessage('calculation.title.new', ['upgrade' => sprintf('%s %d → %d', $site->getType()->label(), (int) $site->getCurrentCoreVersion(), $target)]),
            'form' => $form,
            'estimates' => $this->estimateFinder->find($site, $target),
            'cancelUrl' => $this->generateUrl('upgrade_calculation_index', ['id' => $site->getId()]),
        ]);
    }

    #[Route('/calculations/{id}', name: 'upgrade_calculation_show', methods: ['GET'])]
    public function show(UpgradeCalculation $calculation, #[MapQueryParameter] ?int $version = null): Response
    {
        return $this->render('upgrade_calculation/show.html.twig', $this->viewOf($calculation, $this->findVersion($calculation, $version)));
    }

    /**
     * @return array<string, mixed>
     */
    private function viewOf(UpgradeCalculation $calculation, UpgradeCalculationVersion $version): array
    {
        $phases = $this->drafter->supportPhases($calculation);

        return [
            'site' => $calculation->getSite(),
            'calculation' => $calculation,
            'version' => $version,
            'sections' => UpgradeSection::cases(),
            'totals' => new UpgradeTotals($version->getItems(), $version->getManagementPercent()),
            'supportPhases' => $phases,
            'supportChart' => [] !== $phases ? UpgradeSupportChart::of($phases, new \DateTimeImmutable()) : null,
        ];
    }

    /** Two versions, by default the given or latest one and the one before it */
    #[Route('/calculations/{id}/compare', name: 'upgrade_calculation_compare', methods: ['GET'])]
    public function compare(UpgradeCalculation $calculation, #[MapQueryParameter] ?int $from = null, #[MapQueryParameter] ?int $to = null): Response
    {
        $new = $this->findVersion($calculation, $to);
        $versions = $calculation->getVersions();
        // newest first: the previous version follows the new one
        $previous = $versions[(int) array_search($new, $versions, true) + 1] ?? null;
        $old = null !== $from ? $this->findVersion($calculation, $from) : $previous;
        if (null === $old) {
            throw $this->createNotFoundException('The first version has nothing to compare with.');
        }

        return $this->render('upgrade_calculation/compare.html.twig', [
            'site' => $calculation->getSite(),
            'calculation' => $calculation,
            'comparison' => new UpgradeVersionComparison($old, $new),
            'sections' => UpgradeSection::cases(),
        ]);
    }

    #[Route('/calculations/{id}/edit', name: 'upgrade_calculation_edit', methods: ['GET', 'POST'])]
    public function edit(UpgradeCalculation $calculation, Request $request, #[MapQueryParameter] ?int $version = null): Response
    {
        $base = $this->findVersion($calculation, $version);

        return $this->versionForm($calculation, $base, UpgradeCalculationVersionType::dataFrom($base->getItems(), $base), $request, 'calculation.title.edit');
    }

    /**
     * The edit form with the package rows brought up to the latest report; nothing is saved until
     * someone saves it as a new version.
     */
    #[Route('/calculations/{id}/refresh', name: 'upgrade_calculation_refresh', methods: ['GET', 'POST'])]
    public function refresh(UpgradeCalculation $calculation, Request $request, UpgradeCalculationRefresher $refresher, TranslatorInterface $translator, #[MapQueryParameter] ?int $version = null): Response
    {
        $base = $this->findVersion($calculation, $version);
        $refreshed = $refresher->refresh($calculation, $base);
        $data = UpgradeCalculationVersionType::dataFrom($refreshed['items'], $base, review: array_keys($refreshed['review']));
        $reportedAt = $calculation->getSite()->getLastSeenAt();
        // saved with the version, so in the language of whoever refreshes
        $data['note'] = null !== $reportedAt ? $translator->trans('calculation.refreshed_of', ['date' => $reportedAt]) : $translator->trans('calculation.refreshed');

        return $this->versionForm($calculation, $base, $data, $request, 'calculation.title.refresh', $refreshed['changes'], array_filter($refreshed['review']));
    }

    /**
     * @param array<string, mixed>       $data
     * @param list<string>|null          $changes  of a refresh, null when editing
     * @param array<string, UpgradeItem> $previous of a refresh: the previous version of the rows to check, by package
     */
    private function versionForm(UpgradeCalculation $calculation, UpgradeCalculationVersion $base, array $data, Request $request, string $action, ?array $changes = null, array $previous = []): Response
    {
        $form = $this->createForm(UpgradeCalculationVersionType::class, $data);
        $form->handleRequest($request);
        if (self::isPreview($form)) {
            return $this->preview($calculation, $form);
        }
        if ($form->isSubmitted() && $form->isValid()) {
            return $this->saveVersion($calculation, $form);
        }

        return $this->render('upgrade_calculation/edit.html.twig', [
            'site' => $calculation->getSite(),
            'title' => new TranslatableMessage($action, ['upgrade' => sprintf('%s %d → %d', $calculation->getSite()->getType()->label(), $calculation->getFromMajor(), $calculation->getTargetMajor())]),
            'based_on' => $base,
            'changes' => $changes,
            'previous' => $previous,
            'form' => $form,
            'estimates' => $this->estimateFinder->find($calculation->getSite(), $calculation->getTargetMajor()),
            'cancelUrl' => $this->generateUrl('upgrade_calculation_show', ['id' => $calculation->getId(), 'version' => $base->getId()]),
        ]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     */
    private function saveVersion(UpgradeCalculation $calculation, FormInterface $form): Response
    {
        $this->entityManager->persist(self::versionFrom($calculation, $form));
        $this->entityManager->flush();

        $this->addFlash('success', 'calculation.saved');

        return $this->redirectToRoute('upgrade_calculation_show', ['id' => $calculation->getId()]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     */
    private static function isPreview(FormInterface $form): bool
    {
        $button = $form->get('preview');

        return $button instanceof SubmitButton && $button->isClicked();
    }

    /**
     * The calculation as it would be printed, or what is wrong with it; nothing is saved.
     *
     * @param FormInterface<array<string, mixed>> $form
     */
    private function preview(UpgradeCalculation $calculation, FormInterface $form): Response
    {
        if (!$form->isValid()) {
            return $this->render('upgrade_calculation/preview.html.twig', ['errors' => $form->getErrors(true)], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $this->render('upgrade_calculation/preview.html.twig', $this->viewOf($calculation, self::versionFrom($calculation, $form)));
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     */
    private static function versionFrom(UpgradeCalculation $calculation, FormInterface $form): UpgradeCalculationVersion
    {
        $data = $form->getData();

        return new UpgradeCalculationVersion(
            calculation: $calculation,
            author: trim((string) $data['author']),
            hourlyRate: (float) $data['hourlyRate'],
            managementPercent: (float) $data['managementPercent'],
            final: (bool) $data['final'],
            items: UpgradeCalculationVersionType::itemsFrom($data),
            note: $data['note'] ?? null,
            remarks: $data['remarks'] ?? null,
            headerNotes: $data['headerNotes'] ?? null,
        );
    }

    /** The given version of this calculation, or its latest one */
    private function denyUnsupported(Site $site): void
    {
        if (!$this->drafter->supports($site)) {
            throw $this->createNotFoundException(sprintf('No upgrade calculations for %s projects yet.', $site->getType()->label()));
        }
    }

    private function findVersion(UpgradeCalculation $calculation, ?int $versionId): UpgradeCalculationVersion
    {
        foreach ($calculation->getVersions() as $version) {
            if (null === $versionId || $version->getId() === $versionId) {
                return $version;
            }
        }

        throw $this->createNotFoundException('No such version of this calculation.');
    }
}
