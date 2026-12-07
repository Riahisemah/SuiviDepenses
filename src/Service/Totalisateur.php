<?php

declare(strict_types=1);

namespace SuiviDepenses\Service;

use DateTimeImmutable;
use SuiviDepenses\Entity\CatalogueCategories;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Exception\ValidationException;
use SuiviDepenses\Repository\ExpenseRepository;

/**
 * Totalisateur — classe métier « Totalisateur » de la note de conception.
 *
 * Composant CMP-03 « Moteur de calcul » : recalcule les totaux mensuels et par
 * catégorie directement depuis le stockage local après chaque mutation (RB-04).
 * Aucun total n'est mis en cache : la source de vérité reste le référentiel.
 */
final class Totalisateur
{
    /**
     * @param ExpenseRepository $repository Référentiel local (CMP-05).
     */
    public function __construct(private readonly ExpenseRepository $repository)
    {
    }

    /**
     * Calcule le total des dépenses d'un mois donné.
     *
     * @param string $mois Mois au format AAAA-MM.
     *
     * @return float Total arrondi à deux décimales.
     *
     * @throws ValidationException Si le mois est mal formé.
     */
    public function calculerMensuel(string $mois): float
    {
        $this->assertMoisValide($mois);

        $total = 0.0;

        foreach ($this->repository->findAll() as $depense) {
            if ($depense->getDate()->format('Y-m') === $mois) {
                $total += $depense->getAmount();
            }
        }

        return round($total, 2);
    }

    /**
     * Calcule le total des dépenses par catégorie.
     *
     * @param string|null $mois Mois AAAA-MM à filtrer, ou null pour toutes les périodes.
     *
     * @return array<string, float> Total par catégorie (toutes les catégories
     *                              prédéfinies sont présentes, à 0.0 si non utilisées).
     *
     * @throws ValidationException Si le mois est mal formé.
     */
    public function calculerParCategorie(?string $mois = null): array
    {
        if ($mois !== null && $mois !== '') {
            $this->assertMoisValide($mois);
        }

        /** @var array<string, float> $totaux */
        $totaux = array_fill_keys(CatalogueCategories::CATEGORIES, 0.0);

        foreach ($this->repository->findAll() as $depense) {
            if ($mois !== null && $mois !== '' && $depense->getDate()->format('Y-m') !== $mois) {
                continue;
            }

            $totaux[$depense->getCategory()] += $depense->getAmount();
        }

        return array_map(
            static fn (float $total): float => round($total, 2),
            $totaux
        );
    }

    /**
     * Construit la série mensuelle du graphique (CMP-06).
     *
     * @param int $nombreMois Nombre de mois à retourner, mois courant inclus (1 à 36).
     *
     * @return array<string, float> Totaux indexés par mois AAAA-MM, ordre chronologique.
     *
     * @throws ValidationException Si le nombre de mois est hors bornes.
     */
    public function calculerSeriesMensuelles(int $nombreMois = 6): array
    {
        if ($nombreMois < 1 || $nombreMois > 36) {
            throw new ValidationException('Le nombre de mois doit être compris entre 1 et 36.');
        }

        $curseur = (new DateTimeImmutable('first day of this month'))
            ->modify(sprintf('-%d months', $nombreMois - 1));

        /** @var array<string, float> $totaux */
        $totaux = [];

        for ($index = 0; $index < $nombreMois; $index++) {
            $totaux[$curseur->format('Y-m')] = 0.0;
            $curseur = $curseur->modify('+1 month');
        }

        foreach ($this->repository->findAll() as $depense) {
            $cle = $depense->getDate()->format('Y-m');

            if (array_key_exists($cle, $totaux)) {
                $totaux[$cle] += $depense->getAmount();
            }
        }

        return array_map(
            static fn (float $total): float => round($total, 2),
            $totaux
        );
    }

    /**
     * Liste les mois disposant de dépenses, du plus récent au plus ancien.
     *
     * Le mois courant est toujours inclus pour permettre la saisie.
     *
     * @return list<string> Mois au format AAAA-MM.
     */
    public function listerMoisDisponibles(): array
    {
        /** @var array<string, true> $mois */
        $mois = [];

        foreach ($this->repository->findAll() as $depense) {
            $mois[$depense->getDate()->format('Y-m')] = true;
        }

        $mois[(new DateTimeImmutable('now'))->format('Y-m')] = true;

        $disponibles = array_keys($mois);
        rsort($disponibles);

        return array_values($disponibles);
    }

    /**
     * @throws ValidationException Si le mois n'est pas au format AAAA-MM.
     */
    private function assertMoisValide(string $mois): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois) !== 1) {
            throw new ValidationException('Le mois doit être au format AAAA-MM.');
        }
    }
}
