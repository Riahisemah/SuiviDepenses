<?php

declare(strict_types=1);

namespace SuiviDepenses\Validator;

use DateTimeImmutable;
use SuiviDepenses\Entity\CatalogueCategories;
use SuiviDepenses\Exception\ValidationException;

/**
 * RegleDepense — classe métier « RegleDepense » de la note de conception.
 *
 * Composant CMP-04 « Validation métier » : vérifie le montant (RB-01), la date
 * (RB-02), la catégorie (RB-03) et le libellé avant tout enregistrement. Toutes
 * les méthodes renvoient la valeur normalisée afin que le service puisse
 * construire une entité sûre sans re-parser les données brutes.
 */
final class RegleDepense
{
    /** Longueur maximale autorisée pour le libellé. */
    private const LABEL_MAX_LENGTH = 120;

    /**
     * Valide un jeu de données complet issu du formulaire.
     *
     * @param array<string, mixed> $data Données contenant amount, date, category et label.
     *
     * @throws ValidationException Si au moins une règle métier n'est pas respectée.
     */
    public function valider(array $data): void
    {
        $this->validerMontant($data['amount'] ?? null);
        $this->validerDate($data['date'] ?? null);
        $this->validerCategorie($data['category'] ?? null);
        $this->validerLibelle($data['label'] ?? null);
    }

    /**
     * Valide et normalise un montant (RB-01).
     *
     * Accepte les formats français courants : « 12,50 », « 1 234,56 ».
     *
     * @param mixed $montant Valeur brute issue du formulaire ou du stockage.
     *
     * @return float Montant arrondi à deux décimales.
     *
     * @throws ValidationException Si la valeur n'est pas un nombre strictement positif.
     */
    public function validerMontant(mixed $montant): float
    {
        if ($montant === null || $montant === '') {
            throw new ValidationException('Le montant est obligatoire (RB-01).');
        }

        if (is_string($montant)) {
            $montant = trim($montant);
            $montant = str_replace(["\u{00A0}", ' '], '', $montant);
            $montant = str_replace(',', '.', $montant);
        }

        if (!is_numeric($montant)) {
            throw new ValidationException('Le montant doit être un nombre (RB-01).');
        }

        $valeur = (float) $montant;

        if (!is_finite($valeur) || $valeur <= 0.0) {
            throw new ValidationException('Le montant doit être un nombre strictement positif (RB-01).');
        }

        return round($valeur, 2);
    }

    /**
     * Valide et normalise une date (RB-02).
     *
     * Accepte un objet DateTimeImmutable ou une chaîne au format AAAA-MM-JJ.
     * La date est ramenée à minuit et ne peut pas être postérieure à aujourd'hui.
     *
     * @param mixed $date Valeur brute issue du formulaire ou du stockage.
     *
     * @return DateTimeImmutable Date normalisée à minuit.
     *
     * @throws ValidationException Si le format est invalide ou si la date est future.
     */
    public function validerDate(mixed $date): DateTimeImmutable
    {
        if ($date instanceof DateTimeImmutable) {
            $valeur = $date;
        } elseif ($date instanceof \DateTime) {
            $valeur = DateTimeImmutable::createFromMutable($date);
        } elseif (is_string($date)) {
            $brut = trim($date);
            $analyse = DateTimeImmutable::createFromFormat('!Y-m-d', $brut);
            $erreurs = DateTimeImmutable::getLastErrors();

            $aDesErreurs = $erreurs !== false
                && ((int) $erreurs['warning_count'] > 0 || (int) $erreurs['error_count'] > 0);

            if ($analyse === false || $aDesErreurs || $analyse->format('Y-m-d') !== $brut) {
                throw new ValidationException('La date doit être une date valide au format AAAA-MM-JJ (RB-02).');
            }

            $valeur = $analyse;
        } else {
            throw new ValidationException('La date est obligatoire au format AAAA-MM-JJ (RB-02).');
        }

        $normalisee = $valeur->setTime(0, 0);
        $aujourdhui = (new DateTimeImmutable('today'))->setTime(0, 0);

        if ($normalisee > $aujourdhui) {
            throw new ValidationException('La date de la dépense ne peut pas être dans le futur (RB-02).');
        }

        return $normalisee;
    }

    /**
     * Valide une catégorie (RB-03).
     *
     * @param mixed $categorie Valeur brute issue du formulaire ou du stockage.
     *
     * @return string Catégorie normalisée (sans espaces superflus).
     *
     * @throws ValidationException Si la catégorie n'appartient pas à la liste prédéfinie.
     */
    public function validerCategorie(mixed $categorie): string
    {
        if (!is_string($categorie)) {
            throw new ValidationException('La catégorie est obligatoire (RB-03).');
        }

        $normalisee = trim($categorie);

        if ($normalisee === '' || !CatalogueCategories::contient($normalisee)) {
            throw new ValidationException('La catégorie doit appartenir à la liste prédéfinie (RB-03).');
        }

        return $normalisee;
    }

    /**
     * Valide un libellé.
     *
     * @param mixed $libelle Valeur brute issue du formulaire ou du stockage.
     *
     * @return string Libellé normalisé (sans espaces superflus).
     *
     * @throws ValidationException Si le libellé est vide ou dépasse 120 caractères.
     */
    public function validerLibelle(mixed $libelle): string
    {
        if (!is_string($libelle)) {
            throw new ValidationException('Le libellé de la dépense est obligatoire.');
        }

        $normalise = trim($libelle);
        $longueur = function_exists('mb_strlen') ? mb_strlen($normalise, 'UTF-8') : strlen($normalise);

        if ($longueur === 0) {
            throw new ValidationException('Le libellé de la dépense est obligatoire.');
        }

        if ($longueur > self::LABEL_MAX_LENGTH) {
            throw new ValidationException(sprintf(
                'Le libellé ne peut pas dépasser %d caractères.',
                self::LABEL_MAX_LENGTH
            ));
        }

        return $normalise;
    }
}
