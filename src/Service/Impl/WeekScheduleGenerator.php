<?php

declare(strict_types=1);

namespace App\Service\Impl;

use App\Dto\GenerateFullScheduleRequest;
use App\Entity\Employee;
use App\Entity\Shift;
use App\Entity\Week;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
/**
 * Génère une semaine complète : 2 shifts (midi / soir) par jour ouvert,
 * puis assigne à chacun une équipe de minStaff à maxStaff employés.
 */
final class WeekScheduleGenerator
{
    private const SKILLS = [
        'service', 'commande', 'bar', 'caisse', 'accueil',
        'open_etage', 'etage_master', 'dispatch', 'bbq_bulgogi', 'bbq_boeuf_mijote',
    ];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Remplace tous les shifts de la semaine par un planning généré.
     *
     * @return array{shifts: list<Shift>, warnings: list<array<string, mixed>>}
     */
    public function generate(Week $week, GenerateFullScheduleRequest $req): array
    {
        $this->assertValid($req);

        /** @var list<Employee> $employees */
        $employees = $this->em->getRepository(Employee::class)->findBy(['isActive' => true]);

        return $this->em->wrapInTransaction(function () use ($week, $req, $employees): array {
            foreach ($week->getShifts()->toArray() as $old) {
                $this->em->remove($old);
            }

            $shifts = $this->createShifts($week, $req);
            [$teams, $missing] = $this->assign($shifts, $employees, $req);

            $warnings = [];
            foreach ($shifts as $i => $shift) {
                foreach ($teams[$i] as $employee) {
                    $shift->addAssignedEmployee($employee);
                }

                if (count($teams[$i]) < $req->minStaff || $missing[$i] !== []) {
                    $warnings[] = [
                        'shiftId' => $shift->getId()->toRfc4122(),
                        'date' => $shift->getDate()->format('Y-m-d'),
                        'startTime' => $shift->getStartTime(),
                        'staffCount' => count($teams[$i]),
                        'minStaff' => $req->minStaff,
                        'missingSkills' => (object) $missing[$i],
                    ];
                }
            }

            return ['shifts' => $shifts, 'warnings' => $warnings];
        });
    }

    private function assertValid(GenerateFullScheduleRequest $req): void
    {
        if ($req->minStaff > $req->maxStaff) {
            throw new UnprocessableEntityHttpException("L'effectif minimum ne peut pas dépasser l'effectif maximum.");
        }

        foreach (array_keys($req->roles) as $skill) {
            if (!in_array($skill, self::SKILLS, true)) {
                throw new UnprocessableEntityHttpException(sprintf('Compétence inconnue : %s.', $skill));
            }
        }

        if (array_sum($req->roles) > $req->maxStaff) {
            throw new UnprocessableEntityHttpException(
                "La composition demandée dépasse l'effectif maximum par shift."
            );
        }
    }

    /** @return list<Shift> */
    private function createShifts(Week $week, GenerateFullScheduleRequest $req): array
    {
        $monday = $week->getStartDate()->setTime(0, 0);
        $days = array_values(array_unique($req->openDays));
        sort($days);

        $services = [
            'midi' => [$req->lunchStart, $req->lunchEnd, 1],
            'soir' => [$req->dinnerStart, $req->dinnerEnd, 0],
        ];

        $shifts = [];
        foreach ($days as $isoDay) {
            $date = $monday->modify(sprintf('+%d days', $isoDay - 1));

            foreach ($services as $name => [$from, $to, $slotParity]) {
                $shift = (new Shift())
                    ->setDate($date)
                    ->setStartTime($from)
                    ->setEndTime($to)
                    ->setSkillsRequired([])
                    ->setWeek($week);

                $slot = $shift->resolveSlotNumber();
                if ($slot === null || $slot % 2 !== $slotParity) {
                    throw new UnprocessableEntityHttpException(sprintf(
                        'Horaires du %s invalides (%s-%s) : le midi doit être entre 10:30 et 16:00, le soir entre 17:30 et 00:00.',
                        $name,
                        $from,
                        $to,
                    ));
                }

                $this->em->persist($shift);
                $shifts[] = $shift;
            }
        }

        return $shifts;
    }

    /**
     * @param list<Shift>    $shifts
     * @param list<Employee> $employees
     *
     * @return array{0: array<int, array<string, Employee>>, 1: array<int, array<string, int>>}
     */
    private function assign(array $shifts, array $employees, GenerateFullScheduleRequest $req): array
    {
        /** @var array<int, array<string, Employee>> $teams */
        $teams = [];
        /** @var array<int, array<string, int>> $missing */
        $missing = [];
        /** @var array<string, int> $load */
        $load = [];
        /** @var array<string, array<string, bool>> $busy */
        $busy = [];

        foreach ($shifts as $i => $_) {
            $teams[$i] = [];
            $missing[$i] = [];
        }

        $key = static fn (Employee $e): string => $e->getId()->toRfc4122();

        $pick = function (int $i, ?string $skill) use ($shifts, $employees, $req, $key, &$teams, &$load, &$busy): ?Employee {
            $shift = $shifts[$i];
            $date = $shift->getDate();
            $day = $date->format('Y-m-d');
            $slot = $shift->resolveSlotNumber();
            $duration = $shift->durationInMinutes();

            $best = null;
            $bestScore = null;

            foreach ($employees as $employee) {
                $id = $key($employee);

                if (isset($teams[$i][$id])) {
                    continue;
                }
                if ($skill !== null && !$employee->hasAllSkills([$skill])) {
                    continue;
                }
                if (!$employee->isAvailableFor($date, $slot)) {
                    continue;
                }
                if (!$req->allowDoubleShift && isset($busy[$id][$day])) {
                    continue;
                }

                $used = $load[$id] ?? 0;
                $capacity = $employee->weeklyCapacityInMinutes();
                if ($req->respectWeeklyHours && $used + $duration > $capacity) {
                    continue;
                }

                $score = [$used / max(1, $capacity), $employee->getDateAnciennete()->getTimestamp()];
                if ($best === null || $score < $bestScore) {
                    $best = $employee;
                    $bestScore = $score;
                }
            }

            return $best;
        };

        $place = function (int $i, Employee $employee) use ($shifts, $key, &$teams, &$load, &$busy): void {
            $id = $key($employee);
            $teams[$i][$id] = $employee;
            $load[$id] = ($load[$id] ?? 0) + $shifts[$i]->durationInMinutes();
            $busy[$id][$shifts[$i]->getDate()->format('Y-m-d')] = true;
        };

        $scarcity = [];
        foreach (array_keys($req->roles) as $skill) {
            $scarcity[$skill] = count(array_filter(
                $employees,
                static fn (Employee $e): bool => $e->hasAllSkills([$skill]),
            ));
        }
        asort($scarcity);
        $roleOrder = array_keys($scarcity);

        // Passe 1 : postes obligatoires, puis effectif minimum
        foreach ($shifts as $i => $_) {
            foreach ($roleOrder as $skill) {
                for ($n = 0; $n < $req->roles[$skill]; ++$n) {
                    $employee = $pick($i, $skill);
                    if ($employee === null) {
                        $missing[$i][$skill] = ($missing[$i][$skill] ?? 0) + 1;
                        continue;
                    }
                    $place($i, $employee);
                }
            }

            while (count($teams[$i]) < $req->minStaff && ($employee = $pick($i, null)) !== null) {
                $place($i, $employee);
            }
        }

        // Passe 2 : on monte jusqu'à l'effectif maximum
        foreach ($shifts as $i => $_) {
            while (count($teams[$i]) < $req->maxStaff && ($employee = $pick($i, null)) !== null) {
                $place($i, $employee);
            }
        }

        return [$teams, $missing];
    }
}