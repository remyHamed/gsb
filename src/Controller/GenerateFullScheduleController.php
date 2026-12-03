<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\GenerateFullScheduleRequest;
use App\Entity\Shift;
use App\Entity\Week;
use App\Service\Impl\WeekScheduleGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * POST /api/weeks/{id}/generate-full-schedule
 * Crée les shifts midi/soir, assigne les équipes, renvoie la semaine complète.
 */
#[Route('/api/weeks/{id}/generate-full-schedule', name: 'api_weeks_generate_full_schedule', methods: ['POST'])]
final class GenerateFullScheduleController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WeekScheduleGenerator $generator,
    ) {
    }

    public function __invoke(string $id, #[MapRequestPayload] GenerateFullScheduleRequest $payload): JsonResponse
    {
        $week = Uuid::isValid($id) ? $this->em->find(Week::class, $id) : null;
        if ($week === null) {
            throw $this->createNotFoundException('Semaine introuvable.');
        }

        $result = $this->generator->generate($week, $payload);

        $shifts = $result['shifts'];
        usort(
            $shifts,
            static fn (Shift $a, Shift $b): int => [$a->getDate(), $a->getStartTime()] <=> [$b->getDate(), $b->getStartTime()],
        );

        return $this->json([
            'id' => $week->getId()->toRfc4122(),
            'year' => $week->getYear(),
            'weekNumber' => $week->getWeekNumber(),
            'startDate' => $week->getStartDate()->format('Y-m-d'),
            'shifts' => array_map(static fn (Shift $s): array => [
                'id' => $s->getId()->toRfc4122(),
                'weekId' => $week->getId()->toRfc4122(),
                'date' => $s->getDate()->format('Y-m-d'),
                'startTime' => $s->getStartTime(),
                'endTime' => $s->getEndTime(),
                'skillsRequired' => $s->getSkillsRequired(),
                'assignedEmployeeIds' => array_values(array_map(
                    static fn ($e): string => $e->getId()->toRfc4122(),
                    $s->getAssignedEmployees()->toArray(),
                )),
            ], $shifts),
            'warnings' => $result['warnings'],
        ]);
    }
}