<?php

namespace App\Service\Impl\Scheduling;

use App\Dto\Scheduling\GenerateStandardWeekInput;
use App\Entity\Employee;
use App\Entity\Shift;
use App\Entity\Week;
use App\Exception\EmployeeNotFoundException;
use App\Exception\ShiftNotFoundException;
use App\Exception\WeekNotFoundException;
use App\Repository\Contract\EmployeeRepositoryInterface;
use App\Repository\Contract\ShiftRepositoryInterface;
use App\Repository\Contract\WeekRepositoryInterface;
use App\Service\Contract\Scheduling\EligibilityEvaluatorInterface;
use App\Service\Contract\Scheduling\ScheduleGeneratorInterface;
use App\Service\Contract\Scheduling\SchedulingServiceInterface;
use Symfony\Component\Uid\Uuid;

final class SchedulingService implements SchedulingServiceInterface
{
    public function __construct(
        private readonly WeekRepositoryInterface $weeks,
        private readonly ShiftRepositoryInterface $shifts,
        private readonly EmployeeRepositoryInterface $employees,
        private readonly EligibilityEvaluatorInterface $evaluator,
        private readonly ScheduleGeneratorInterface $generator,
    ) {
    }

    public function getEligibleEmployeesForShift(string $shiftId): array
    {
        $shift = $this->findShiftOrFail($shiftId);
        $tracker = AssignedHoursTracker::fromWeekShifts($shift->getWeek()?->getShifts() ?? [$shift]);
        $eligible = $this->evaluator->filterEligible($this->employees->findAll(), $shift, $tracker);

        usort(
            $eligible,
            static fn (Employee $a, Employee $b): int =>
                [$a->getDateAnciennete(), $tracker->minutesFor($a)]
                <=>
                [$b->getDateAnciennete(), $tracker->minutesFor($b)]
        );

        return $eligible;
    }

    public function assignEmployee(string $shiftId, string $employeeId): Shift
    {
        $shift = $this->findShiftOrFail($shiftId);
        $employee = $this->findEmployeeOrFail($employeeId);
        $tracker = AssignedHoursTracker::fromWeekShifts($shift->getWeek()?->getShifts() ?? [$shift]);

        if ($this->evaluator->filterEligible([$employee], $shift, $tracker) === []) {
            throw new \DomainException('Employee is not eligible for this shift.');
        }

        $shift->addAssignedEmployee($employee);
        $this->shifts->save($shift);

        return $shift;
    }

    public function unassignEmployee(string $shiftId, string $employeeId): Shift
    {
        $shift = $this->findShiftOrFail($shiftId);
        $employee = $this->findEmployeeOrFail($employeeId);

        $shift->removeAssignedEmployee($employee);
        $this->shifts->save($shift);

        return $shift;
    }

    public function generateWeekSchedule(string $weekId, ?int $maxPerShift = null): Week
    {
        $week = $this->findWeekOrFail($weekId);

        $this->generator->generate($week, $this->employees->findAll(), $maxPerShift);

        foreach ($week->getShifts() as $shift) {
            $this->shifts->save($shift);
        }

        return $week;
    }

    public function generateStandardWeek(string $weekId, GenerateStandardWeekInput $input): Week
    {
        $week = $this->findWeekOrFail($weekId);

        if (!$week->getShifts()->isEmpty()) {
            throw new \DomainException('Cette semaine contient déjà des créneaux.');
        }

        $startDate = $week->getStartDate();
        if ($startDate === null) {
            throw new \DomainException('La semaine n’a pas de date de début définie.');
        }

        for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
            $date = $startDate->modify(sprintf('+%d days', $dayOffset));

            foreach ($input->slots as $slot) {
                $shift = new Shift();
                $shift->setDate($date);
                $shift->setStartTime($slot['startTime']);
                $shift->setEndTime($slot['endTime']);
                $shift->setSkillsRequired($slot['skillsRequired']);
                $week->addShift($shift);
            }
        }

        $this->generator->generate($week, $this->employees->findAll(), 1);

        foreach ($week->getShifts() as $shift) {
            $this->shifts->save($shift);
        }

        return $week;
    }

    private function findShiftOrFail(string $id): Shift
    {
        $shift = Uuid::isValid($id) ? $this->shifts->findById(Uuid::fromString($id)) : null;

        return $shift ?? throw new ShiftNotFoundException($id);
    }

    private function findEmployeeOrFail(string $id): Employee
    {
        $employee = Uuid::isValid($id) ? $this->employees->findById(Uuid::fromString($id)) : null;

        return $employee ?? throw new EmployeeNotFoundException($id);
    }

    private function findWeekOrFail(string $id): Week
    {
        $week = Uuid::isValid($id) ? $this->weeks->findById(Uuid::fromString($id)) : null;

        return $week ?? throw new WeekNotFoundException($id);
    }

    public function resetWeekSchedule(string $weekId): Week
    {
        $week = $this->findWeekOrFail($weekId);

        foreach ($week->getShifts() as $shift) {
            foreach ($shift->getAssignedEmployees()->toArray() as $employee) {
                $shift->removeAssignedEmployee($employee);
            }
            $this->shifts->save($shift);
        }

        return $week;
    }
}   