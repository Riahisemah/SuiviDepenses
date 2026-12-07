<?php

declare(strict_types=1);

namespace SuiviDepenses\Entity;

/**
 * FiltreDepenses — classe métier « FiltreDepenses » de la note de conception.
 *
 * Prépare les critères d'affichage de la liste des dépenses (CMP-02) : un mois
 * au format AAAA-MM et/ou une catégorie de la liste prédéfinie.
 */
final class FiltreDepenses
{
    /**
     * @param string|null $mois      Mois AAAA-MM, ou null pour toutes les périodes.
     * @param string|null $categorie Catégorie prédéfinie, ou null pour toutes les catégories.
     */
    public function __construct(
        public readonly ?string $mois = null,
        public readonly ?string $categorie = null
    ) {
    }

    /**
     * Indique si une dépense correspond aux critères du filtre.
     */
    public function correspond(Expense $depense): bool
    {
        if ($this->mois !== null && $this->mois !== '' && $depense->getDate()->format('Y-m') !== $this->mois) {
            return false;
        }

        if ($this->categorie !== null && $this->categorie !== '' && $depense->getCategory() !== $this->categorie) {
            return false;
        }

        return true;
    }
}
