<?php

declare(strict_types=1);

namespace SuiviDepenses\Entity;

use DateTimeImmutable;
use SuiviDepenses\Exception\ValidationException;

/**
 * Dépense — classe métier « Depense » de la note de conception (REV-0009).
 *
 * Porte l'unité de suivi : identifiant, montant, date, catégorie et libellé.
 * Les invariants métier RB-01 (montant > 0), RB-02 (date non future) et
 * RB-03 (catégorie prédéfinie) sont contrôlés dès le constructeur et à chaque
 * modification via les setters.
 */
final class Expense
{
    /**
     * Liste prédéfinie des catégories autorisées (RB-03, CMP-02 / CMP-04).
     *
     * La note de conception laisse la liste exacte « à confirmer » ; cette liste
     * constitue donc la valeur par défaut du profil local unique.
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

    /** Longueur maximale autorisée pour le libellé. */
    private const LABEL_MAX_LENGTH = 120;

    private string $id;

    private float $amount;

    private DateTimeImmutable $date;

    private string $category;

    private string $label;

    /**
     * @param string            $id       Identifiant unique (UUID).
     * @param float             $amount   Montant strictement positif en euros.
     * @param DateTimeImmutable $date     Date de la dépense (aujourd'hui ou passée).
     * @param string            $category Catégorie appartenant à self::CATEGORIES.
     * @param string            $label    Libellé non vide (120 caractères maximum).
     *
     * @throws ValidationException Si l'une des règles RB-01 à RB-03 n'est pas respectée.
     */
    public function __construct(
        string $id,
        float $amount,
        DateTimeImmutable $date,
        string $category,
        string $label
    ) {
        $this->assertValidId($id);
        $this->assertValidAmount($amount);
        $this->assertValidDate($date);
        $this->assertValidCategory($category);
        $this->assertValidLabel($label);

        $this->id = $id;
        $this->amount = round($amount, 2);
        $this->date = $date->setTime(0, 0);
        $this->category = $category;
        $this->label = trim($label);
    }

    /**
     * Reconstruit une dépense depuis un tableau (lecture du stockage JSON).
     *
     * @param array<string, mixed> $data Tableau contenant id, amount, date, category, label.
     *
     * @throws ValidationException Si le tableau est incomplet ou invalide.
     */
    public static function fromArray(array $data): self
    {
        foreach (['id', 'amount', 'date', 'category', 'label'] as $requiredKey) {
            if (!array_key_exists($requiredKey, $data)) {
                throw new ValidationException(sprintf('Le champ « %s » est obligatoire.', $requiredKey));
            }
        }

        $dateValue = $data['date'];

        if ($dateValue instanceof DateTimeImmutable) {
            $date = $dateValue;
        } elseif (is_string($dateValue)) {
            try {
                $date = new DateTimeImmutable($dateValue);
            } catch (\Exception) {
                throw new ValidationException('La date enregistrée est invalide.');
            }
        } else {
            throw new ValidationException('La date enregistrée est invalide.');
        }

        return new self(
            (string) $data['id'],
            (float) $data['amount'],
            $date,
            (string) $data['category'],
            (string) $data['label']
        );
    }

    /**
     * Sérialise la dépense pour le stockage local.
     *
     * @return array{id: string, amount: float, date: string, category: string, label: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'date' => $this->date->format('Y-m-d'),
            'category' => $this->category,
            'label' => $this->label,
        ];
    }

    /**
     * @return string Identifiant unique de la dépense.
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @return float Montant de la dépense en euros.
     */
    public function getAmount(): float
    {
        return $this->amount;
    }

    /**
     * @return DateTimeImmutable Date normalisée à minuit.
     */
    public function getDate(): DateTimeImmutable
    {
        return $this->date;
    }

    /**
     * @return string Catégorie de la dépense.
     */
    public function getCategory(): string
    {
        return $this->category;
    }

    /**
     * @return string Libellé de la dépense.
     */
    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * Modifie le montant après contrôle de RB-01.
     *
     * @throws ValidationException Si le montant est nul, négatif ou non fini.
     */
    public function setAmount(float $amount): void
    {
        $this->assertValidAmount($amount);
        $this->amount = round($amount, 2);
    }

    /**
     * Modifie la date après contrôle de RB-02.
     *
     * @throws ValidationException Si la date est dans le futur.
     */
    public function setDate(DateTimeImmutable $date): void
    {
        $this->assertValidDate($date);
        $this->date = $date->setTime(0, 0);
    }

    /**
     * Modifie la catégorie après contrôle de RB-03.
     *
     * @throws ValidationException Si la catégorie n'est pas prédéfinie.
     */
    public function setCategory(string $category): void
    {
        $this->assertValidCategory($category);
        $this->category = $category;
    }

    /**
     * Modifie le libellé après contrôle de sa validité.
     *
     * @throws ValidationException Si le libellé est vide ou trop long.
     */
    public function setLabel(string $label): void
    {
        $this->assertValidLabel($label);
        $this->label = trim($label);
    }

    /**
     * @throws ValidationException Si l'identifiant est vide ou mal formé.
     */
    private function assertValidId(string $id): void
    {
        if (trim($id) === '' || preg_match('/^[A-Za-z0-9\-]{1,64}$/', $id) !== 1) {
            throw new ValidationException('L’identifiant de la dépense est invalide.');
        }
    }

    /**
     * @throws ValidationException Si le montant viole RB-01.
     */
    private function assertValidAmount(float $amount): void
    {
        if (!is_finite($amount) || $amount <= 0.0) {
            throw new ValidationException('Le montant doit être un nombre strictement positif (RB-01).');
        }
    }

    /**
     * @throws ValidationException Si la date viole RB-02.
     */
    private function assertValidDate(DateTimeImmutable $date): void
    {
        $normalized = $date->setTime(0, 0);
        $today = (new DateTimeImmutable('today'))->setTime(0, 0);

        if ($normalized > $today) {
            throw new ValidationException('La date de la dépense ne peut pas être dans le futur (RB-02).');
        }
    }

    /**
     * @throws ValidationException Si la catégorie viole RB-03.
     */
    private function assertValidCategory(string $category): void
    {
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new ValidationException('La catégorie doit appartenir à la liste prédéfinie (RB-03).');
        }
    }

    /**
     * @throws ValidationException Si le libellé est vide ou trop long.
     */
    private function assertValidLabel(string $label): void
    {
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
    }
}
