<?php

declare(strict_types=1);

use SuiviDepenses\Entity\CatalogueCategories;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Exception\ExpenseNotFoundException;
use SuiviDepenses\Exception\StorageException;
use SuiviDepenses\Exception\ValidationException;
use SuiviDepenses\Repository\ExpenseRepository;
use SuiviDepenses\Service\ExpenseService;
use SuiviDepenses\Validator\RegleDepense;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

/**
 * Échappe une valeur pour un affichage HTML sûr.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Formate un montant en euros à la française.
 */
function formatMoney(float $amount): string
{
    return number_format($amount, 2, ',', ' ') . ' €';
}

/**
 * Redirige puis interrompt le script (Post/Redirect/Get).
 */
function redirect(string $location): never
{
    header('Location: ' . $location);
    exit;
}

/**
 * Encode une valeur pour une inclusion sûre dans une balise script.
 */
function jsonForScript(mixed $value): string
{
    try {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    } catch (\Throwable) {
        return '[]';
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = (string) $_SESSION['csrf_token'];

$repository = new ExpenseRepository();
$regle = new RegleDepense();
$service = new ExpenseService($repository, $regle);

$errors = [];
$editingId = null;
$month = '';
$categoryFilter = '';

$formData = [
    'id' => '',
    'amount' => '',
    'date' => (new DateTimeImmutable('today'))->format('Y-m-d'),
    'category' => '',
    'label' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $month = trim((string) ($_POST['month'] ?? ''));
    $categoryFilter = trim((string) ($_POST['category_filter'] ?? ''));
    $postedToken = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrfToken, $postedToken)) {
        $errors[] = 'Jeton de sécurité invalide. Merci de recharger la page.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        $formData = [
            'id' => trim((string) ($_POST['id'] ?? '')),
            'amount' => trim((string) ($_POST['amount'] ?? '')),
            'date' => trim((string) ($_POST['date'] ?? '')),
            'category' => trim((string) ($_POST['category'] ?? '')),
            'label' => trim((string) ($_POST['label'] ?? '')),
        ];

        try {
            if ($action === 'create') {
                $service->addExpense($formData);
                $_SESSION['flash'] = 'Dépense ajoutée avec succès.';
            } elseif ($action === 'update') {
                $service->updateExpense($formData['id'], $formData);
                $_SESSION['flash'] = 'Dépense modifiée avec succès.';
            } elseif ($action === 'delete') {
                $service->deleteExpense($formData['id']);
                $_SESSION['flash'] = 'Dépense supprimée avec succès.';
            } else {
                throw new ValidationException('Action inconnue.');
            }

            $params = [];

            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
                $params['month'] = $month;
            }

            if (CatalogueCategories::contient($categoryFilter)) {
                $params['category'] = $categoryFilter;
            }

            redirect('index.php' . ($params === [] ? '' : '?' . http_build_query($params)));
        } catch (ValidationException | ExpenseNotFoundException | StorageException $exception) {
            $errors[] = $exception->getMessage();

            if ($action === 'update' && $formData['id'] !== '') {
                $editingId = $formData['id'];
            }
        } catch (\Throwable $exception) {
            error_log('[SuiviDépenses] ' . $exception->getMessage());
            $errors[] = 'Une erreur inattendue est survenue. Merci de réessayer.';
        }
    }
} else {
    $month = trim((string) ($_GET['month'] ?? ''));
    $categoryFilter = trim((string) ($_GET['category'] ?? ''));

    if (isset($_GET['edit'])) {
        $editingId = trim((string) $_GET['edit']);
    }
}

if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
    $month = (new DateTimeImmutable('now'))->format('Y-m');
}

if ($categoryFilter !== '' && !CatalogueCategories::contient($categoryFilter)) {
    $categoryFilter = '';
}

if ($editingId !== null && $editingId !== '' && $formData['id'] === '') {
    try {
        $expenseToEdit = $repository->findById($editingId);

        if ($expenseToEdit === null) {
            $errors[] = 'La dépense à modifier est introuvable.';
            $editingId = null;
        } else {
            $formData = [
                'id' => $expenseToEdit->getId(),
                'amount' => number_format($expenseToEdit->getAmount(), 2, '.', ''),
                'date' => $expenseToEdit->getDate()->format('Y-m-d'),
                'category' => $expenseToEdit->getCategory(),
                'label' => $expenseToEdit->getLabel(),
            ];
        }
    } catch (StorageException $exception) {
        $errors[] = $exception->getMessage();
        $editingId = null;
    }
}

$expenses = [];
$monthTotal = 0.0;
$categoryTotals = [];
$monthlyTotals = [];
$availableMonths = [$month];
$expenseCount = 0;
$topCategory = null;
$topCategoryAmount = 0.0;

try {
    $filters = ['month' => $month];

    if ($categoryFilter !== '') {
        $filters['category'] = $categoryFilter;
    }

    $expenses = $service->getExpenses($filters);
    $monthTotal = $service->getTotalByMonth($month);
    $categoryTotals = $service->getTotalByCategory($month);
    $monthlyTotals = $service->getMonthlyTotals(6);
    $availableMonths = $service->getAvailableMonths();
    $expenseCount = count($expenses);

    foreach ($categoryTotals as $categoryName => $categoryTotal) {
        if ($categoryTotal > $topCategoryAmount) {
            $topCategory = $categoryName;
            $topCategoryAmount = $categoryTotal;
        }
    }
} catch (StorageException $exception) {
    $errors[] = $exception->getMessage();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$chartCategories = [];
$chartCategoryValues = [];

foreach ($categoryTotals as $categoryName => $categoryTotal) {
    if ($categoryTotal > 0.0) {
        $chartCategories[] = $categoryName;
        $chartCategoryValues[] = $categoryTotal;
    }
}

$monthlyLabels = [];

foreach (array_keys($monthlyTotals) as $monthKey) {
    $parsedMonth = DateTimeImmutable::createFromFormat('!Y-m', (string) $monthKey);
    $monthlyLabels[] = $parsedMonth instanceof DateTimeImmutable ? $parsedMonth->format('m/Y') : (string) $monthKey;
}

$categoryChartJson = jsonForScript([
    'labels' => $chartCategories,
    'values' => $chartCategoryValues,
]);
$monthlyChartJson = jsonForScript([
    'labels' => $monthlyLabels,
    'values' => array_values($monthlyTotals),
]);

$filterQuery = ['month' => $month];

if ($categoryFilter !== '') {
    $filterQuery['category'] = $categoryFilter;
}

$selectedMonthLabel = DateTimeImmutable::createFromFormat('!Y-m', $month);
$selectedMonthLabel = $selectedMonthLabel instanceof DateTimeImmutable
    ? $selectedMonthLabel->format('m/Y')
    : $month;

$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$formAction = $editingId !== null && $editingId !== '' ? 'update' : 'create';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SuiviDépenses — Suivi local de vos dépenses</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f4f6fb;
            --card: #ffffff;
            --ink: #1f2937;
            --muted: #6b7280;
            --line: #e5e7eb;
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --danger: #dc2626;
            --success-bg: #ecfdf5;
            --success-ink: #047857;
            --error-bg: #fef2f2;
            --error-ink: #b91c1c;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
            background: var(--bg);
            color: var(--ink);
            line-height: 1.5;
        }

        .page {
            max-width: 1180px;
            margin: 0 auto;
            padding: 28px 20px 60px;
        }

        header.hero {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 24px;
        }

        header.hero h1 {
            font-size: 1.7rem;
            margin: 0;
        }

        header.hero p {
            margin: 4px 0 0;
            color: var(--muted);
        }

        .badge {
            background: #e0e7ff;
            color: #3730a3;
            font-size: 0.78rem;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 999px;
        }

        .alert {
            border-radius: 10px;
            padding: 12px 16px;
            margin-bottom: 16px;
            font-size: 0.95rem;
        }

        .alert-error {
            background: var(--error-bg);
            color: var(--error-ink);
            border: 1px solid #fecaca;
        }

        .alert-success {
            background: var(--success-bg);
            color: var(--success-ink);
            border: 1px solid #a7f3d0;
        }

        .alert ul { margin: 0; padding-left: 18px; }

        .grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1.35fr);
            gap: 20px;
            align-items: start;
        }

        .card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 20px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        }

        .card h2 {
            font-size: 1.08rem;
            margin: 0 0 16px;
        }

        .field { margin-bottom: 14px; }

        .field label {
            display: block;
            font-size: 0.86rem;
            font-weight: 600;
            margin-bottom: 6px;
            color: #374151;
        }

        .field input,
        .field select,
        .filters input,
        .filters select {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #d1d5db;
            border-radius: 9px;
            font-size: 0.95rem;
            background: #fff;
            color: var(--ink);
        }

        .field input:focus,
        .field select:focus,
        .filters input:focus,
        .filters select:focus {
            outline: 2px solid #bfdbfe;
            border-color: var(--primary);
        }

        .form-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 18px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            border: 1px solid transparent;
            border-radius: 9px;
            padding: 10px 16px;
            font-size: 0.92rem;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }

        .btn-primary { background: var(--primary); color: #fff; }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-light { background: #fff; border-color: #d1d5db; color: #374151; }
        .btn-light:hover { background: #f9fafb; }
        .btn-danger { background: #fff; border-color: #fecaca; color: var(--danger); }
        .btn-danger:hover { background: #fef2f2; }
        .btn-small { padding: 6px 10px; font-size: 0.82rem; }

        .filters {
            display: grid;
            grid-template-columns: 1.2fr 1.2fr auto;
            gap: 12px;
            align-items: end;
            margin-bottom: 18px;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }

        .stat {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 16px;
        }

        .stat .label {
            color: var(--muted);
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            font-weight: 600;
        }

        .stat .value {
            font-size: 1.45rem;
            font-weight: 700;
            margin-top: 4px;
        }

        .stat .hint {
            color: var(--muted);
            font-size: 0.8rem;
            margin-top: 2px;
        }

        .charts {
            display: grid;
            grid-template-columns: 1.1fr 1fr;
            gap: 20px;
            margin-top: 20px;
        }

        .chart-box { position: relative; height: 280px; }

        .empty {
            color: var(--muted);
            text-align: center;
            padding: 28px 10px;
            font-size: 0.93rem;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.92rem;
        }

        th, td {
            text-align: left;
            padding: 10px 8px;
            border-bottom: 1px solid var(--line);
            vertical-align: middle;
        }

        th {
            font-size: 0.76rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--muted);
        }

        td.amount {
            font-weight: 700;
            white-space: nowrap;
        }

        .category-tag {
            display: inline-block;
            background: #eef2ff;
            color: #3730a3;
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 0.78rem;
            font-weight: 600;
            white-space: nowrap;
        }

        .row-actions {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        .row-actions form { margin: 0; }

        .section-title {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }

        .section-title h2 { margin: 0; }

        .muted { color: var(--muted); font-size: 0.85rem; }

        .category-list {
            display: grid;
            gap: 8px;
            margin-top: 16px;
        }

        .category-line {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            font-size: 0.88rem;
            padding: 6px 0;
            border-bottom: 1px dashed var(--line);
        }

        .category-line:last-child { border-bottom: 0; }

        @media (max-width: 900px) {
            .grid, .charts { grid-template-columns: 1fr; }
            .stats { grid-template-columns: 1fr; }
            .filters { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="page">
    <header class="hero">
        <div>
            <h1>SuiviDépenses</h1>
            <p>Saisie rapide, suivi mensuel et répartition par catégorie — 100 % local.</p>
        </div>
        <span class="badge">Profil local unique</span>
    </header>

    <?php if ($errors !== []): ?>
        <div class="alert alert-error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($flash !== null): ?>
        <div class="alert alert-success" role="status"><?= e($flash) ?></div>
    <?php endif; ?>

    <section class="stats" aria-label="Indicateurs du mois">
        <div class="stat">
            <div class="label">Total du mois</div>
            <div class="value"><?= e(formatMoney($monthTotal)) ?></div>
            <div class="hint"><?= e($selectedMonthLabel) ?></div>
        </div>
        <div class="stat">
            <div class="label">Dépenses affichées</div>
            <div class="value"><?= e((string) $expenseCount) ?></div>
            <div class="hint"><?= e($categoryFilter !== '' ? 'Catégorie : ' . $categoryFilter : 'Toutes catégories') ?></div>
        </div>
        <div class="stat">
            <div class="label">Catégorie principale</div>
            <div class="value"><?= e($topCategory ?? '—') ?></div>
            <div class="hint"><?= e($topCategory !== null ? formatMoney($topCategoryAmount) : 'Aucune dépense ce mois') ?></div>
        </div>
    </section>

    <div class="grid">
        <section class="card" aria-labelledby="form-title">
            <h2 id="form-title"><?= $formAction === 'update' ? 'Modifier la dépense' : 'Ajouter une dépense' ?></h2>

            <form method="post" action="index.php" novalidate>
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="<?= e($formAction) ?>">
                <input type="hidden" name="id" value="<?= e($formData['id']) ?>">
                <input type="hidden" name="month" value="<?= e($month) ?>">
                <input type="hidden" name="category_filter" value="<?= e($categoryFilter) ?>">

                <div class="field">
                    <label for="amount">Montant (€)</label>
                    <input id="amount" name="amount" type="number" inputmode="decimal" step="0.01" min="0.01"
                           value="<?= e($formData['amount']) ?>" required>
                </div>

                <div class="field">
                    <label for="date">Date</label>
                    <input id="date" name="date" type="date" max="<?= e($today) ?>"
                           value="<?= e($formData['date']) ?>" required>
                </div>

                <div class="field">
                    <label for="category">Catégorie</label>
                    <select id="category" name="category" required>
                        <option value="">— Choisir une catégorie —</option>
                        <?php foreach (CatalogueCategories::toutes() as $categoryName): ?>
                            <option value="<?= e($categoryName) ?>" <?= $formData['category'] === $categoryName ? 'selected' : '' ?>>
                                <?= e($categoryName) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="label">Libellé</label>
                    <input id="label" name="label" type="text" maxlength="120"
                           value="<?= e($formData['label']) ?>" placeholder="Ex. Courses de la semaine" required>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">
                        <?= $formAction === 'update' ? 'Enregistrer les modifications' : 'Ajouter la dépense' ?>
                    </button>
                    <?php if ($formAction === 'update'): ?>
                        <a class="btn btn-light" href="index.php?<?= e(http_build_query($filterQuery)) ?>">Annuler</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="card" aria-labelledby="filter-title">
            <div class="section-title">
                <h2 id="filter-title">Dépenses</h2>
                <span class="muted">Filtrage local</span>
            </div>

            <form class="filters" method="get" action="index.php">
                <div>
                    <label for="filter-month" class="muted">Mois</label>
                    <select id="filter-month" name="month">
                        <?php foreach ($availableMonths as $availableMonth): ?>
                            <?php
                            $availableLabel = DateTimeImmutable::createFromFormat('!Y-m', (string) $availableMonth);
                            $availableLabel = $availableLabel instanceof DateTimeImmutable
                                ? $availableLabel->format('m/Y')
                                : (string) $availableMonth;
                            ?>
                            <option value="<?= e($availableMonth) ?>" <?= $availableMonth === $month ? 'selected' : '' ?>>
                                <?= e($availableLabel) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="filter-category" class="muted">Catégorie</label>
                    <select id="filter-category" name="category">
                        <option value="">Toutes</option>
                        <?php foreach (CatalogueCategories::toutes() as $categoryName): ?>
                            <option value="<?= e($categoryName) ?>" <?= $categoryFilter === $categoryName ? 'selected' : '' ?>>
                                <?= e($categoryName) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-actions" style="margin-top: 0;">
                    <button type="submit" class="btn btn-primary">Filtrer</button>
                    <a class="btn btn-light" href="index.php?month=<?= e($month) ?>">Réinitialiser</a>
                </div>
            </form>

            <?php if ($expenses === []): ?>
                <p class="empty">Aucune dépense pour ce mois et cette catégorie.</p>
            <?php else: ?>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Catégorie</th>
                            <th scope="col">Libellé</th>
                            <th scope="col">Montant</th>
                            <th scope="col">Actions</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($expenses as $expense): ?>
                            <?php
                            $editParams = $filterQuery;
                            $editParams['edit'] = $expense->getId();
                            ?>
                            <tr>
                                <td><?= e($expense->getDate()->format('d/m/Y')) ?></td>
                                <td><span class="category-tag"><?= e($expense->getCategory()) ?></span></td>
                                <td><?= e($expense->getLabel()) ?></td>
                                <td class="amount"><?= e(formatMoney($expense->getAmount())) ?></td>
                                <td>
                                    <div class="row-actions">
                                        <a class="btn btn-light btn-small"
                                           href="index.php?<?= e(http_build_query($editParams)) ?>">Modifier</a>
                                        <form method="post" action="index.php"
                                              onsubmit="return confirm('Supprimer cette dépense ?');">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= e($expense->getId()) ?>">
                                            <input type="hidden" name="month" value="<?= e($month) ?>">
                                            <input type="hidden" name="category_filter" value="<?= e($categoryFilter) ?>">
                                            <button type="submit" class="btn btn-danger btn-small">Supprimer</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div class="charts">
        <section class="card" aria-labelledby="monthly-chart-title">
            <div class="section-title">
                <h2 id="monthly-chart-title">Évolution sur 6 mois</h2>
                <span class="muted">Total mensuel</span>
            </div>
            <div class="chart-box">
                <canvas id="monthlyChart" aria-label="Graphique des totaux mensuels" role="img"></canvas>
            </div>
        </section>

        <section class="card" aria-labelledby="category-chart-title">
            <div class="section-title">
                <h2 id="category-chart-title">Répartition par catégorie</h2>
                <span class="muted"><?= e($selectedMonthLabel) ?></span>
            </div>
            <div class="chart-box">
                <canvas id="categoryChart" aria-label="Graphique des totaux par catégorie" role="img"></canvas>
            </div>
            <?php if ($chartCategories !== []): ?>
                <div class="category-list">
                    <?php foreach ($categoryTotals as $categoryName => $categoryTotal): ?>
                        <?php if ($categoryTotal > 0.0): ?>
                            <div class="category-line">
                                <span><?= e($categoryName) ?></span>
                                <strong><?= e(formatMoney($categoryTotal)) ?></strong>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
    (function () {
        const categoryData = <?= $categoryChartJson ?>;
        const monthlyData = <?= $monthlyChartJson ?>;
        const palette = ['#2563eb', '#7c3aed', '#db2777', '#ea580c', '#16a34a', '#0891b2', '#ca8a04', '#4b5563', '#9333ea'];

        if (window.Chart) {
            Chart.defaults.font.family = '"Segoe UI", system-ui, sans-serif';
            Chart.defaults.color = '#4b5563';

            const monthlyCanvas = document.getElementById('monthlyChart');

            if (monthlyCanvas) {
                new Chart(monthlyCanvas, {
                    type: 'bar',
                    data: {
                        labels: monthlyData.labels,
                        datasets: [{
                            label: 'Total mensuel (€)',
                            data: monthlyData.values,
                            backgroundColor: 'rgba(37, 99, 235, 0.75)',
                            borderRadius: 6,
                        }],
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: { legend: { display: false } },
                        scales: {
                            y: { beginAtZero: true, ticks: { callback: (value) => value + ' €' } },
                        },
                    },
                });
            }

            const categoryCanvas = document.getElementById('categoryChart');

            if (categoryCanvas) {
                new Chart(categoryCanvas, {
                    type: 'doughnut',
                    data: {
                        labels: categoryData.labels,
                        datasets: [{
                            data: categoryData.values,
                            backgroundColor: palette,
                            borderWidth: 2,
                            borderColor: '#ffffff',
                        }],
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
                            tooltip: {
                                callbacks: {
                                    label: (context) => {
                                        const value = Number(context.parsed || 0);
                                        return ' ' + value.toLocaleString('fr-FR', { minimumFractionDigits: 2 }) + ' €';
                                    },
                                },
                            },
                        },
                        cutout: '62%',
                    },
                });
            }
        }
    })();
</script>
</body>
</html>
