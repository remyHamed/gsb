<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Paramètres envoyés par le formulaire « Générer l'emploi du temps ».
 * Tout ce que l'algorithme ne peut pas deviner est ici ; le reste (compétences,
 * disponibilités, dates exclues, ancienneté, heures hebdo) vient des Employee.
 */
final class GenerateFullScheduleRequest
{
    /**
     * Jours d'ouverture, au format ISO : 1 = lundi ... 7 = dimanche.
     *
     * @var list<int>
     */
    #[Assert\NotBlank(message: "Choisis au moins un jour d'ouverture.")]
    #[Assert\All([new Assert\Type('int'), new Assert\Range(min: 1, max: 7)])]
    public array $openDays = [1, 2, 3, 4, 5, 6, 7];

    // Horaires : doivent rester dans les plages de Shift::resolveSlotNumber()
    // (midi : 10:30 -> 16:00, soir : 17:30 -> 00:00)
    #[Assert\Regex('/^([01]\d|2[0-3]):[0-5]\d$/')]
    public string $lunchStart = '11:30';

    #[Assert\Regex('/^([01]\d|2[0-3]):[0-5]\d$/')]
    public string $lunchEnd = '15:00';

    #[Assert\Regex('/^([01]\d|2[0-3]):[0-5]\d$/')]
    public string $dinnerStart = '18:00';

    #[Assert\Regex('/^([01]\d|2[0-3]):[0-5]\d$/')]
    public string $dinnerEnd = '22:30';

    /** Taille mini / maxi de l'équipe par shift (identique midi et soir). */
    #[Assert\Range(min: 1, max: 30)]
    public int $minStaff = 6;

    #[Assert\Range(min: 1, max: 30)]
    public int $maxStaff = 8;

    /**
     * Composition obligatoire de l'équipe : compétence => nombre de personnes.
     * Ex. ['caisse' => 1, 'service' => 2]. Le reste de l'équipe est complété
     * avec n'importe quel employé disponible.
     *
     * @var array<string, int>
     */
    #[Assert\All([new Assert\Type('int'), new Assert\Range(min: 1, max: 30)])]
    public array $roles = [];

    /** Ne pas dépasser weeklyHours de chaque employé. */
    public bool $respectWeeklyHours = true;

    /** Un employé peut-il faire le midi ET le soir le même jour ? */
    public bool $allowDoubleShift = false;
}