<?php

namespace App\Dto\Scheduling;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class GenerateStandardWeekInput
{
    /**
     * @param list<array{startTime: string, endTime: string, skillsRequired: list<string>}> $slots
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Count(min: 1)]
        #[Assert\All([
            new Assert\Collection(
                fields: [
                    'startTime' => [
                        new Assert\NotBlank(),
                        new Assert\Regex('/^\d{2}:\d{2}$/'),
                    ],
                    'endTime' => [
                        new Assert\NotBlank(),
                        new Assert\Regex('/^\d{2}:\d{2}$/'),
                    ],
                    'skillsRequired' => [
                        new Assert\Type('array'),
                        new Assert\All([new Assert\Type('string')]),
                    ],
                ],
                allowExtraFields: false,
            ),
        ])]
        public array $slots = [],
    ) {
    }
}