# SuiviDépenses

Application locale de suivi des dépenses, en **PHP 8.2 natif** (sans framework),
avec **stockage JSON local**, interface web simple et **tests PHPUnit**.

Le projet implémente la spécification fonctionnelle A1 et la note de conception
A2 (REV-0009) fournies avec le projet :

- saisie rapide d'une dépense (US-01) ;
- consultation des totaux mensuels et par catégorie, avec graphiques (US-02) ;
- filtrage, modification et suppression avec recalcul des totaux (US-03).

## Sommaire

1. [Prérequis](#prérequis)
2. [Installation](#installation)
3. [Lancement](#lancement)
4. [Tests](#tests)
5. [Structure du projet](#structure-du-projet)
6. [Architecture et traçabilité A2](#architecture-et-traçabilité-a2)
7. [Règles métier](#règles-métier)
8. [Stockage des données](#stockage-des-données)
9. [Sécurité](#sécurité)
10. [Points à confirmer](#points-à-confirmer)

## Prérequis

- PHP **8.2 ou supérieur** avec les extensions `json`, `mbstring`, `dom`, `xml`
  et `xmlwriter` (requises par PHPUnit).
- **Composer 2**.

Vérification rapide :

```bash
php --version
composer --version
```

## Installation

Depuis le dossier `SuiviDépenses/` :

```bash
composer install
```

Cette commande installe PHPUnit (dépendance de développement) et génère
l'autoloader PSR-4 `SuiviDepenses\` vers `src/`.

## Lancement

Le point d'entrée web est `public/index.php`. Le serveur intégré de PHP ne doit
exposer que le dossier `public/` (le stockage reste hors du dossier public) :

```bash
php -S localhost:8000 -t public
```

Puis ouvrir <http://localhost:8000>.

Raccourci Composer équivalent :

```bash
composer serve
```

### Avec Apache / Nginx

Configurer la racine du site (DocumentRoot) sur le dossier `public/`. Le dossier
`data/` ne doit jamais être exposé directement par le serveur web.

## Tests

```bash
composer test
```

ou directement :

```bash
vendor/bin/phpunit
```

La suite couvre les règles métier RB-01 à RB-04, les cas d'erreur (montant
invalide, date future, catégorie inconnue, dépense introuvable, stockage
corrompu), les totaux par mois et par catégorie, le filtrage et la persistance.
Les tests utilisent un fichier JSON temporaire isolé : ils ne touchent pas aux
données réelles.

## Structure du projet

```text
SuiviDépenses/
├── src/
│   ├── Entity/
│   │   ├── Expense.php                 # Entité métier « Depense »
│   │   ├── CatalogueCategories.php     # Catégories prédéfinies (RB-03)
│   │   └── FiltreDepenses.php          # Critères de filtrage (CMP-02)
│   ├── Exception/
│   │   ├── SuiviDepensesException.php  # Exception racine
│   │   ├── ValidationException.php     # Violation de RB-01 à RB-03
│   │   ├── ExpenseNotFoundException.php# Dépense introuvable
│   │   └── StorageException.php        # Erreur de stockage local
│   ├── Repository/ExpenseRepository.php# Stockage local JSON (CMP-05)
│   ├── Service/
│   │   ├── ExpenseService.php          # Orchestration (CMP-02)
│   │   └── Totalisateur.php            # Moteur de calcul (CMP-03)
│   └── Validator/RegleDepense.php      # Validation métier (CMP-04)
├── public/
│   └── index.php                       # Interface de saisie (CMP-01) + tableau de bord (CMP-06)
├── data/
│   └── .gitkeep                        # expenses.json créé à l'exécution
├── tests/
│   ├── RegleDepenseTest.php
│   └── ExpenseServiceTest.php
├── composer.json
├── phpunit.xml.dist
├── README.md
└── .gitignore
```

## Architecture et traçabilité A2

| Composant A2 | Implémentation |
|---|---|
| **CMP-01** Interface de saisie | `public/index.php` : formulaire d'ajout, d'édition et de suppression. |
| **CMP-02** Liste des dépenses | `ExpenseService::getExpenses()` + `src/Entity/FiltreDepenses.php` + affichage/filtres dans `public/index.php`. |
| **CMP-03** Moteur de calcul | `src/Service/Totalisateur.php` : `calculerMensuel`, `calculerParCategorie`, `calculerSeriesMensuelles`. |
| **CMP-04** Validation métier | `src/Validator/RegleDepense.php`, complété par les invariants du constructeur de `src/Entity/Expense.php`. |
| **CMP-05** Stockage local | `src/Repository/ExpenseRepository.php` : fichier `data/expenses.json`. |
| **CMP-06** Tableau de bord | `public/index.php` : totaux et graphiques Chart.js alimentés par les séries du `Totalisateur`. |

Correspondance avec les classes de la note de conception :

- `Depense` → `SuiviDepenses\Entity\Expense` ;
- `CatalogueCategories` → `SuiviDepenses\Entity\CatalogueCategories` (liste prédéfinie) ;
- `RegleDepense` → `SuiviDepenses\Validator\RegleDepense` (contrôles RB-01 à RB-03) ;
- `Totalisateur` → `SuiviDepenses\Service\Totalisateur` (agrégats mensuels et par catégorie) ;
- `FiltreDepenses` → `SuiviDepenses\Entity\FiltreDepenses` (critères d'affichage).

Flux implémenté : saisie (`CMP-01`) → validation (`CMP-04`) → écriture locale
(`CMP-05`) → consultation/filtrage (`CMP-02`) → calcul des synthèses (`CMP-03`)
→ restitution dans le tableau de bord (`CMP-06`).

## Règles métier

| Règle | Mise en œuvre |
|---|---|
| **RB-01** Montant strictement positif | `RegleDepense::validerMontant()` + constructeur/setter de `Expense`. |
| **RB-02** Date non future | `RegleDepense::validerDate()` + constructeur/setter de `Expense`. |
| **RB-03** Catégorie prédéfinie | `CatalogueCategories` + `RegleDepense::validerCategorie()`. |
| **RB-04** Recalcul après modification | `Totalisateur` recalcule les totaux à la volée depuis le référentiel à chaque consultation ; aucun cache à invalider. |
| **RB-05** Accès aux données propres | Profil local unique : aucune authentification multi-comptes, conformément à la décision d'architecture A2. |

Catégories par défaut (liste à confirmer côté métier, cf. section 8 de la note
de conception) : Alimentation, Transport, Logement, Loisirs, Santé, Éducation,
Vêtements, Abonnements, Autres.

## Stockage des données

- Format : **JSON local** dans `data/expenses.json`.
- Le fichier et le dossier sont créés automatiquement au premier enregistrement.
- Écriture avec verrou `LOCK_EX` ; lecture avec gestion explicite des erreurs
  (`StorageException` si le JSON est corrompu).
- Aucune base de données, aucune dépendance réseau pour les données.
- Les montants sont arrondis à deux décimales ; les dates sont normalisées à
  minuit et sérialisées au format `AAAA-MM-JJ`.

Exemple d'entrée :

```json
[
    {
        "id": "5f0c2b9e-7d1a-4f8b-9c3e-2a6d4e8f1b70",
        "amount": 42.5,
        "date": "2026-12-05",
        "category": "Alimentation",
        "label": "Courses de la semaine"
    }
]
```

## Sécurité

- `declare(strict_types=1);` dans chaque fichier PHP.
- Validation stricte et typée de toutes les entrées (montant, date, catégorie,
  libellé, filtres).
- Échappement systématique des sorties HTML via `htmlspecialchars()`.
- Jeton **CSRF** pour tous les formulaires POST (ajout, modification, suppression).
- Aucune requête SQL : stockage JSON, donc pas de risque d'injection SQL.
- Données stockées hors de `public/`.
- Les erreurs techniques sont journalisées (`error_log`) et un message générique
  est affiché à l'utilisateur.

## Points à confirmer

La note de conception A2 liste plusieurs points ouverts, repris ici tels quels :

- format exact de stockage local — retenu : JSON, `data/expenses.json` ;
- liste prédéfinie des catégories — valeur par défaut fournie ;
- définition fine du filtrage — implémenté par mois et catégorie ;
- périmètre du partage familial — hors périmètre de cette version (profil local unique) ;
- méthode de validation humaine du responsable — hors code applicatif.

## Licence

MIT.
"# projet-test" 
## ✅ US-01 — Saisir une dépense

Cette branche implémente la user story US-01 (saisie d'une dépense).
