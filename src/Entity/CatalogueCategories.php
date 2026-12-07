<?php

declare(strict_types=1);

namespace SuiviDepenses\Entity;

/**
 * CatalogueCategories — classe métier « CatalogueCategories » de la note de conception.
 *
 * Maintient la liste prédéfinie des catégories autorisées (RB-03). La note de
 * conception laisse la liste exacte « à confirmer » ; cette liste constitue donc
 * la valeur par défaut du profil local unique.
 */
final class CatalogueCategories
{
    /**
     * Liste prédéfinie des catégories autorisées.
     *
     * @var list<string>
     */
    public const CATEGORIES = [
        'Alimentation',
        'Transport',
        'Logement',
        'Loisirs',
        'Santé',
        'Éducation',
        'Vêtements',
        'Abonnements',
        'Autres',
    ];

    /**
     * @return list<string> Toutes les catégories autorisées.
     */
    public static function toutes(): array
    {
        return self::CATEGORIES;
    }

    /**
     * Indique si une catégorie appartient à la liste prédéfinie (RB-03).
     */
    public static function contient(string $categorie): bool
    {
        return in_array($categorie, self::CATEGORIES, true);
    }
}
