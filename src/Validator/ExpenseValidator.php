<?php

declare(strict_types=1);

namespace SuiviDepenses\Validator;

use DateTimeImmutable;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Exception\ValidationException;

/**
 * Service de validation — composant CMP-02 de la note de conception.
 *
 * Vérifie le montant (RB-01), la date (RB-02), la catégorie (RB-03) et le
 * libellé avant tout enregistrement. Toutes les méthodes de validation
 * renvoient la valeur normalisée afin que le service puisse construire une
 * entité sûre sans re-parser les données brutes.
 */
final class ExpenseValidator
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
    public function validate(array $data): void
    {
        $this->validateAmount($data['amount'] ?? null);
        $this->validateDate($data['date'] ?? null);
        $this->validateCategory($data['category'] ?? null);
        $this->validateLabel($data['label'] ?? null);
    }

    /**
     * Valide et normalise un montant (RB-01).
     *
     * Accepte les formats français courants : « 12,50 », « 1 234,56 ».
     *
     * @param mixed $amount Valeur brute issue du formulaire ou du stockage.
     *
     * @return float Montant arrondi à deux décimales.
     *
     * @throws ValidationException Si la valeur n'est pas un nombre strictement positif.
     */
    public function validateAmount(mixed $amount): float
    {
        if ($amount === null || $amount === '') {
            throw new ValidationException('Le montant est obligatoire (RB-01).');
        }

        if (is_string($amount)) {
            $amount = trim($amount);
            $amount = str_replace(["\u{00A0}", ' '], '', $amount);
            $amount = str_replace(',', '.', $amount);
        }

        if (!is_numeric($amount)) {
            throw new ValidationException('Le montant doit être un nombre (RB-01).');
        }

        $value = (float) $amount;

        if (!is_finite($value) || $value <= 0.0) {
            throw new ValidationException('Le montant doit être un nombre strictement positif (RB-01).');
        }

        return round($value, 2);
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
    public function validateDate(mixed $date): DateTimeImmutable
    {
        if ($date instanceof DateTimeImmutable) {
            $value = $date;
        } elseif ($date instanceof \DateTime) {
            $value = DateTimeImmutable::createFromMutable($date);
        } elseif (is_string($date)) {
            $raw = trim($date);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
            $errors = DateTimeImmutable::getLastErrors();

            $hasErrors = $errors !== false
                && ((int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0);

            if ($parsed === false || $hasErrors || $parsed->format('Y-m-d') !== $raw) {
                throw new ValidationException('La date doit être une date valide au format AAAA-MM-JJ (RB-02).');
            }

            $value = $parsed;
        } else {
            throw new ValidationException('La date est obligatoire au format AAAA-MM-JJ (RB-02).');
        }

        $normalized = $value->setTime(0, 0);
        $today = (new DateTimeImmutable('today'))->setTime(0, 0);

        if ($normalized > $today) {
            throw new ValidationException('La date de la dépense ne peut pas être dans le futur (RB-02).');
        }

        return $normalized;
    }

    /**
     * Valide une catégorie (RB-03).
     *
     * @param mixed $category Valeur brute issue du formulaire ou du stockage.
     *
     * @return string Catégorie normalisée (sans espaces superflus).
     *
     * @throws ValidationException Si la catégorie n'appartient pas à la liste prédéfinie.
     */
    public function validateCategory(mixed $category): string
    {
        if (!is_string($category)) {
            throw new ValidationException('La catégorie est obligatoire (RB-03).');
        }

        $normalized = trim($category);

        if ($normalized === '' || !in_array($normalized, Expense::CATEGORIES, true)) {
            throw new ValidationException('La catégorie doit appartenir à la liste prédéfinie (RB-03).');
        }

        return $normalized;
    }

    /**
     * Valide un libellé.
     *
     * @param mixed $label Valeur brute issue du formulaire ou du stockage.
     *
     * @return string Libellé normalisé (sans espaces superflus).
     *
     * @throws ValidationException Si le libellé est vide ou dépasse 120 caractères.
     */
    public function validateLabel(mixed $label): string
    {
        if (!is_string($label)) {
            throw new ValidationException('Le libellé de la dépense est obligatoire.');
        }

        $normalized = trim($label);
        $length = function_exists('mb_strlen') ? mb_strlen($normalized, 'UTF-8') : strlen($normalized);

        if ($length === 0) {
            throw new ValidationException('Le libellé de la dépense est obligatoire.');
        }

        if ($length > self::LABEL_MAX_LENGTH) {
            throw new ValidationException(sprintf(
                'Le libellé ne peut pas dépasser %d caractères.',
                self::LABEL_MAX_LENGTH
            ));
        }

        return $normalized;
    }
}
