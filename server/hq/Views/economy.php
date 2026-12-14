<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Labels;

/** @var string $q */
/** @var bool $qError */
/** @var list<array> $results */
/** @var list<array> $open */
/** @var list<array> $history */
/** @var list<array> $runs */
/** @var int $unbacked */
/** @var bool $canRequest */
/** @var bool $canApprove */
/** @var int $max */
/** @var int $dailyMax */
?>
<h1>Économie</h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<?php if ($unbacked > 0): ?>
<p class="alert" role="alert">Anomalie : <?= e((string) $unbacked) ?> ajustement(s) appliqué(s) sans approbation journalisée dans le HQ.</p>
<?php endif; ?>

<section class="card" aria-labelledby="e1">
  <h2 id="e1">Rechercher un joueur</h2>
  <form method="get" action="/economie" class="inline">
    <div class="field">
      <label for="q">Début du pseudo</label>
      <input id="q" name="q" type="text" value="<?= e($q) ?>" maxlength="24" autocomplete="off">
    </div>
    <button type="submit" class="btn small">Rechercher</button>
  </form>
<?php if ($qError): ?>
  <p class="alert" role="alert">Recherche invalide : lettres, chiffres, _ et - seulement (24 caractères au plus).</p>
<?php elseif ($q !== '' && $results === []): ?>
  <p>Aucun joueur ne correspond.</p>
<?php elseif ($results !== []): ?>
  <table>
    <thead><tr><th scope="col">Pseudo</th><th scope="col">Statut</th><th scope="col">Métal</th></tr></thead>
    <tbody>
<?php foreach ($results as $r): ?>
      <tr>
        <td><a href="/economie/joueur/<?= e((string) $r['id']) ?>"><?= e($r['username']) ?></a></td>
        <td><?= e(Labels::status((string) $r['status'])) ?></td>
        <td><?= e($r['metal'] === null ? '—' : (string) $r['metal']) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="small">Consulter la fiche d’un joueur est journalisé.</p>
</section>

<section class="card scroll" aria-labelledby="e2">
  <h2 id="e2">Ajustements en cours</h2>
<?php if ($open === []): ?>
  <p>Aucun ajustement en cours.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Joueur</th><th scope="col">Montant</th><th scope="col">Motif</th><th scope="col">État</th><th scope="col">Demandé par</th><th scope="col">Expire (UTC)</th><th scope="col">Actions</th></tr></thead>
    <tbody>
<?php foreach ($open as $o): ?>
      <tr>
        <td><?= e($o['player']) ?></td>
        <td><?= e(((int) $o['delta'] > 0 ? '+' : '') . $o['delta']) ?></td>
        <td class="small"><?= e($o['reason']) ?></td>
        <td><?= e(Labels::status((string) $o['status'])) ?></td>
        <td><?= e($o['requester']) ?></td>
        <td><?= e(substr((string) $o['expires_at'], 0, 16)) ?></td>
        <td>
<?php if ($o['status'] === 'pending' && $o['mine'] && $canRequest): ?>
          <form method="post" action="/economie/ajustement/<?= e((string) $o['id']) ?>/retirer" class="inline">
            <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
            <button type="submit" class="btn small">Retirer ma demande</button>
          </form>
<?php elseif ($o['status'] === 'pending' && !$o['mine'] && $canApprove): ?>
          <a href="/economie/ajustement/<?= e((string) $o['id']) ?>/decision">Examiner</a>
<?php elseif ($o['status'] === 'approved'): ?>
          <span class="muted">Application par le jeu…</span>
<?php else: ?>
          <span class="muted">—</span>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="small">Limites : <?= e((string) $max) ?> métal par ajustement, <?= e((string) $dailyMax) ?> par 24 h au total. Une demande doit être approuvée par un autre compte que celui qui l’a déposée ; c’est ensuite le jeu qui l’applique.</p>
</section>

<section class="card scroll" aria-labelledby="e3">
  <h2 id="e3">Historique des ajustements</h2>
<?php if ($history === []): ?>
  <p>Aucun ajustement traité.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">#</th><th scope="col">Joueur</th><th scope="col">Montant</th><th scope="col">Motif</th><th scope="col">Résultat</th><th scope="col">Demandé par</th><th scope="col">Décidé par</th></tr></thead>
    <tbody>
<?php foreach ($history as $h): ?>
      <tr class="<?= $h['status'] === 'failed' ? 'res-error' : '' ?>">
        <td><?= e((string) $h['id']) ?></td>
        <td><?= e($h['player']) ?></td>
        <td><?= e(((int) $h['delta'] > 0 ? '+' : '') . $h['delta']) ?></td>
        <td class="small"><?= e($h['reason']) ?></td>
        <td><?= e(Labels::status((string) $h['status'])) ?><?php if ($h['result_code'] !== null): ?><br><span class="muted"><?= e(Labels::applyResult((string) $h['result_code'])) ?></span><?php endif; ?></td>
        <td><?= e($h['requester']) ?></td>
        <td><?= e($h['decider'] ?? '—') ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>

<section class="card scroll" aria-labelledby="e4">
  <h2 id="e4">Rapprochements du registre</h2>
<?php if ($runs === []): ?>
  <p>Aucun rapprochement pour l’instant.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Date (UTC)</th><th scope="col">Résultat</th><th scope="col">Portefeuilles</th><th scope="col">Écritures</th><th scope="col">Anomalies</th><th scope="col">Détail</th></tr></thead>
    <tbody>
<?php foreach ($runs as $r): ?>
      <tr class="<?= $r['status'] === 'ok' ? '' : 'res-error' ?>">
        <td><?= e(substr((string) $r['started_at'], 0, 16)) ?></td>
        <td><?= e(Labels::recon((string) $r['status'])) ?></td>
        <td><?= e((string) $r['wallets_checked']) ?></td>
        <td><?= e((string) $r['entries_checked']) ?></td>
        <td><?= e((string) $r['anomalies']) ?></td>
        <td class="small"><?= e($r['summary'] ?? '') ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="small">Le jeu revérifie chaque jour toutes les chaînes du registre (signatures et soldes) et recoupe les ajustements.</p>
</section>
